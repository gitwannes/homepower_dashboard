#!/usr/bin/env bash
# --- file: marstek/watchdog.sh ---
# B1 Q1.9: keep marstek/poller.py alive on Synology (no systemd).
#
# Usage:
#   ./watchdog.sh                 # print usage; do nothing
#   ./watchdog.sh ensure          # DSM every 1m keep-alive
#   ./watchdog.sh ensure -v       # same + per-step timing (also: -v ensure)
#   ./watchdog.sh status
#   ./watchdog.sh start
#   ./watchdog.sh stop            # kill all poller PIDs (lock + /proc); clear lock; reset HB
#   ./watchdog.sh restart         # stop then start
#   ./watchdog.sh pause <min>     # B2f.7 maintenance window (1-120 min): stop poller, block ensure/start
#   ./watchdog.sh resume          # clear the pause early (ensure restarts within 1 min)
# B2f.7 logging: every action line goes to stdout AND poller.log with a source tag:
#   src=cli (manual command), src=ensure-cli (ensure run by hand), src=dsm (DSM minute task, no TTY).
#   ensure logs only when it acts (no healthy-cycle or no-IP lines).
#
# DSM Task Scheduler (same on be90 / sofie when app root is /volume1/web):
#   Every 1m: /volume1/web/run_python.sh /volume1/web/logger.py -poll
#   Every 1m: /volume1/web/marstek/watchdog.sh ensure
#   (No boot task for poller.py - ensure cold-starts after reboot.)
#
# ensure rules:
#   - Empty marstek_ip -> exit 0 (no start)
#   - Single live poller + poller.heartbeat age <= 30s -> exit 0 (healthy)
#   - Missing poller, duplicate/orphan PIDs, or stale heartbeat file (>30s) -> sweep, then start one
#   - H8: lock-pid poller younger than POLLER_START_GRACE_SEC is still starting; do not kill it
#   - H8: after a kill, remove leftover poller.heartbeat so the next start is not re-killed
#   - H8: if any poller PID survives SIGKILL, do not start a second poller (retry next tick)
#   - Inactive-but-configured: may start (poller idles)
#   - Always backgrounds a new poller and exits (do not hold the DSM task forever)
# B2f.4: if app_settings marstek_forced_state is set (poller died while forcing), ensure
#   and stop run failsafe_revert.py (Modbus revert WITHOUT the poller) before any restart.
#   Healthy path never calls it. A failed revert keeps the record; poller startup retries.
# H3: heartbeat SoT is marstek/poller.heartbeat (file), not app_settings.
# H8: poller writes that file from a daemon thread, including during warehouse waits.
#
# ensure exit codes (DSM "abnormal" mail = any non-zero):
#   0 = healthy or disabled no-op (no restart)
#   3 = recovered: started/restarted poller successfully (incl. post-reboot cold start)
#   1 = hard failure (missing deps/DB, kill failed)
#   2 = bad arguments / usage
#
# Overrides: HP_DB_FILE, HP_WEB_ROOT
#
#requires bash; Synology ash may lack [[ ]] - shebang is bash.

set -euo pipefail

# B2f.7: stdout (DSM mail/console) AND poller.log. Both carry a timestamp; poller.log
# also carries the source tag. Console keeps the [marstek-watchdog] prefix.
log() {
    local ts line
    ts="$(date '+%Y-%m-%d %H:%M:%S')"
    line="${ts} [watchdog src=${SRC}] $*"
    echo "${ts} [marstek-watchdog] $*"
    { echo "${line}" >> "${LOG_FILE}"; } 2>/dev/null || true
}

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
WEB_ROOT="${HP_WEB_ROOT:-$(cd "${SCRIPT_DIR}/.." && pwd)}"
DB_FILE="${HP_DB_FILE:-${WEB_ROOT}/meter_history.db}"
LOCK_FILE="${SCRIPT_DIR}/poller.lock"
HEARTBEAT_FILE="${SCRIPT_DIR}/poller.heartbeat"
LOG_FILE="${SCRIPT_DIR}/poller.log"
POLLER_PY="${SCRIPT_DIR}/poller.py"
FAILSAFE_PY="${SCRIPT_DIR}/failsafe_revert.py"
PAUSE_FILE="${SCRIPT_DIR}/watchdog.pause"
# B2f.1 / B2j probe liveness: probe_control.py rewrites one of these files every tick
# while it holds forced discharge or candidate Hold. During a pause, ensure reverts
# only when both files are missing or older than the stale limit.
# Keep DISCHARGE_HEARTBEAT_STALE_S in step with probe_control.py.
DISCHARGE_HEARTBEAT_FILE="${SCRIPT_DIR}/probe_discharge.heartbeat"
HOLD_HEARTBEAT_FILE="${SCRIPT_DIR}/probe_hold.heartbeat"
DISCHARGE_HEARTBEAT_STALE_SEC=30
RUN_PYTHON="${WEB_ROOT}/run_python.sh"
SRC="cli"       # B2f.7 source tag, refined after argument parsing
PAUSE_MIN=""    # B2f.7 minutes argument for `pause`
STALE_SEC=30
# B2f.8: watchdog-wide mutex (mkdir). Every state-changing command holds it.
WD_LOCK_DIR="${SCRIPT_DIR}/watchdog.lock.d"
WD_LOCK_HELD=0
# B2f.8: a python poller younger than this is still starting; the orphan sweep leaves it alone.
POLLER_START_GRACE_SEC=30
# B2f.1: max seconds kill_all_pollers waits for TERM'd pollers to exit before SIGKILL.
KILL_WAIT_SEC=10
VERBOSE=0
CMD=""

