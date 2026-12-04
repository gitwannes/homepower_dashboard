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
#   - Inactive-but-configured: may start (poller idles)
#   - Always backgrounds a new poller and exits (do not hold the DSM task forever)
# H3: heartbeat SoT is marstek/poller.heartbeat (file), not app_settings.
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

log() { echo "[marstek-watchdog] $*"; }

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
WEB_ROOT="${HP_WEB_ROOT:-$(cd "${SCRIPT_DIR}/.." && pwd)}"
DB_FILE="${HP_DB_FILE:-${WEB_ROOT}/meter_history.db}"
LOCK_FILE="${SCRIPT_DIR}/poller.lock"
HEARTBEAT_FILE="${SCRIPT_DIR}/poller.heartbeat"
LOG_FILE="${SCRIPT_DIR}/poller.log"
POLLER_PY="${SCRIPT_DIR}/poller.py"
RUN_PYTHON="${WEB_ROOT}/run_python.sh"
STALE_SEC=30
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
        ensure|status|start|stop|restart)
            if [[ -n "${CMD}" && "${CMD}" != "help" ]]; then
                log "ERROR: multiple commands ('${CMD}' and '${_arg}')"
                usage
                exit 2
            fi
            CMD="${_arg}"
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
    echo "[marstek-watchdog] verbose: $*" >&2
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

    t="$(_now_ms)"
    sleep 2
    velapsed "kill_all_pollers.sleep_2_after_term" "${t}"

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

clear_lock() {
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

launch_poller() {
    local reason="$1"
    local ts t
    ts="$(date +%s)"
    t="$(_now_ms)"
    setting_set "marstek_poller_last_restart_ts" "${ts}"
    setting_set "marstek_poller_last_restart_reason" "${reason}"
    {
        echo "$(date '+%Y-%m-%d %H:%M:%S') [watchdog] start poller reason=${reason}"
    } >> "${LOG_FILE}" 2>/dev/null || true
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

    echo "marstek_ip=${marstek_ip:-<empty>}"
    echo "proc=${proc_state}"
    echo "lock_file=${LOCK_FILE}"
    echo "lock_pid=${lock_pid:-<none>}"
    echo "orphan_pids=${orphan_pids:-<none>}"
    echo "all_pids=${all_pids:-<none>}"
    echo "heartbeat_file=${HEARTBEAT_FILE}"
    if [[ "${hb_ts}" -gt 0 ]]; then
        echo "heartbeat_ts=${hb_ts}"
        echo "heartbeat_age_s=${hb_age}"
    else
        echo "heartbeat_ts=<none>"
        echo "heartbeat_age_s=<n/a>"
    fi
    echo "last_restart_ts=${last_ts:-<none>}"
    echo "last_restart_reason=${last_reason:-<none>}"
    if [[ -n "${marstek_ip}" && "${proc_state}" == "running" && "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
        echo "health=ok"
    elif [[ -z "${marstek_ip}" ]]; then
        echo "health=disabled_no_ip"
    else
        echo "health=not_ok"
    fi
    vtotal
}

cmd_stop() {
    refresh_state "stop.refresh_state"
    if [[ -n "${lock_pid}" ]] && ! is_our_poller "${lock_pid}"; then
        log "lock pid ${lock_pid} is not our poller; will clear stale lock"
    fi
    kill_all_pollers "manual_stop"
    reset_poller_state "manual_stop"
    log "stopped; zero poller processes left; lock cleared; heartbeat file cleared"
    vtotal
}

cmd_start() {
    refresh_state "start.refresh_state"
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
        kill_all_pollers "manual_start_sweep"
        clear_lock
    fi
    launch_poller "manual_start"
    vtotal
}

cmd_restart() {
    cmd_stop
    cmd_start
}

cmd_ensure() {
    refresh_state "ensure.refresh_state"
    if [[ -z "${marstek_ip}" ]]; then
        log "marstek_ip empty; no start"
        vtotal
        exit 0
    fi

    # Healthy only when lockfile points to our live poller, no orphan Python pollers exist,
    # and heartbeat is fresh.
    local t_gate
    t_gate="$(_now_ms)"
    if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}" && [[ -z "${orphan_pids}" && "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
        velapsed "ensure.health_gate" "${t_gate}"
        log "heartbeat fresh (${hb_age}s, pid=${lock_pid}); ok"
        vtotal
        exit 0
    fi
    velapsed "ensure.health_gate" "${t_gate}"

    local reason
    if [[ -n "${orphan_pids}" ]]; then
        kill_all_pollers "watchdog_orphan_sweep"
        clear_lock
        reason="watchdog_sweep_orphans"
    elif [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}"; then
        kill_all_pollers "stale_hb_${hb_age}s"
        clear_lock
        reason="watchdog_kill_stale_hb_${hb_age}s"
    elif [[ -n "${lock_pid}" ]]; then
        log "clearing stale lock (pid=${lock_pid})"
        clear_lock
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

    log "starting poller (${reason})"
    launch_poller "${reason}"
    vtotal
    # Non-zero so DSM Task Scheduler can mail on "terminates abnormally".
    log "recovered (${reason}); exit 3"
    exit 3
}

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
    *)
        log "ERROR: unknown command '${CMD}'"
        usage
        exit 2
        ;;
esac
