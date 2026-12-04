#!/usr/bin/env bash
# --- file: backup/power_db_backup.sh ---
# Ops5: daily/weekly/monthly plain zip into the Synology drop dir that Hyper
# Backup already mirrors to C2 (same folder as WLW Ops8).
# Local write + in-script prune of power-db-* only (do not touch wlw-db-*).
# H3: D/M = meter_history.db only; W (Sunday) also marstek_raw.db when present.
# H4: always log begin/end/elapsed; -v step timings; warehouse .backup max 30 min.
#     Append stdout/stderr to backup/power_db_backup.log (tee; soft rotate ~2 MiB).
#
# DSM Task Scheduler (separate from rollup -daily at 00:05):
#   /volume1/web/backup/power_db_backup.sh
#   /volume1/web/backup/power_db_backup.sh -v
# Daily 04:00 Europe/Brussels. Always writes D; also W on Sunday; also M on day 1.
#
# Overrides (optional): HP_DB_FILE, HP_DB_BACKUP_DIR, HP_BACKUP_WAREHOUSE_MAX_SEC,
#                       HP_BACKUP_LOG
#
# Staging must stay on a volume path (default: under DROP_DIR). Do not use /tmp:
# meter_history.db is large; Synology /tmp is often a small tmpfs and .backup appears
# to hang when that fills.

set -euo pipefail

log() { echo "[power-db-backup] $*"; }
die() { echo "[power-db-backup] ERROR: $*" >&2; exit 1; }

VERBOSE=0
for _arg in "$@"; do
    case "${_arg}" in
        -v|--verbose)
            VERBOSE=1
            ;;
        -h|--help|help)
            cat <<'EOF'
Usage:
  ./power_db_backup.sh          Ops5 daily/weekly/monthly zip
  ./power_db_backup.sh -v       same + intermediate step timings

Log file (append, tee to console): backup/power_db_backup.log
EOF
            exit 0
            ;;
        *)
            die "unknown argument '${_arg}' (use -v / --verbose)"
            ;;
    esac
done

# Human-readable size for console logs (ASCII; binary KiB/MiB/GiB).
human_bytes() {
    local n="$1"
    awk -v b="${n}" 'BEGIN {
        split("B KiB MiB GiB TiB", u, " ")
        i = 1
        while (b >= 1024 && i < 5) { b /= 1024; i++ }
        if (i == 1) printf "%d %s", b, u[i]
        else printf "%.1f %s", b, u[i]
    }'
}

need_cmd() {
    command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
}

need_cmd sqlite3
need_cmd zip
need_cmd date
need_cmd mktemp
need_cmd find
need_cmd awk
need_cmd tee

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
WEB_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
LOG_FILE="${HP_BACKUP_LOG:-${SCRIPT_DIR}/power_db_backup.log}"

# Soft rotate ~2 MiB (same idea as marstek/poller.log).
if [[ -f "${LOG_FILE}" ]]; then
    _log_sz="$(wc -c < "${LOG_FILE}" | tr -d ' ')"
    if [[ "${_log_sz}" =~ ^[0-9]+$ ]] && [[ "${_log_sz}" -gt 2000000 ]]; then
        mv -f "${LOG_FILE}" "${LOG_FILE}.old" 2>/dev/null || true
    fi
fi
{
    echo "---- $(date '+%Y-%m-%d %H:%M:%S %z') power_db_backup start ----"
} >> "${LOG_FILE}" 2>/dev/null || true
# Console + file (DSM mail still sees stdout/stderr).
exec > >(tee -a "${LOG_FILE}") 2>&1

DB_FILE="${HP_DB_FILE:-${WEB_ROOT}/meter_history.db}"
# H3: marstek_raw.db only on weekly W (Sunday). HP_BACKUP_MARSTEK_RAW=0 excludes raw always.
RAW_DB_FILE="${HP_MARSTEK_RAW_DB:-${WEB_ROOT}/marstek_raw.db}"
BACKUP_RAW="${HP_BACKUP_MARSTEK_RAW:-1}"
DROP_DIR="${HP_DB_BACKUP_DIR:-/volume1/data/wlw_db_backup}"
# H4: wall-clock ceiling for warehouse online .backup (seconds).
WAREHOUSE_MAX_SEC="${HP_BACKUP_WAREHOUSE_MAX_SEC:-1800}"

export TZ="${TZ:-Europe/Brussels}"
STAMP="$(date +%Y%m%d-%H%M%S)"
DOW="$(date +%u)"   # 1=Mon .. 7=Sun
DOM="$(date +%d)"   # 01..31