usage() {
    cat <<'EOF'
Usage:
  ./watchdog.sh                 print this help; do nothing
  ./watchdog.sh ensure          keep-alive (DSM every 1 min)
  ./watchdog.sh ensure -v       keep-alive + per-step timing (-v / --verbose anywhere)
  ./watchdog.sh status          PID, orphans, lock, heartbeat, last restart
  ./watchdog.sh start           start poller if not already healthy
  ./watchdog.sh stop            kill all poller PIDs; clear lock; reset heartbeat keys
  ./watchdog.sh restart         stop then start
  ./watchdog.sh pause <min>     maintenance window, 1-120 min (stops poller; blocks ensure/start)
  ./watchdog.sh resume          clear maintenance pause early

DSM: /volume1/web/marstek/watchdog.sh ensure
Exit (ensure): 0 healthy/no-op; 3 recovered (restarted OK); 1 hard fail; 2 bad args.
Note: if DSM started poller as root, run stop/restart with sudo.
EOF
}

# Parse command + optional -v / --verbose in any order.
for _arg in "$@"; do
    case "${_arg}" in
        -v|--verbose)
            VERBOSE=1
            ;;
        -h|--help|help)
            if [[ -n "${CMD}" && "${CMD}" != "help" ]]; then
                log "ERROR: multiple commands ('${CMD}' and help)"
                usage
                exit 2
            fi
            CMD="help"
            ;;
        ensure|status|start|stop|restart|pause|resume)
            if [[ -n "${CMD}" && "${CMD}" != "help" ]]; then
                log "ERROR: multiple commands ('${CMD}' and '${_arg}')"
                usage
                exit 2
            fi
            CMD="${_arg}"
            ;;
        [0-9]*)
            # Only `pause` takes a numeric argument (minutes).
            if [[ "${CMD}" == "pause" && -z "${PAUSE_MIN}" ]]; then
                PAUSE_MIN="${_arg}"
            else
                log "ERROR: unexpected numeric argument '${_arg}'"
                usage
                exit 2
            fi
            ;;
        *)
            log "ERROR: unknown argument '${_arg}'"
            usage
            exit 2
            ;;
    esac
done

if [[ -z "${CMD}" || "${CMD}" == "help" ]]; then
    usage
    exit 0
fi

need_cmd() {
    command -v "$1" >/dev/null 2>&1 || { log "ERROR: missing command: $1"; exit 1; }
}

# B2f.7 source tag: DSM minute task = ensure without a TTY; ensure by hand = ensure-cli.
if [[ "${CMD}" == "ensure" && ! -t 1 ]]; then
    SRC="dsm"
elif [[ "${CMD}" == "ensure" ]]; then
    SRC="ensure-cli"
fi

need_cmd sqlite3
need_cmd date

