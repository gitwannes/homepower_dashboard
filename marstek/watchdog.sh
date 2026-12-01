#!/usr/bin/env bash
# --- file: marstek/watchdog.sh ---
# B1 Q1.9: keep marstek/poller.py alive on Synology (no systemd).
#
# DSM Task Scheduler (same on be90 / sofie when app root is /volume1/web):
#   Boot:     /volume1/web/run_python.sh /volume1/web/marstek/poller.py
#   Every 1m: /volume1/web/marstek/watchdog.sh
#
# Rules:
#   - Empty marstek_ip -> exit 0 (no start)
#   - Heartbeat age <= 30s -> exit 0 (healthy)
#   - Lock held + heartbeat > 30s -> kill only if cmdline matches poller.py, then start
#   - Inactive-but-configured: may start (poller idles)
#   - Always backgrounds a new poller and exits (do not hold the DSM task forever)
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
LOG_FILE="${SCRIPT_DIR}/poller.log"
POLLER_PY="${SCRIPT_DIR}/poller.py"
RUN_PYTHON="${WEB_ROOT}/run_python.sh"
STALE_SEC=30

need_cmd() {
    command -v "$1" >/dev/null 2>&1 || { log "ERROR: missing command: $1"; exit 1; }
}

need_cmd sqlite3
need_cmd date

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

sqlite3 "${DB_FILE}" "CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);" >/dev/null

setting_get() {
    local key="$1"
    sqlite3 "${DB_FILE}" "SELECT value FROM app_settings WHERE key = '${key}' LIMIT 1;" 2>/dev/null || true
}

setting_set() {
    local key="$1"
    local value="$2"
    # Escape single quotes for SQL.
    local esc="${value//\'/\'\'}"
    sqlite3 "${DB_FILE}" "INSERT INTO app_settings (key, value) VALUES ('${key}', '${esc}') ON CONFLICT(key) DO UPDATE SET value = excluded.value;"
}

now_ts="$(date +%s)"
marstek_ip="$(setting_get marstek_ip | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"
if [[ -z "${marstek_ip}" ]]; then
    log "marstek_ip empty; no start"
    exit 0
fi

hb_raw="$(setting_get marstek_poller_heartbeat_ts | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"
hb_ts=0
if [[ -n "${hb_raw}" ]]; then
    # Accept integer timestamps only.
    if [[ "${hb_raw}" =~ ^[0-9]+$ ]]; then
        hb_ts="${hb_raw}"
    fi
fi

hb_age=999999
if [[ "${hb_ts}" -gt 0 ]]; then
    hb_age=$((now_ts - hb_ts))
    if [[ "${hb_age}" -lt 0 ]]; then
        hb_age=0
    fi
fi

if [[ "${hb_ts}" -gt 0 && "${hb_age}" -le "${STALE_SEC}" ]]; then
    log "heartbeat fresh (${hb_age}s); ok"
    exit 0
fi

# Heartbeat missing or stale (>30s).
lock_pid=""
if [[ -f "${LOCK_FILE}" ]]; then
    lock_pid="$(tr -d '[:space:]' < "${LOCK_FILE}" || true)"
fi

is_our_poller() {
    local pid="$1"
    [[ -n "${pid}" ]] || return 1
    [[ "${pid}" =~ ^[0-9]+$ ]] || return 1
    [[ -d "/proc/${pid}" ]] || return 1
    local cmd=""
    if [[ -r "/proc/${pid}/cmdline" ]]; then
        cmd="$(tr '\0' ' ' < "/proc/${pid}/cmdline" || true)"
    fi
    # Match poller script path or module-style invocation.
    echo "${cmd}" | grep -q "marstek/poller.py" && return 0
    echo "${cmd}" | grep -q "marstek\\.poller" && return 0
    return 1
}

kill_stale_poller() {
    local pid="$1"
    log "stale heartbeat (${hb_age}s); killing pid ${pid}"
    kill -TERM "${pid}" 2>/dev/null || true
    sleep 2
    if [[ -d "/proc/${pid}" ]]; then
        log "pid ${pid} still alive; SIGKILL"
        kill -KILL "${pid}" 2>/dev/null || true
        sleep 1
    fi
    rm -f "${LOCK_FILE}"
}

if [[ -n "${lock_pid}" ]] && is_our_poller "${lock_pid}"; then
    # Process alive but heartbeat stale -> hung; kill then restart.
    kill_stale_poller "${lock_pid}"
    reason="watchdog_kill_stale_hb_${hb_age}s"
elif [[ -n "${lock_pid}" ]]; then
    # Lock file present but not our live poller (dead PID / foreign).
    log "clearing stale lock (pid=${lock_pid})"
    rm -f "${LOCK_FILE}"
    reason="watchdog_start_clear_lock"
else
    reason="watchdog_start"
fi

# Double-check: if somehow a healthy peer appeared, stop.
hb_raw2="$(setting_get marstek_poller_heartbeat_ts | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"
if [[ "${hb_raw2}" =~ ^[0-9]+$ ]]; then
    age2=$((now_ts - hb_raw2))
    if [[ "${age2}" -ge 0 && "${age2}" -le "${STALE_SEC}" ]]; then
        log "heartbeat became fresh during check; skip start"
        exit 0
    fi
fi

setting_set "marstek_poller_last_restart_ts" "${now_ts}"
setting_set "marstek_poller_last_restart_reason" "${reason}"
log "starting poller (${reason})"
{
    echo "$(date '+%Y-%m-%d %H:%M:%S') [watchdog] start poller reason=${reason}"
} >> "${LOG_FILE}" 2>/dev/null || true

# Background: DSM recurring task must not become the forever loop.
export MARSTEK_START_REASON="${reason}"
nohup env MARSTEK_START_REASON="${reason}" "${RUN_PYTHON}" "${POLLER_PY}" >> "${LOG_FILE}" 2>&1 &
log "poller launched pid=$!"
exit 0