_now_s() { date +%s; }

RUN_T0="$(_now_s)"
RUN_START_LABEL="$(date '+%Y-%m-%d %H:%M:%S %z')"
STAGE=""
log "begin ${RUN_START_LABEL}"

vlog() {
    [[ "${VERBOSE}" -eq 1 ]] || return 0
    log "verbose: $*"
}

# Elapsed seconds since unix t0; ASCII.
elapsed_s() {
    local t0="$1"
    local t1
    t1="$(_now_s)"
    echo $((t1 - t0))
}

cleanup() {
    if [[ -n "${STAGE}" && -d "${STAGE}" ]]; then
        rm -rf "${STAGE}"
    fi
}

finish_log() {
    local elapsed
    elapsed="$(elapsed_s "${RUN_T0}")"
    log "end $(date '+%Y-%m-%d %H:%M:%S %z') elapsed=${elapsed}s"
}

trap 'cleanup; finish_log' EXIT

[[ -f "${DB_FILE}" ]] || die "missing DB: ${DB_FILE}"
mkdir -p "${DROP_DIR}"
[[ -d "${DROP_DIR}" ]] || die "drop dir not usable: ${DROP_DIR}"

# Run sqlite3 .backup with optional wall-clock limit (H4 warehouse).
# Uses GNU timeout when available; else background + poll (Synology-safe).
sqlite_online_backup() {
    local src="$1"
    local dst="$2"
    local max_sec="${3:-0}"
    local label="${4:-backup}"
    local t0 rc=0
    t0="$(_now_s)"

    if [[ "${max_sec}" -gt 0 ]]; then
        vlog "${label}: online .backup start (max ${max_sec}s)"
    else
        vlog "${label}: online .backup start"
    fi

    if [[ "${max_sec}" -gt 0 ]] && command -v timeout >/dev/null 2>&1; then
        set +e
        timeout "${max_sec}" sqlite3 "${src}" <<EOF
.timeout 60000
.backup '${dst}'
EOF
        rc=$?
        set -e
        if [[ "${rc}" -eq 124 ]]; then
            die "${label}: sqlite .backup exceeded ${max_sec}s (HP_BACKUP_WAREHOUSE_MAX_SEC)"
        fi
        [[ "${rc}" -eq 0 ]] || die "${label}: sqlite .backup failed (exit ${rc})"
    elif [[ "${max_sec}" -gt 0 ]]; then
        sqlite3 "${src}" <<EOF &
.timeout 60000
.backup '${dst}'
EOF
        local pid=$!
        local waited=0
        while kill -0 "${pid}" 2>/dev/null; do
            if [[ "${waited}" -ge "${max_sec}" ]]; then
                kill -TERM "${pid}" 2>/dev/null || true
                sleep 2
                kill -KILL "${pid}" 2>/dev/null || true
                wait "${pid}" 2>/dev/null || true
                die "${label}: sqlite .backup exceeded ${max_sec}s (HP_BACKUP_WAREHOUSE_MAX_SEC)"
            fi
            sleep 1
            waited=$((waited + 1))
        done
        set +e
        wait "${pid}"
        rc=$?
        set -e
        [[ "${rc}" -eq 0 ]] || die "${label}: sqlite .backup failed (exit ${rc})"
    else
        sqlite3 "${src}" <<EOF
.timeout 60000
.backup '${dst}'
EOF
    fi

    vlog "${label}: online .backup done in $(elapsed_s "${t0}")s"
}

# Stage on the data volume (same filesystem as the drop dir), never /tmp.
STAGE="$(mktemp -d "${DROP_DIR}/.power-db-backup.XXXXXX")"

SNAP_DIR="${STAGE}/snap"
mkdir -p "${SNAP_DIR}"
SNAP_FILE="${SNAP_DIR}/meter_history.db"

DB_SIZE="$(wc -c < "${DB_FILE}" | tr -d ' ')"
log "snapshot ${DB_FILE} ($(human_bytes "${DB_SIZE}")) -> ${SNAP_FILE}"
log "sqlite online backup starting (large DB can take minutes; staged on volume not /tmp; warehouse max ${WAREHOUSE_MAX_SEC}s)"

sqlite_online_backup "${DB_FILE}" "${SNAP_FILE}" "${WAREHOUSE_MAX_SEC}" "warehouse"