# Wall-clock ms for -v (GNU date %N when available; else whole seconds * 1000).
_now_ms() {
    local ns
    ns="$(date +%s%N 2>/dev/null || true)"
    if [[ "${ns}" =~ ^[0-9]+$ ]] && [[ "${#ns}" -ge 13 ]]; then
        echo $((10#${ns} / 1000000))
        return 0
    fi
    echo $(( $(date +%s) * 1000 ))
}

_WD_RUN_T0="$(_now_ms)"

# Verbose diagnostics go to stderr only. find_*_pids echo PIDs on stdout and are
# captured by $(...); mixing vlog into stdout caused false orphan sweeps / SIGKILL errors.
vlog() {
    [[ "${VERBOSE}" -eq 1 ]] || return 0
    echo "$(date '+%Y-%m-%d %H:%M:%S') [marstek-watchdog] verbose: $*" >&2
}

# Print elapsed ms for label since t0 (from _now_ms). Safe to nest: pass saved t0.
velapsed() {
    [[ "${VERBOSE}" -eq 1 ]] || return 0
    local label="$1"
    local t0="$2"
    local t1 ms
    t1="$(_now_ms)"
    ms=$((t1 - t0))
    vlog "${label}: ${ms} ms"
}

vtotal() {
    velapsed "total" "${_WD_RUN_T0}"
}

if [[ ! -f "${DB_FILE}" ]]; then
    log "ERROR: missing DB: ${DB_FILE}"
    exit 1
fi
if [[ ! -x "${RUN_PYTHON}" && ! -f "${RUN_PYTHON}" ]]; then
    log "ERROR: missing run_python.sh: ${RUN_PYTHON}"
    exit 1
fi
if [[ ! -f "${POLLER_PY}" ]]; then
    log "ERROR: missing poller: ${POLLER_PY}"
    exit 1
fi

# Match site_config / PHP: wait on writers (logger -poll, poller) instead of
# failing immediately with "database is locked (5)".
# Use CLI .timeout - NOT "PRAGMA busy_timeout=N; SELECT ..." in one string:
# the pragma returns a row (N) and pollutes every setting_get value.
SQL_BUSY_MS=10000

sql() {
    # One argument: SQL statement only. .timeout sets busy wait without a result row.
    sqlite3 -batch -noheader -cmd ".timeout ${SQL_BUSY_MS}" "${DB_FILE}" "$1"
}

_t_schema="$(_now_ms)"
sql "CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);" >/dev/null
velapsed "schema_ensure" "${_t_schema}"

setting_get() {
    local key="$1"
    sql "SELECT value FROM app_settings WHERE key = '${key}' LIMIT 1;" 2>/dev/null || true
}

setting_set() {
    local key="$1"
    local value="$2"
    # Escape single quotes for SQL.
    local esc="${value//\'/\'\'}"
    sql "INSERT INTO app_settings (key, value) VALUES ('${key}', '${esc}') ON CONFLICT(key) DO UPDATE SET value = excluded.value;"
}

setting_delete() {
    local key="$1"
    sql "DELETE FROM app_settings WHERE key = '${key}';" >/dev/null
}

# B2f.8: watchdog-wide mutex. CLI commands and the DSM minute task both change poller state
# (stop, start, clear lock, sweep). Without this they interleave: see the 2026-12-09 16:32 incident.
# mkdir is atomic. The owner pid is written inside the dir; a dir whose owner is gone is stale.
# Acquire is re-entrant (restart = stop + start in one process).
wd_lock_acquire() {
    local wait_sec="$1"
    local waited=0 owner="" dir_mtime=0
    if [[ "${WD_LOCK_HELD}" -eq 1 ]]; then
        return 0
    fi
    while ! mkdir "${WD_LOCK_DIR}" 2>/dev/null; do
        owner="$(tr -d '[:space:]' < "${WD_LOCK_DIR}/pid" 2>/dev/null || true)"
        if [[ "${owner}" =~ ^[0-9]+$ ]]; then
            if [[ ! -d "/proc/${owner}" ]]; then
                log "watchdog mutex stale (owner pid ${owner} gone); reclaiming"
                rm -rf "${WD_LOCK_DIR}" 2>/dev/null || true
            fi
        else
            # Owner pid not written yet (creator between mkdir and echo) or creator died early.
            dir_mtime="$(stat -c %Y "${WD_LOCK_DIR}" 2>/dev/null || echo 0)"
            if [[ $(( $(date +%s) - dir_mtime )) -gt 60 ]]; then
                log "watchdog mutex has no owner pid for over 60s; reclaiming"
                rm -rf "${WD_LOCK_DIR}" 2>/dev/null || true
            fi
        fi
        if [[ "${waited}" -ge "${wait_sec}" ]]; then
            log "watchdog busy (owner pid ${owner:-unknown}); gave up after ${waited}s"
            return 1
        fi
        sleep 1
        waited=$((waited + 1))
    done
    echo "$$" > "${WD_LOCK_DIR}/pid"
    WD_LOCK_HELD=1
    return 0
}

wd_lock_release() {
    if [[ "${WD_LOCK_HELD}" -eq 1 ]]; then
        rm -rf "${WD_LOCK_DIR}" 2>/dev/null || true
        WD_LOCK_HELD=0
    fi
}
trap wd_lock_release EXIT

read_lock_pid() {
    if [[ -f "${LOCK_FILE}" ]]; then
        tr -d '[:space:]' < "${LOCK_FILE}" || true
    fi
}

# True when /proc/<pid> is our poller (Python process OR its run_python.sh wrapper)
# for this web root. Excludes this watchdog shell itself.
is_our_poller() {
    local pid="$1"
    [[ -n "${pid}" ]] || return 1
    [[ "${pid}" =~ ^[0-9]+$ ]] || return 1
    [[ "${pid}" != "$$" ]] || return 1
    [[ "${pid}" != "${BASHPID:-$$}" ]] || return 1
    [[ -d "/proc/${pid}" ]] || return 1
    local cmd=""
    if [[ -r "/proc/${pid}/cmdline" ]]; then
        cmd="$(tr '\0' ' ' < "/proc/${pid}/cmdline" || true)"
    fi
    [[ -n "${cmd}" ]] || return 1
    # Never match watchdog.sh or grep/pkill helpers.
    case "${cmd}" in
        *"watchdog.sh"*|*"grep "*|*"pkill "*) return 1 ;;
    esac
    # Match exact POLLER_PY path first; also accept relative ./poller.py or marstek/poller.py
    # when cwd is SCRIPT_DIR or WEB_ROOT.
    case "${cmd}" in
        *"${POLLER_PY}"*|*"marstek/poller.py"*|*"marstek.poller"*)
            return 0
            ;;
        *"./poller.py"*|*" poller.py"*)
            local proc_cwd=""
            proc_cwd="$(readlink "/proc/${pid}/cwd" 2>/dev/null || true)"
            if [[ "${proc_cwd}" == "${SCRIPT_DIR}" || "${proc_cwd}" == "${WEB_ROOT}" ]]; then
                return 0
            fi
            ;;
    esac
    return 1
}