[[ -f "${SNAP_FILE}" ]] || die "sqlite .backup produced no file"
WAREHOUSE_SNAP_SIZE="$(wc -c < "${SNAP_FILE}" | tr -d ' ')"
log "snapshot ok ($(human_bytes "${WAREHOUSE_SNAP_SIZE}"))"
vlog "warehouse snap size=$(human_bytes "${WAREHOUSE_SNAP_SIZE}")"

RAW_SNAP="${SNAP_DIR}/marstek_raw.db"
RAW_SNAP_SIZE=0
INCLUDE_RAW=0
# H3 Q2=D: raw only when building the Sunday W lane (and not HP_BACKUP_MARSTEK_RAW=0).
if [[ "${DOW}" == "7" && "${BACKUP_RAW}" != "0" ]]; then
    if [[ -f "${RAW_DB_FILE}" ]]; then
        RAW_SIZE="$(wc -c < "${RAW_DB_FILE}" | tr -d ' ')"
        log "snapshot ${RAW_DB_FILE} ($(human_bytes "${RAW_SIZE}")) -> ${RAW_SNAP} (weekly W)"
        # Raw has no H4 30 min lock; still log step time under -v.
        sqlite_online_backup "${RAW_DB_FILE}" "${RAW_SNAP}" 0 "marstek_raw"
        [[ -f "${RAW_SNAP}" ]] || die "sqlite .backup produced no marstek_raw.db"
        RAW_SNAP_SIZE="$(wc -c < "${RAW_SNAP}" | tr -d ' ')"
        log "marstek_raw snapshot ok ($(human_bytes "${RAW_SNAP_SIZE}"))"
        INCLUDE_RAW=1
    else
        log "marstek_raw.db absent; weekly W will be warehouse-only"
    fi
elif [[ "${BACKUP_RAW}" == "0" ]]; then
    log "marstek_raw excluded (HP_BACKUP_MARSTEK_RAW=0)"
else
    log "marstek_raw skipped today (weekly W only; DOW=${DOW})"
fi

make_and_write() {
    local lane="$1"   # D | W | M
    local with_raw="${2:-0}"
    local zipname="power-db-${lane}-${STAMP}.zip"
    local zippath="${STAGE}/${zipname}"
    local zip_size pct base_size
    local t_zip
    t_zip="$(_now_s)"
    log "zip ${zipname} (raw=${with_raw})"
    if [[ "${with_raw}" == "1" && -f "${RAW_SNAP}" ]]; then
        base_size=$((WAREHOUSE_SNAP_SIZE + RAW_SNAP_SIZE))
        (
            cd "${SNAP_DIR}"
            zip -q -r "${zippath}" meter_history.db marstek_raw.db
        )
    else
        base_size="${WAREHOUSE_SNAP_SIZE}"
        (
            cd "${SNAP_DIR}"
            zip -q -r "${zippath}" meter_history.db
        )
    fi
    zip_size="$(wc -c < "${zippath}" | tr -d ' ')"
    # Reduction vs snapshot size (e.g. 72.3% smaller). Guard base_size=0.
    pct="$(awk -v z="${zip_size}" -v s="${base_size}" 'BEGIN {
        if (s <= 0) { print "n/a"; exit }
        printf "%.1f", (1 - z / s) * 100
    }')"
    log "zip size $(human_bytes "${zip_size}") (${pct}% reduction vs snapshot)"
    log "write ${zipname} -> ${DROP_DIR}/"
    cp -f "${zippath}" "${DROP_DIR}/${zipname}"
    vlog "lane ${lane}: zip+write done in $(elapsed_s "${t_zip}")s"
}

# Always daily warehouse; weekly W may include raw; monthly warehouse-only (H3).
make_and_write D 0
if [[ "${DOW}" == "7" ]]; then
    make_and_write W "${INCLUDE_RAW}"
fi
if [[ "${DOM}" == "01" ]]; then
    make_and_write M 0
fi

# Prune older power-db-* only (mtime retention; match WLW Ops8). Leave wlw-db-* alone.
t_prune="$(_now_s)"
log "prune power-db D>14d W>90d M>365d under ${DROP_DIR}"
find "${DROP_DIR}" -maxdepth 1 -type f -name 'power-db-D-*.zip' -mtime +14 -delete
find "${DROP_DIR}" -maxdepth 1 -type f -name 'power-db-W-*.zip' -mtime +90 -delete
find "${DROP_DIR}" -maxdepth 1 -type f -name 'power-db-M-*.zip' -mtime +365 -delete
vlog "prune done in $(elapsed_s "${t_prune}")s"

log "done"
# finish_log + cleanup via EXIT trap