# True only for the Python interpreter (not the /bin/sh run_python.sh parent wrapper).
is_python_poller() {
    local pid="$1"
    is_our_poller "${pid}" || return 1
    local cmd=""
    cmd="$(tr '\0' ' ' < "/proc/${pid}/cmdline" 2>/dev/null || true)"
    case "${cmd}" in
        *"run_python.sh"*) return 1 ;;
    esac
    return 0
}

# B2f.8: age in whole seconds of /proc/<pid> from the stat starttime field.
# Unreadable or unparsable = 0 (treated as young, so it is not swept).
proc_age_s() {
    local pid="$1" stat_line="" start_ticks="" up="" hz=""
    stat_line="$(cat "/proc/${pid}/stat" 2>/dev/null || true)"
    if [[ -z "${stat_line}" ]]; then
        echo 0
        return 0
    fi
    # Drop "pid (comm) " so field 3 (state) is $1; starttime (field 22) is then $20.
    stat_line="${stat_line##*) }"
    # Intentional word splitting of the stat fields.
    # shellcheck disable=SC2086
    set -- ${stat_line}
    start_ticks="${20:-}"
    up="$(cut -d. -f1 /proc/uptime 2>/dev/null || true)"
    hz="$(getconf CLK_TCK 2>/dev/null || echo 100)"
    if ! [[ "${start_ticks}" =~ ^[0-9]+$ && "${up}" =~ ^[0-9]+$ && "${hz}" =~ ^[0-9]+$ && "${hz}" -gt 0 ]]; then
        echo 0
        return 0
    fi
    echo $(( up - start_ticks / hz ))
}

# B2f.8: echo the space-separated subset of the given PIDs older than POLLER_START_GRACE_SEC.
mature_pids() {
    local pid
    local out=()
    # Intentional word splitting of the PID list.
    # shellcheck disable=SC2086
    for pid in $1; do
        if [[ "$(proc_age_s "${pid}")" -ge "${POLLER_START_GRACE_SEC}" ]]; then
            out+=("${pid}")
        fi
    done
    echo "${out[*]:-}"
}

# Print space-separated list of all live PIDs (wrapper + python) belonging to this poller.
find_all_poller_pids() {
    local found=()
    local d pid
    local checked=0
    for d in /proc/[0-9]*; do
        pid="${d#/proc/}"
        checked=$((checked + 1))
        if is_our_poller "${pid}"; then
            found+=("${pid}")
        fi
    done
    if [[ "${VERBOSE}" -eq 1 ]]; then
        vlog "find_all_poller_pids: checked=${checked} matched=${#found[@]}"
    fi
    echo "${found[*]:-}"
}

# Print space-separated list of Python poller PIDs that are NOT the lock_pid.
find_orphan_python_pids() {
    local lpid="${1:-}"
    local found=()
    local d pid
    local checked=0
    for d in /proc/[0-9]*; do
        pid="${d#/proc/}"
        checked=$((checked + 1))
        [[ "${pid}" == "${lpid}" ]] && continue
        if is_python_poller "${pid}"; then
            found+=("${pid}")
        fi
    done
    if [[ "${VERBOSE}" -eq 1 ]]; then
        vlog "find_orphan_python_pids: checked=${checked} matched=${#found[@]}"
    fi
    echo "${found[*]:-}"
}

# Read H3 heartbeat file: prefer epoch contents; else mtime. Sets hb_ts / hb_age.
read_heartbeat_file() {
    local raw=""
    local mtime=""
    hb_ts=0
    hb_age=999999
    if [[ ! -f "${HEARTBEAT_FILE}" ]]; then
        return 0
    fi
    raw="$(tr -d '[:space:]' < "${HEARTBEAT_FILE}" 2>/dev/null || true)"
    if [[ -n "${raw}" && "${raw}" =~ ^[0-9]+$ ]]; then
        hb_ts="${raw}"
    else
        # Busybox/GNU: prefer stat -c %Y; fall back to date -r.
        mtime="$(stat -c %Y "${HEARTBEAT_FILE}" 2>/dev/null || true)"
        if [[ -z "${mtime}" || ! "${mtime}" =~ ^[0-9]+$ ]]; then
            mtime="$(date -r "${HEARTBEAT_FILE}" +%s 2>/dev/null || true)"
        fi
        if [[ -n "${mtime}" && "${mtime}" =~ ^[0-9]+$ ]]; then
            hb_ts="${mtime}"
        fi
    fi
    if [[ "${hb_ts}" -gt 0 ]]; then
        hb_age=$((now_ts - hb_ts))
        if [[ "${hb_age}" -lt 0 ]]; then
            hb_age=0
        fi
    fi
}

# Sets globals: now_ts, marstek_ip, hb_ts, hb_age, lock_pid, all_pids, orphan_pids
refresh_state() {
    local label="${1:-refresh_state}"
    local t_all t
    t_all="$(_now_ms)"

    t="$(_now_ms)"
    now_ts="$(date +%s)"
    marstek_ip="$(setting_get marstek_ip | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"
    velapsed "${label}.setting_get_marstek_ip" "${t}"

    t="$(_now_ms)"
    read_heartbeat_file
    velapsed "${label}.read_heartbeat_file" "${t}"

    t="$(_now_ms)"
    lock_pid="$(read_lock_pid)"
    velapsed "${label}.read_lock_pid" "${t}"

    t="$(_now_ms)"
    all_pids="$(find_all_poller_pids)"
    velapsed "${label}.find_all_poller_pids" "${t}"

    t="$(_now_ms)"
    orphan_pids="$(find_orphan_python_pids "${lock_pid}")"
    velapsed "${label}.find_orphan_python_pids" "${t}"

    velapsed "${label}" "${t_all}"
}

# Kill every poller/wrapper PID (lock + /proc scan) so zero processes hold :502.
# Exits 1 if any PID survives (e.g. owned by root while called as unprivileged user).
kill_all_pollers() {
    local why="$1"
    local targets=()
    local seen=" "
    local p

    local t
    t="$(_now_ms)"
    if [[ -n "${lock_pid:-}" ]] && is_our_poller "${lock_pid}"; then
        targets+=("${lock_pid}")
        seen+=" ${lock_pid} "
    fi
    for p in $(find_all_poller_pids); do
        if [[ "${seen}" != *" ${p} "* ]]; then
            targets+=("${p}")
            seen+=" ${p} "
        fi
    done
    velapsed "kill_all_pollers.build_targets" "${t}"

    if [[ "${#targets[@]}" -eq 0 ]]; then
        log "no live poller processes found"
        return 0
    fi

    log "stopping poller pids (${why}): ${targets[*]}"
    local perm_denied=0
    t="$(_now_ms)"
    for p in "${targets[@]}"; do
        if [[ -d "/proc/${p}" ]]; then
            if ! kill -TERM "${p}" 2>/dev/null; then
                if [[ -d "/proc/${p}" ]]; then
                    perm_denied=1
                fi
            fi
        fi
    done
    velapsed "kill_all_pollers.sigterm" "${t}"

    # B2f.1: bounded poll for TERM'd pollers to exit (their finally-block revert runs in that
    # window). Returns as soon as no target PID remains; SIGKILL below only for survivors.
    t="$(_now_ms)"
    local waited=0 still=""
    while [[ "${waited}" -lt "${KILL_WAIT_SEC}" ]]; do
        still=""
        for p in "${targets[@]}"; do
            if [[ -d "/proc/${p}" ]]; then
                still+=" ${p}"
            fi
        done
        if [[ -z "${still}" ]]; then
            break
        fi
        sleep 1
        waited=$((waited + 1))
    done
    velapsed "kill_all_pollers.kill_wait_after_term" "${t}"

    # Re-scan in case a wrapper spawned a child right as TERM landed.
    local survivors=()
    seen=" "
    t="$(_now_ms)"
    for p in "${targets[@]}" $(find_all_poller_pids); do
        if [[ -n "${p}" && -d "/proc/${p}" && "${seen}" != *" ${p} "* ]]; then
            survivors+=("${p}")
            seen+=" ${p} "
        fi
    done
    velapsed "kill_all_pollers.rescan_survivors" "${t}"

    if [[ "${#survivors[@]}" -gt 0 ]]; then
        log "pids still alive; sending SIGKILL: ${survivors[*]}"
        t="$(_now_ms)"
        for p in "${survivors[@]}"; do
            if ! kill -KILL "${p}" 2>/dev/null; then
                if [[ -d "/proc/${p}" ]]; then
                    perm_denied=1
                fi
            fi
        done
        velapsed "kill_all_pollers.sigkill" "${t}"
        t="$(_now_ms)"
        sleep 1
        velapsed "kill_all_pollers.sleep_1_after_kill" "${t}"
    fi

    local remaining
    t="$(_now_ms)"
    remaining="$(find_all_poller_pids)"
    velapsed "kill_all_pollers.final_scan" "${t}"
    if [[ -n "${remaining}" ]]; then
        if [[ "${perm_denied}" -eq 1 ]]; then
            log "ERROR: cannot kill pid(s): ${remaining} (permission denied - try: sudo ./watchdog.sh stop)"
        else
            log "ERROR: pid(s) survived SIGKILL: ${remaining}"
        fi
        return 1
    fi
    return 0
}

# H8: drop leftover heartbeat after a successful kill so a new poller is not
# judged against the previous process timestamp.
clear_heartbeat_file() {
    rm -f "${HEARTBEAT_FILE}"
}

# H8 K9: refuse restart while a survivor is still alive. Next ensure tick retries kill.
refuse_start_if_poller_alive() {
    local left
    left="$(find_all_poller_pids)"
    if [[ -n "${left}" ]]; then
        log "ERROR: poller pid(s) still alive (${left}); not starting a second poller"
        return 1
    fi
    return 0
}

# B2f.8: never unlink poller.lock while a poller process is alive. A live poller holds flock on
# that inode; a new file would let a second poller take a second lock (two Modbus writers).
clear_lock() {
    local live=""
    live="$(find_all_poller_pids)"
    if [[ -n "${live}" ]]; then
        log "poller.lock kept: poller pid(s) still alive (${live})"
        return 0
    fi
    rm -f "${LOCK_FILE}"
}

# Wipe lock + heartbeat file / restart markers so status shows a clean stop.
reset_poller_state() {
    local reason="${1:-manual_stop}"
    local ts
    local t
    ts="$(date +%s)"
    t="$(_now_ms)"
    clear_lock
    rm -f "${HEARTBEAT_FILE}"
    # Legacy app_settings key (pre-H3); no longer SoT for health.
    setting_delete "marstek_poller_heartbeat_ts"
    setting_set "marstek_poller_last_restart_ts" "${ts}"
    setting_set "marstek_poller_last_restart_reason" "${reason}"
    velapsed "reset_poller_state" "${t}"
}

# B2f.4: failsafe revert when a forced-state record exists. Runs failsafe_revert.py
# without the poller. Output goes to poller.log. Never fails the watchdog: a failed
# revert keeps the record, and the poller startup reconcile (B2f.5) retries it.
failsafe_if_forced() {
    local st
    st="$(setting_get marstek_forced_state | tr -d '\r')"
    if [[ -z "${st}" ]]; then
        return 0
    fi
    log "forced state present; failsafe revert before start"
    if "${RUN_PYTHON}" "${FAILSAFE_PY}" >> "${LOG_FILE}" 2>&1; then
        log "failsafe revert finished (see poller.log)"
    else
        log "WARN: failsafe revert failed; forced state kept (poller startup will retry)"
    fi
    return 0
}

launch_poller() {
    local reason="$1"
    local ts t
    ts="$(date +%s)"
    t="$(_now_ms)"
    setting_set "marstek_poller_last_restart_ts" "${ts}"
    setting_set "marstek_poller_last_restart_reason" "${reason}"
    log "start poller reason=${reason}"
    export MARSTEK_START_REASON="${reason}"
    nohup env MARSTEK_START_REASON="${reason}" "${RUN_PYTHON}" "${POLLER_PY}" >> "${LOG_FILE}" 2>&1 &
    log "poller launched pid=$! reason=${reason}"
    velapsed "launch_poller" "${t}"
}

cmd_status() {
    refresh_state "status.refresh_state"
    local last_ts last_reason proc_state t
    t="$(_now_ms)"
    last_ts="$(setting_get marstek_poller_last_restart_ts | tr -d '\r')"
    last_reason="$(setting_get marstek_poller_last_restart_reason | tr -d '\r')"
    velapsed "status.extra_settings" "${t}"
    proc_state="not_running"
    if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}"; then
        if [[ -n "${orphan_pids}" ]]; then
            proc_state="running_with_orphans"
        else
            proc_state="running"
        fi
    elif [[ -n "${orphan_pids}" ]]; then
        proc_state="orphan_only"
    elif [[ -n "${lock_pid}" ]]; then
        proc_state="stale_lock"
    fi

    # status runs without -v; timestamp every line so non-verbose console matches poller.log.
    local ts
    ts="$(date '+%Y-%m-%d %H:%M:%S')"
    echo "${ts} marstek_ip=${marstek_ip:-<empty>}"
    echo "${ts} proc=${proc_state}"
    echo "${ts} lock_file=${LOCK_FILE}"
    echo "${ts} lock_pid=${lock_pid:-<none>}"
    echo "${ts} orphan_pids=${orphan_pids:-<none>}"
    echo "${ts} all_pids=${all_pids:-<none>}"
    echo "${ts} heartbeat_file=${HEARTBEAT_FILE}"
    if [[ "${hb_ts}" -gt 0 ]]; then
        echo "${ts} heartbeat_ts=${hb_ts}"
        echo "${ts} heartbeat_age_s=${hb_age}"
    else
        echo "${ts} heartbeat_ts=<none>"
        echo "${ts} heartbeat_age_s=<n/a>"
    fi
    echo "${ts} last_restart_ts=${last_ts:-<none>}"
    echo "${ts} last_restart_reason=${last_reason:-<none>}"
    if [[ -n "${marstek_ip}" && "${proc_state}" == "running" && "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
        echo "${ts} health=ok"
    elif [[ -z "${marstek_ip}" ]]; then
        echo "${ts} health=disabled_no_ip"
    else
        echo "${ts} health=not_ok"
    fi
    vtotal
}

cmd_stop() {
    refresh_state "stop.refresh_state"
    if [[ -n "${lock_pid}" ]] && ! is_our_poller "${lock_pid}"; then
        log "lock pid ${lock_pid} is not our poller; will clear stale lock"
    fi
    kill_all_pollers "manual_stop" || true
    if ! refuse_start_if_poller_alive; then
        vtotal
        exit 1
    fi
    reset_poller_state "manual_stop"
    # B2f.4: a SIGKILLed poller may have left forced state; revert it now.
    failsafe_if_forced
    log "stopped; zero poller processes left; lock cleared; heartbeat file cleared"
    vtotal
}

cmd_start() {
    refresh_state "start.refresh_state"
    if pause_active; then
        log "start refused: maintenance pause active (run resume to clear)"
        vtotal
        exit 1
    fi
    if [[ -z "${marstek_ip}" ]]; then
        log "marstek_ip empty; no start"
        vtotal
        exit 0
    fi
    if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}" && [[ -z "${orphan_pids}" && "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
        log "already healthy (pid=${lock_pid}, hb_age=${hb_age}s); no start"
        vtotal
        exit 0
    fi
    # Sweep any stale/orphan pollers so two instances never fight over Marstek :502.
    if [[ -n "${all_pids}" || -n "${lock_pid}" ]]; then
        kill_all_pollers "manual_start_sweep" || true
        if ! refuse_start_if_poller_alive; then
            vtotal
            exit 1
        fi
        clear_lock
        clear_heartbeat_file
    fi
    failsafe_if_forced
    launch_poller "manual_start"
    vtotal
}

# B2f.7 maintenance pause: flag file with expiry epoch. ensure, start and the poller respect it.
pause_active() {
    local exp now
    [[ -f "${PAUSE_FILE}" ]] || return 1
    exp="$(tr -d '[:space:]' < "${PAUSE_FILE}" 2>/dev/null || true)"
    [[ "${exp}" =~ ^[0-9]+$ ]] || return 1
    now="$(date +%s)"
    [[ "${now}" -lt "${exp}" ]]
}

# B2f.1 / B2j: true when a discharge or Hold probe heartbeat is fresh. Missing,
# unreadable or stale counts as no live probe (the watchdog may then revert).
heartbeat_fresh() {
    local file="$1" ts="" now
    [[ -f "${file}" ]] || return 1
    read -r ts _ < "${file}" 2>/dev/null || true
    [[ "${ts}" =~ ^[0-9]+(\.[0-9]+)?$ ]] || return 1
    now="$(date +%s)"
    [[ $(( now - ${ts%.*} )) -lt ${DISCHARGE_HEARTBEAT_STALE_SEC} ]]
}

probe_alive() {
    heartbeat_fresh "${DISCHARGE_HEARTBEAT_FILE}" && return 0
    heartbeat_fresh "${HOLD_HEARTBEAT_FILE}" && return 0
    return 1
}

cmd_pause() {
    if [[ -z "${PAUSE_MIN}" || ! "${PAUSE_MIN}" =~ ^[0-9]+$ || "${PAUSE_MIN}" -lt 1 || "${PAUSE_MIN}" -gt 120 ]]; then
        log "ERROR: pause needs minutes between 1 and 120 (example: pause 30)"
        usage
        exit 2
    fi
    refresh_state "pause.refresh_state"
    local exp
    exp=$(( $(date +%s) + PAUSE_MIN * 60 ))
    echo "${exp}" > "${PAUSE_FILE}"
    log "pause requested: ${PAUSE_MIN} min, expires epoch ${exp}"
    kill_all_pollers "maintenance_pause" || true
    if ! refuse_start_if_poller_alive; then
        vtotal
        exit 1
    fi
    reset_poller_state "maintenance_pause"
    # B2f.4: a poller killed mid-force leaves a record; revert it before the window opens.
    failsafe_if_forced
    log "pause executed: poller stopped, ensure/start blocked until expiry or resume"
    vtotal
}

cmd_resume() {
    if [[ -f "${PAUSE_FILE}" ]]; then
        rm -f "${PAUSE_FILE}"
        log "resume requested: pause flag cleared; ensure restarts the poller within 1 min"
    else
        log "resume: no pause flag; nothing to do"
    fi
    vtotal
}

cmd_restart() {
    cmd_stop
    cmd_start
}

cmd_ensure() {
    refresh_state "ensure.refresh_state"
    # B2f.7: a maintenance pause blocks the restart silently (ensure logs only when it acts).
    # B2f.1: during a pause, revert forced discharge only when no live probe heartbeats. A live
    # probe owns the forced state; a dead one (kill -9, dropped SSH) must not hold it until expiry.
    if pause_active; then
        if ! probe_alive && [[ -n "$(setting_get marstek_forced_state | tr -d '\r')" ]]; then
            log "pause active, forced state present, probe heartbeat stale; failsafe revert"
            failsafe_if_forced
        fi
        vtotal
        exit 0
    fi
    if [[ -z "${marstek_ip}" ]]; then
        vtotal
        exit 0
    fi

    # Healthy only when lockfile points to our live poller, no orphan Python pollers exist,
    # and heartbeat is fresh.
    local t_gate
    t_gate="$(_now_ms)"
    if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}" && [[ -z "${orphan_pids}" && "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
        velapsed "ensure.health_gate" "${t_gate}"
        vtotal
        exit 0
    fi
    velapsed "ensure.health_gate" "${t_gate}"

    local reason
    # H8 K1: a lock-pid poller younger than the start grace is still starting.
    # Do not kill it for a missing or leftover stale heartbeat.
    if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}" && [[ -z "${orphan_pids}" ]]; then
        if [[ "$(proc_age_s "${lock_pid}")" -lt "${POLLER_START_GRACE_SEC}" ]]; then
            log "lock pid ${lock_pid} younger than ${POLLER_START_GRACE_SEC}s (still starting); not killed"
            vtotal
            exit 0
        fi
    fi
    # B2f.8: young orphans are still starting (they take poller.lock or exit within seconds).
    # Do not sweep them; re-check on the next tick.
    if [[ -n "${orphan_pids}" && -z "$(mature_pids "${orphan_pids}")" ]]; then
        log "orphan python poller(s) ${orphan_pids} younger than ${POLLER_START_GRACE_SEC}s (still starting); not swept"
        vtotal
        exit 0
    fi
    if [[ -n "${orphan_pids}" ]]; then
        kill_all_pollers "watchdog_orphan_sweep" || true
        if ! refuse_start_if_poller_alive; then
            vtotal
            exit 1
        fi
        clear_lock
        clear_heartbeat_file
        reason="watchdog_sweep_orphans"
    elif [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}"; then
        kill_all_pollers "stale_hb_${hb_age}s" || true
        if ! refuse_start_if_poller_alive; then
            vtotal
            exit 1
        fi
        clear_lock
        clear_heartbeat_file
        reason="watchdog_kill_stale_hb_${hb_age}s"
    elif [[ -n "${lock_pid}" ]]; then
        log "clearing stale lock (pid=${lock_pid})"
        clear_lock
        clear_heartbeat_file
        reason="watchdog_start_clear_lock"
    else
        reason="watchdog_start"
    fi

    # Double-check: if somehow a healthy single peer appeared, stop.
    refresh_state "ensure.refresh_state_recheck"
    if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}" && [[ -z "${orphan_pids}" && "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
        log "heartbeat became fresh during check; skip start"
        vtotal
        exit 0
    fi

    # H8 K9: re-check after failsafe prep; never launch beside a live poller PID.
    if ! refuse_start_if_poller_alive; then
        vtotal
        exit 1
    fi

    # B2f.4: revert leftover forced state BEFORE the poller restarts.
    failsafe_if_forced
    log "starting poller (${reason})"
    launch_poller "${reason}"
    vtotal
    # Non-zero so DSM Task Scheduler can mail on "terminates abnormally".
    log "recovered (${reason}); exit 3"
    exit 3
}

# B2f.8: one state-changing command at a time. status is read-only and takes no mutex.
# ensure never waits: if a manual command holds the mutex, this tick is skipped and the next tick retries.
case "${CMD}" in
    status)
        ;;
    ensure)
        if ! wd_lock_acquire 0; then
            exit 0
        fi
        ;;
    *)
        wd_lock_acquire 60 || exit 1
        ;;
esac

case "${CMD}" in
    ensure)
        cmd_ensure
        ;;
    status)
        cmd_status
        ;;
    start)
        cmd_start
        ;;
    stop)
        cmd_stop
        ;;
    restart)
        cmd_restart
        ;;
    pause)
        cmd_pause
        ;;
    resume)
        cmd_resume
        ;;
    *)
        log "ERROR: unknown command '${CMD}'"
        usage
        exit 2
        ;;
esac
