<?php
# --- file: marstek/index.php ---
/**
 * B1c Marstek status page (/marstek): live pack + link health.
 * B6: Live sliding graph from marstek_raw (1/2/5 min; 1 s poll; Grid+Battery+Solar).
 * B2b/B5: Force-charge (goal SOC + ±500 W Start/Cancel; live W re-apply).
 * B4: lifetime round-trip loss (chg - dis - usable) + calculated RTE %.
 * B5: usable-SOC %/h + max-discharge endurance HH:MM @ 2500 W.
 * B2c: mode switch (Native / Force / Peak+Sauna placeholders) + status pane restructure.
 * B2d: charge-cycle history table (physical Charge segments).
 * B2j: Hold mode (until date+time or indefinite) + B2i disables the mode bar.
 */
date_default_timezone_set('Europe/Brussels');
require_once dirname(__DIR__) . '/site_settings.php';
require_once __DIR__ . '/p1_drop.php';

const HP_FORCE_GOAL_SOC_MIN = 40.0;
const HP_FORCE_GOAL_SOC_MAX = 95.0;
const HP_FORCE_CHARGE_W_DEFAULT = 2000;
const HP_FORCE_CHARGE_W_MIN = 500;
const HP_FORCE_CHARGE_W_MAX = 2500;
const HP_FORCE_CHARGE_W_STEP = 500;
const HP_FORCE_CHARGE_W = HP_FORCE_CHARGE_W_DEFAULT; // back-compat
const HP_MAX_DISCHARGE_W = 2500;
const HP_CYCLE_PAGE_SIZE = 100;

/**
 * Ensure marstek_intent exists (poller also creates it). B5: charge_w column.
 */
function msk_ensure_intent_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS marstek_intent (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            intent_type TEXT NOT NULL,
            target_start_ts INTEGER,
            target_soc_pct REAL,
            duration_min INTEGER,
            status TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            applied_at INTEGER,
            charge_w INTEGER
        )'
    );
    $cols = [];
    $info = $pdo->query('PRAGMA table_info(marstek_intent)');
    if ($info) {
        while ($r = $info->fetch(PDO::FETCH_ASSOC)) {
            if (isset($r['name'])) {
                $cols[(string)$r['name']] = true;
            }
        }
    }
    if (!isset($cols['charge_w'])) {
        $pdo->exec('ALTER TABLE marstek_intent ADD COLUMN charge_w INTEGER');
    }
}

/**
 * B2d: durable charge-cycle history (poller also creates it).
 */
function msk_ensure_cycles_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS marstek_charge_cycles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            start_ts INTEGER NOT NULL,
            end_ts INTEGER,
            elapsed_sec INTEGER,
            reason TEXT,
            end_cause TEXT,
            soc_start REAL,
            soc_end REAL,
            soc_delta REAL,
            remaining_kwh_start REAL,
            remaining_kwh_end REAL,
            remaining_kwh_delta REAL,
            usable_kwh_start REAL,
            usable_kwh_end REAL,
            usable_kwh_delta REAL,
            max_net_draw_w INTEGER,
            avg_charge_w REAL,
            max_charge_w INTEGER,
            peak_15min_w REAL,
            goal_soc_pct REAL,
            setpoint_w INTEGER,
            intent_id INTEGER,
            status TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_msk_cycles_start ON marstek_charge_cycles(start_ts DESC)'
    );
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_msk_cycles_status ON marstek_charge_cycles(status, end_ts)'
    );
}

/**
 * Format unix ts for cycle table (local Europe/Brussels).
 */
function msk_cycle_ts_label($ts): string
{
    if ($ts === null || $ts === '' || !is_numeric($ts)) {
        return '—';
    }
    return date('d/m/Y H:i', (int)$ts);
}

/**
 * Format elapsed seconds as H:MM:SS or M:SS.
 */
function msk_cycle_elapsed_label($sec): string
{
    if ($sec === null || $sec === '' || !is_numeric($sec)) {
        return '—';
    }
    $s = max(0, (int)$sec);
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    $r = $s % 60;
    if ($h > 0) {
        return sprintf('%d:%02d:%02d', $h, $m, $r);
    }
    return sprintf('%d:%02d', $m, $r);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function msk_cycle_row_public(array $row): array
{
    $start = isset($row['start_ts']) && is_numeric($row['start_ts']) ? (int)$row['start_ts'] : null;
    $end = isset($row['end_ts']) && is_numeric($row['end_ts']) ? (int)$row['end_ts'] : null;
    $elapsed = null;
    if (isset($row['elapsed_sec']) && is_numeric($row['elapsed_sec'])) {
        $elapsed = (int)$row['elapsed_sec'];
    } elseif ($start !== null && ($row['status'] ?? '') === 'open') {
        $elapsed = max(0, time() - $start);
    }
    $socDelta = $row['soc_delta'] ?? null;
    $remDelta = $row['remaining_kwh_delta'] ?? null;
    $useDelta = $row['usable_kwh_delta'] ?? null;
    // Open rows: derive live deltas from start/current end columns.
    if (($row['status'] ?? '') === 'open') {
        if (
            ($socDelta === null || $socDelta === '')
            && isset($row['soc_start'], $row['soc_end'])
            && is_numeric($row['soc_start'])
            && is_numeric($row['soc_end'])
        ) {
            $socDelta = (float)$row['soc_end'] - (float)$row['soc_start'];
        }
        if (
            ($remDelta === null || $remDelta === '')
            && isset($row['remaining_kwh_start'], $row['remaining_kwh_end'])
            && is_numeric($row['remaining_kwh_start'])
            && is_numeric($row['remaining_kwh_end'])
        ) {
            $remDelta = (float)$row['remaining_kwh_end'] - (float)$row['remaining_kwh_start'];
        }
        if (
            ($useDelta === null || $useDelta === '')
            && isset($row['usable_kwh_start'], $row['usable_kwh_end'])
            && is_numeric($row['usable_kwh_start'])
            && is_numeric($row['usable_kwh_end'])
        ) {
            $useDelta = (float)$row['usable_kwh_end'] - (float)$row['usable_kwh_start'];
        }
    }
    return [
        'id' => isset($row['id']) ? (int)$row['id'] : 0,
        'status' => (string)($row['status'] ?? ''),
        'start_ts' => $start,
        'end_ts' => $end,
        'start_s' => msk_cycle_ts_label($start),
        'end_s' => $end === null ? '—' : msk_cycle_ts_label($end),
        'elapsed_sec' => $elapsed,
        'elapsed_s' => msk_cycle_elapsed_label($elapsed),
        'reason' => (string)($row['reason'] ?? '—'),
        'end_cause' => ($row['end_cause'] !== null && $row['end_cause'] !== '')
            ? (string)$row['end_cause']
            : '—',
        'soc_start' => msk_num($row['soc_start'] ?? null, 1),
        'soc_end' => msk_num($row['soc_end'] ?? null, 1),
        'soc_delta' => msk_num($socDelta, 1),
        'remaining_delta' => msk_num($remDelta, 3),
        'usable_delta' => msk_num($useDelta, 3),
        'max_net_draw_w' => msk_int($row['max_net_draw_w'] ?? null),
        'avg_charge_w' => msk_num($row['avg_charge_w'] ?? null, 0),
        'max_charge_w' => msk_int($row['max_charge_w'] ?? null),
        'peak_15min_w' => msk_num($row['peak_15min_w'] ?? null, 0),
        'goal_soc_pct' => msk_num($row['goal_soc_pct'] ?? null, 0),
        'setpoint_w' => msk_int($row['setpoint_w'] ?? null),
        'intent_id' => isset($row['intent_id']) && is_numeric($row['intent_id'])
            ? (int)$row['intent_id']
            : null,
    ];
}

/**
 * Optional float from request map.
 *
 * @param array<string, mixed> $src
 */
function msk_req_float(array $src, string $key): ?float
{
    if (!isset($src[$key]) || $src[$key] === '' || $src[$key] === null) {
        return null;
    }
    if (!is_numeric($src[$key])) {
        return null;
    }
    return (float)$src[$key];
}

/**
 * Optional int from request map.
 *
 * @param array<string, mixed> $src
 */
function msk_req_int(array $src, string $key): ?int
{
    if (!isset($src[$key]) || $src[$key] === '' || $src[$key] === null) {
        return null;
    }
    if (!is_numeric($src[$key])) {
        return null;
    }
    return (int)$src[$key];
}

/**
 * Parse local datetime-local (Europe/Brussels) to unix ts.
 *
 * @param array<string, mixed> $src
 */
function msk_req_local_ts(array $src, string $key): ?int
{
    if (!isset($src[$key]) || !is_string($src[$key])) {
        return null;
    }
    $raw = trim($src[$key]);
    if ($raw === '') {
        return null;
    }
    // datetime-local: YYYY-MM-DDTHH:MM or with seconds
    $raw = str_replace('T', ' ', $raw);
    $ts = strtotime($raw);
    if ($ts === false) {
        return null;
    }
    return (int)$ts;
}

/**
 * B2d.15 Option D: build WHERE for closed cycles from filter map.
 *
 * @param array<string, mixed> $f
 * @return array{0:string,1:list<mixed>}
 */
function msk_cycles_filter_sql(array $f): array
{
    $where = ["status = 'closed'"];
    $params = [];

    $startFrom = msk_req_local_ts($f, 'start_from');
    if ($startFrom !== null) {
        $where[] = 'start_ts >= ?';
        $params[] = $startFrom;
    }
    $startTo = msk_req_local_ts($f, 'start_to');
    if ($startTo !== null) {
        $where[] = 'start_ts <= ?';
        $params[] = $startTo;
    }
    $endFrom = msk_req_local_ts($f, 'end_from');
    if ($endFrom !== null) {
        $where[] = 'end_ts IS NOT NULL AND end_ts >= ?';
        $params[] = $endFrom;
    }
    $endTo = msk_req_local_ts($f, 'end_to');
    if ($endTo !== null) {
        $where[] = 'end_ts IS NOT NULL AND end_ts <= ?';
        $params[] = $endTo;
    }

    $elapsedMin = msk_req_int($f, 'elapsed_min');
    if ($elapsedMin !== null) {
        $where[] = 'elapsed_sec IS NOT NULL AND elapsed_sec >= ?';
        $params[] = $elapsedMin;
    }
    $elapsedMax = msk_req_int($f, 'elapsed_max');
    if ($elapsedMax !== null) {
        $where[] = 'elapsed_sec IS NOT NULL AND elapsed_sec <= ?';
        $params[] = $elapsedMax;
    }

    $reason = isset($f['reason']) ? trim((string)$f['reason']) : '';
    if ($reason === 'Force' || $reason === 'Native') {
        $where[] = 'reason = ?';
        $params[] = $reason;
    }

    $endCause = isset($f['end_cause']) ? trim((string)$f['end_cause']) : '';
    if ($endCause !== '' && $endCause !== 'All') {
        $where[] = 'end_cause = ?';
        $params[] = $endCause;
    }

    $rangeSpecs = [
        ['soc_start', 'soc_start_min', 'soc_start_max'],
        ['soc_end', 'soc_end_min', 'soc_end_max'],
        ['soc_delta', 'soc_delta_min', 'soc_delta_max'],
        ['remaining_kwh_delta', 'rem_delta_min', 'rem_delta_max'],
        ['usable_kwh_delta', 'use_delta_min', 'use_delta_max'],
        ['max_net_draw_w', 'max_import_min', 'max_import_max'],
        ['avg_charge_w', 'avg_chg_min', 'avg_chg_max'],
        ['max_charge_w', 'max_chg_min', 'max_chg_max'],
        ['peak_15min_w', 'peak15_min', 'peak15_max'],
        ['goal_soc_pct', 'goal_min', 'goal_max'],
        ['setpoint_w', 'setpoint_min', 'setpoint_max'],
    ];
    foreach ($rangeSpecs as $spec) {
        $col = $spec[0];
        $vmin = msk_req_float($f, $spec[1]);
        $vmax = msk_req_float($f, $spec[2]);
        if ($vmin !== null) {
            $where[] = "$col IS NOT NULL AND $col >= ?";
            $params[] = $vmin;
        }
        if ($vmax !== null) {
            $where[] = "$col IS NOT NULL AND $col <= ?";
            $params[] = $vmax;
        }
    }

    $intentId = msk_req_int($f, 'intent_id');
    if ($intentId !== null) {
        $where[] = 'intent_id = ?';
        $params[] = $intentId;
    }

    // Global search (Option A): substring across text-ish columns.
    $q = isset($f['q']) ? trim((string)$f['q']) : '';
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = '(
            IFNULL(reason, \'\') LIKE ?
            OR IFNULL(end_cause, \'\') LIKE ?
            OR CAST(IFNULL(soc_start, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(soc_end, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(soc_delta, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(remaining_kwh_delta, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(usable_kwh_delta, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(max_net_draw_w, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(avg_charge_w, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(max_charge_w, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(peak_15min_w, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(goal_soc_pct, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(setpoint_w, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(intent_id, \'\') AS TEXT) LIKE ?
            OR CAST(IFNULL(elapsed_sec, \'\') AS TEXT) LIKE ?
        )';
        for ($i = 0; $i < 15; $i++) {
            $params[] = $like;
        }
    }

    return [implode(' AND ', $where), $params];
}

/**
 * @param array<string, mixed> $filters
 * @return array{ok:bool, open:?array, rows:list<array>, page:int, page_size:int, total_closed:int, has_prev:bool, has_next:bool, filters:array}
 */
function msk_cycles_page(PDO $pdo, int $page, array $filters = []): array
{
    msk_ensure_cycles_schema($pdo);
    $pageSize = HP_CYCLE_PAGE_SIZE;
    if ($page < 0) {
        $page = 0;
    }
    $openRow = null;
    $openStmt = $pdo->query(
        "SELECT * FROM marstek_charge_cycles WHERE status = 'open' ORDER BY id DESC LIMIT 1"
    );
    if ($openStmt) {
        $o = $openStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($o)) {
            $openRow = msk_cycle_row_public($o);
        }
    }

    list($whereSql, $params) = msk_cycles_filter_sql($filters);
    $totalClosed = 0;
    $cntStmt = $pdo->prepare(
        "SELECT COUNT(*) AS c FROM marstek_charge_cycles WHERE $whereSql"
    );
    $cntStmt->execute($params);
    $cr = $cntStmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($cr) && isset($cr['c'])) {
        $totalClosed = (int)$cr['c'];
    }

    $offset = $page * $pageSize;
    $stmt = $pdo->prepare(
        "SELECT * FROM marstek_charge_cycles
         WHERE $whereSql
         ORDER BY start_ts DESC, id DESC
         LIMIT ? OFFSET ?"
    );
    $bind = $params;
    $bind[] = $pageSize;
    $bind[] = $offset;
    $stmt->execute($bind);
    $rows = [];
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (is_array($r)) {
            $rows[] = msk_cycle_row_public($r);
        }
    }
    $hasPrev = $page > 0;
    $hasNext = ($offset + $pageSize) < $totalClosed;
    return [
        'ok' => true,
        'open' => $openRow,
        'rows' => $rows,
        'page' => $page,
        'page_size' => $pageSize,
        'total_closed' => $totalClosed,
        'has_prev' => $hasPrev,
        'has_next' => $hasNext,
        'filters' => $filters,
    ];
}

/**
 * Clamp/snap charge W to allowed 500 W steps (500..2500).
 */
function msk_normalize_charge_w($raw): int
{
    if (!is_numeric($raw)) {
        return HP_FORCE_CHARGE_W_DEFAULT;
    }
    $w = (int)round(((float)$raw) / (float)HP_FORCE_CHARGE_W_STEP) * HP_FORCE_CHARGE_W_STEP;
    if ($w < HP_FORCE_CHARGE_W_MIN) {
        return HP_FORCE_CHARGE_W_MIN;
    }
    if ($w > HP_FORCE_CHARGE_W_MAX) {
        return HP_FORCE_CHARGE_W_MAX;
    }
    return $w;
}

/**
 * @return string|null error message
 */
function msk_validate_charge_w(int $w): ?string
{
    if ($w < HP_FORCE_CHARGE_W_MIN || $w > HP_FORCE_CHARGE_W_MAX) {
        return 'Charge power must be between ' . HP_FORCE_CHARGE_W_MIN . ' and ' . HP_FORCE_CHARGE_W_MAX . ' W.';
    }
    if ($w % HP_FORCE_CHARGE_W_STEP !== 0) {
        return 'Charge power must be a multiple of ' . HP_FORCE_CHARGE_W_STEP . ' W.';
    }
    return null;
}

/**
 * Format minutes as HH:MM (hours may exceed 24).
 */
function msk_format_hhmm(?int $totalMinutes): ?string
{
    if ($totalMinutes === null) {
        return null;
    }
    $mins = max(0, (int)$totalMinutes);
    $h = intdiv($mins, 60);
    $m = $mins % 60;
    return sprintf('%02d:%02d', $h, $m);
}

/**
 * B2c.13: lifetime RTE display (cap 100%) + EMS counter inconsistency flag.
 *
 * @param mixed $chg
 * @param mixed $dis
 * @return array{rte_pct: ?float, inconsistent: bool}
 */
function msk_rte_from_lifetime($chg, $dis): array
{
    $out = ['rte_pct' => null, 'inconsistent' => false];
    if (!is_numeric($chg) || !is_numeric($dis)) {
        return $out;
    }
    $c = (float)$chg;
    $d = (float)$dis;
    $out['inconsistent'] = ($d > $c);
    if ($c > 0.0) {
        $out['rte_pct'] = round(min(100.0, 100.0 * $d / $c), 1);
    }
    return $out;
}

/**
 * B2c.14: Homepower day charge/discharge kWh.
 * Open local day = live lifetime counter delta on readings; finished days = daily_history.
 * W-integral fallback only when lifetime counters are missing.
 *
 * @return array{chg: ?float, dis: ?float, src: string}
 */
function msk_homepower_day_kwh(PDO $pdo, string $day): array
{
    $today = date('Y-m-d');
    $dayStart = $day . ' 00:00:00';
    $nextDay = date('Y-m-d', strtotime($day . ' +1 day')) . ' 00:00:00';

    if ($day === $today) {
        try {
            $stmt = $pdo->prepare(
                "SELECT MIN(battery_chg_kwh) AS chg_min, MAX(battery_chg_kwh) AS chg_max,
                        MIN(battery_dis_kwh) AS dis_min, MAX(battery_dis_kwh) AS dis_max,
                        COUNT(battery_chg_kwh) AS n_chg, COUNT(battery_dis_kwh) AS n_dis
                 FROM readings
                 WHERE timestamp >= ? AND timestamp < ?
                   AND battery_chg_kwh IS NOT NULL"
            );
            $stmt->execute([$dayStart, $nextDay]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && (int)($row['n_chg'] ?? 0) >= 2) {
                $chgDelta = null;
                $disDelta = null;
                if ($row['chg_min'] !== null && $row['chg_max'] !== null) {
                    $delta = (float)$row['chg_max'] - (float)$row['chg_min'];
                    if ($delta >= -0.01) {
                        $chgDelta = round(max(0.0, $delta), 3);
                    }
                }
                if ($row['dis_min'] !== null && $row['dis_max'] !== null && (int)($row['n_dis'] ?? 0) >= 2) {
                    $delta = (float)$row['dis_max'] - (float)$row['dis_min'];
                    if ($delta >= -0.01) {
                        $disDelta = round(max(0.0, $delta), 3);
                    }
                }
                if ($chgDelta !== null || $disDelta !== null) {
                    return [
                        'chg' => $chgDelta,
                        'dis' => $disDelta,
                        'src' => 'live lifetime delta',
                    ];
                }
            }
        } catch (Throwable $e) {
            // fall through to W-integral
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT
                    SUM(CASE WHEN battery_power_w > 0 THEN battery_power_w ELSE 0 END) AS chg_w_sum,
                    SUM(CASE WHEN battery_power_w < 0 THEN -battery_power_w ELSE 0 END) AS dis_w_sum,
                    COUNT(battery_power_w) AS n
                 FROM readings
                 WHERE timestamp >= ? AND timestamp < ? AND battery_power_w IS NOT NULL"
            );
            $stmt->execute([$dayStart, $nextDay]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && (int)($row['n'] ?? 0) > 0) {
                return [
                    'chg' => round(((float)$row['chg_w_sum']) / 60.0 / 1000.0, 3),
                    'dis' => round(((float)$row['dis_w_sum']) / 60.0 / 1000.0, 3),
                    'src' => 'readings integral',
                ];
            }
        } catch (Throwable $e) {
            // ignore
        }
        return ['chg' => null, 'dis' => null, 'src' => ''];
    }

    // Finished calendar day: warehouse daily_history.
    try {
        $stmt = $pdo->prepare(
            'SELECT battery_charge_kwh, battery_discharge_kwh FROM daily_history WHERE date = ? LIMIT 1'
        );
        $stmt->execute([$day]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $chg = null;
            $dis = null;
            if ($row['battery_charge_kwh'] !== null && $row['battery_charge_kwh'] !== '') {
                $chg = (float)$row['battery_charge_kwh'];
            }
            if ($row['battery_discharge_kwh'] !== null && $row['battery_discharge_kwh'] !== '') {
                $dis = (float)$row['battery_discharge_kwh'];
            }
            if ($chg !== null || $dis !== null) {
                return ['chg' => $chg, 'dis' => $dis, 'src' => 'daily_history'];
            }
        }
    } catch (Throwable $e) {
        // older schema
    }
    return ['chg' => null, 'dis' => null, 'src' => ''];
}

/**
 * @return array<string, mixed>|null
 */
function msk_open_force_intent(PDO $pdo): ?array
{
    msk_ensure_intent_schema($pdo);
    $stmt = $pdo->query(
        "SELECT id, intent_type, target_soc_pct, status, created_at, applied_at, charge_w
         FROM marstek_intent
         WHERE intent_type = 'force_charge'
           AND status IN ('pending', 'active', 'cancel_requested')
         ORDER BY id DESC LIMIT 1"
    );
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    if ($row === false || !is_array($row)) {
        return null;
    }
    if (!isset($row['charge_w']) || $row['charge_w'] === null || $row['charge_w'] === '') {
        $row['charge_w'] = HP_FORCE_CHARGE_W_DEFAULT;
    } else {
        $row['charge_w'] = msk_normalize_charge_w($row['charge_w']);
    }
    return $row;
}

/**
 * Open B2j Hold intent, or null.
 *
 * @return array<string, mixed>|null
 */
function msk_open_hold_intent(PDO $pdo): ?array
{
    msk_ensure_intent_schema($pdo);
    $stmt = $pdo->query(
        "SELECT id, intent_type, target_start_ts, status, created_at, applied_at
         FROM marstek_intent
         WHERE intent_type = 'hold'
           AND status IN ('pending', 'active', 'cancel_requested')
         ORDER BY id DESC LIMIT 1"
    );
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    if ($row === false || !is_array($row)) {
        return null;
    }
    return $row;
}

/**
 * Request cancel of an open intent type. Returns true when a row was updated.
 */
function msk_cancel_open_intent(PDO $pdo, string $intentType): bool
{
    $open = $intentType === 'hold' ? msk_open_hold_intent($pdo) : msk_open_force_intent($pdo);
    if ($open === null) {
        return false;
    }
    $upd = $pdo->prepare(
        "UPDATE marstek_intent SET status = 'cancel_requested' WHERE id = ? AND status IN ('pending','active','cancel_requested')"
    );
    $upd->execute([(int)$open['id']]);
    return true;
}

$hp = hp_boot();
hp_require_ready($hp);
$settings = $hp['settings'];
$stored = $hp['stored'];
$pdo = $hp['pdo'];
$pageTitle = trim((string)($settings['site_page_title'] ?? '')) ?: 'Energy Dashboard';
$hpPalette = hp_chart_palette();

// B2i: dismiss the resolved idle-with-import banner and reset the fault count.
if (isset($_POST['p1_drop_dismiss']) && (string)$_POST['p1_drop_dismiss'] === '1') {
    hp_p1_drop_dismiss($pdo);
    header('Location: index.php');
    exit;
}

// B2b AJAX: force_charge intent start/cancel/status (no admin password; UI confirmation modal).
if (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $action = isset($_POST['action']) ? (string)$_POST['action'] : '';
    try {
        if ($action === 'intent_status') {
            $liveSoc = null;
            $liveJson = trim((string)($settings['marstek_live_json'] ?? ''));
            if ($liveJson !== '') {
                $decoded = json_decode($liveJson, true);
                if (is_array($decoded) && array_key_exists('soc_pct', $decoded) && $decoded['soc_pct'] !== null) {
                    $liveSoc = (float)$decoded['soc_pct'];
                }
            }
            $open = msk_open_force_intent($pdo);
            $hold = msk_open_hold_intent($pdo);
            echo json_encode([
                'ok' => true,
                'soc_pct' => $liveSoc,
                'charge_w_default' => HP_FORCE_CHARGE_W_DEFAULT,
                'charge_w_min' => HP_FORCE_CHARGE_W_MIN,
                'charge_w_max' => HP_FORCE_CHARGE_W_MAX,
                'charge_w_step' => HP_FORCE_CHARGE_W_STEP,
                'goal_min' => HP_FORCE_GOAL_SOC_MIN,
                'goal_max' => HP_FORCE_GOAL_SOC_MAX,
                'intent' => $open,
                'hold' => $hold,
                'p1_drop_active' => hp_p1_drop_show_active(
                    $settings,
                    hp_integration_filled($settings, 'marstek'),
                    hp_integration_active($settings, 'marstek', $stored),
                    __DIR__ . DIRECTORY_SEPARATOR . 'poller.heartbeat'
                ),
            ]);
            exit;
        }
        if ($action === 'hold_start' || $action === 'hold_cancel') {
            if (!hp_integration_filled($settings, 'marstek') || !hp_integration_active($settings, 'marstek', $stored)) {
                echo json_encode(['ok' => false, 'error' => 'Marstek is not active.']);
                exit;
            }
            $drop = hp_p1_drop_load($settings);
            if (($drop['state'] ?? '') === 'active') {
                echo json_encode(['ok' => false, 'error' => 'Battery idle fault is active. Modes stay disabled until it restores.']);
                exit;
            }
            msk_ensure_intent_schema($pdo);
            if ($action === 'hold_cancel') {
                if (!msk_cancel_open_intent($pdo, 'hold')) {
                    echo json_encode(['ok' => true, 'message' => 'No active Hold.']);
                    exit;
                }
                echo json_encode(['ok' => true, 'message' => 'De-hold requested.']);
                exit;
            }
            $indefinite = isset($_POST['indefinite']) && (string)$_POST['indefinite'] === '1';
            $untilTs = null;
            if (!$indefinite) {
                $untilTs = msk_req_local_ts($_POST, 'until_local');
                if ($untilTs === null) {
                    echo json_encode(['ok' => false, 'error' => 'Until date and time is required.']);
                    exit;
                }
                if ($untilTs <= time()) {
                    echo json_encode(['ok' => false, 'error' => 'Until time must be in the future.']);
                    exit;
                }
            }
            if (msk_open_hold_intent($pdo) !== null) {
                echo json_encode(['ok' => false, 'error' => 'Hold is already in progress. De-hold first.']);
                exit;
            }
            msk_cancel_open_intent($pdo, 'force_charge');
            $ins = $pdo->prepare(
                "INSERT INTO marstek_intent (intent_type, target_start_ts, status, created_at)
                 VALUES ('hold', ?, 'pending', ?)"
            );
            $ins->execute([$untilTs, time()]);
            echo json_encode([
                'ok' => true,
                'message' => $indefinite ? 'Hold started until de-hold.' : 'Hold started.',
                'intent_id' => (int)$pdo->lastInsertId(),
            ]);
            exit;
        }
        if ($action === 'intent_start' || $action === 'intent_cancel' || $action === 'intent_set_power') {
            if (!hp_integration_filled($settings, 'marstek') || !hp_integration_active($settings, 'marstek', $stored)) {
                echo json_encode(['ok' => false, 'error' => 'Marstek is not active.']);
                exit;
            }
            $drop = hp_p1_drop_load($settings);
            if (($drop['state'] ?? '') === 'active') {
                echo json_encode(['ok' => false, 'error' => 'Battery idle fault is active. Modes stay disabled until it restores.']);
                exit;
            }
            msk_ensure_intent_schema($pdo);
            if ($action === 'intent_cancel') {
                $open = msk_open_force_intent($pdo);
                if ($open === null) {
                    echo json_encode(['ok' => true, 'message' => 'No active force-charge.']);
                    exit;
                }
                $upd = $pdo->prepare(
                    "UPDATE marstek_intent SET status = 'cancel_requested' WHERE id = ? AND status IN ('pending','active','cancel_requested')"
                );
                $upd->execute([(int)$open['id']]);
                echo json_encode(['ok' => true, 'message' => 'Cancel requested.']);
                exit;
            }
            if ($action === 'intent_set_power') {
                // B5.3: live W change while pending/active -> poller re-applies.
                $open = msk_open_force_intent($pdo);
                if ($open === null) {
                    echo json_encode(['ok' => false, 'error' => 'No active force-charge to update.']);
                    exit;
                }
                $st = (string)($open['status'] ?? '');
                if ($st === 'cancel_requested') {
                    echo json_encode(['ok' => false, 'error' => 'Cancel already requested.']);
                    exit;
                }
                $wRaw = isset($_POST['charge_w']) ? (string)$_POST['charge_w'] : '';
                if (!is_numeric($wRaw)) {
                    echo json_encode(['ok' => false, 'error' => 'Charge power must be a number.']);
                    exit;
                }
                $w = msk_normalize_charge_w($wRaw);
                $wErr = msk_validate_charge_w($w);
                if ($wErr !== null) {
                    echo json_encode(['ok' => false, 'error' => $wErr]);
                    exit;
                }
                $upd = $pdo->prepare(
                    "UPDATE marstek_intent SET charge_w = ? WHERE id = ? AND status IN ('pending','active')"
                );
                $upd->execute([$w, (int)$open['id']]);
                echo json_encode([
                    'ok' => true,
                    'message' => 'Charge power set to ' . $w . ' W.',
                    'charge_w' => $w,
                    'intent' => msk_open_force_intent($pdo),
                ]);
                exit;
            }
            // intent_start
            $goalRaw = isset($_POST['goal_soc']) ? (string)$_POST['goal_soc'] : '';
            if (!is_numeric($goalRaw)) {
                echo json_encode(['ok' => false, 'error' => 'Goal SOC must be a number.']);
                exit;
            }
            $goal = (float)$goalRaw;
            if ($goal < HP_FORCE_GOAL_SOC_MIN || $goal > HP_FORCE_GOAL_SOC_MAX) {
                echo json_encode([
                    'ok' => false,
                    'error' => 'Goal SOC must be between ' . HP_FORCE_GOAL_SOC_MIN . '% and ' . HP_FORCE_GOAL_SOC_MAX . '%.',
                ]);
                exit;
            }
            $wRaw = isset($_POST['charge_w']) ? (string)$_POST['charge_w'] : (string)HP_FORCE_CHARGE_W_DEFAULT;
            if (!is_numeric($wRaw)) {
                echo json_encode(['ok' => false, 'error' => 'Charge power must be a number.']);
                exit;
            }
            $chargeW = msk_normalize_charge_w($wRaw);
            $wErr = msk_validate_charge_w($chargeW);
            if ($wErr !== null) {
                echo json_encode(['ok' => false, 'error' => $wErr]);
                exit;
            }
            $liveSoc = null;
            $liveJson = trim((string)($settings['marstek_live_json'] ?? ''));
            if ($liveJson !== '') {
                $decoded = json_decode($liveJson, true);
                if (is_array($decoded) && array_key_exists('soc_pct', $decoded) && $decoded['soc_pct'] !== null) {
                    $liveSoc = (float)$decoded['soc_pct'];
                }
            }
            if ($liveSoc === null) {
                echo json_encode(['ok' => false, 'error' => 'Current SOC unknown; wait for a live sample.']);
                exit;
            }
            if ($goal < $liveSoc) {
                echo json_encode(['ok' => false, 'error' => 'Goal SOC is below current SOC.']);
                exit;
            }
            if ($goal <= $liveSoc) {
                echo json_encode([
                    'ok' => true,
                    'already_at_goal' => true,
                    'message' => 'Already at or above goal SOC; nothing to do.',
                ]);
                exit;
            }
            $open = msk_open_force_intent($pdo);
            if ($open !== null) {
                echo json_encode(['ok' => false, 'error' => 'A force-charge is already in progress. Cancel it first.']);
                exit;
            }
            msk_cancel_open_intent($pdo, 'hold');
            $ins = $pdo->prepare(
                "INSERT INTO marstek_intent (intent_type, target_soc_pct, status, created_at, charge_w)
                 VALUES ('force_charge', ?, 'pending', ?, ?)"
            );
            $ins->execute([$goal, time(), $chargeW]);
            echo json_encode([
                'ok' => true,
                'message' => 'Force-charge started (goal ' . $goal . '% @ ' . $chargeW . ' W).',
                'intent_id' => (int)$pdo->lastInsertId(),
                'charge_w' => $chargeW,
            ]);
            exit;
        }
        echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => 'Server error.']);
    }
    exit;
}

// B6 AJAX: Live sliding chart from marstek_raw (Battery / Grid / Solar; no SOC).
if (isset($_GET['ajax']) && (string)$_GET['ajax'] === 'chart') {
    header('Content-Type: application/json; charset=utf-8');
    $win = (int)($_GET['window'] ?? 60);
    if ($win !== 60 && $win !== 120 && $win !== 300) {
        $win = 60;
    }
    $end = time();
    $start = $end - $win;
    $rawPath = dirname(hp_db_path()) . DIRECTORY_SEPARATOR . 'marstek_raw.db';
    $battery = [];
    $grid = [];
    $solar = [];
    $lastTs = 0;
    $err = null;
    if (!is_readable($rawPath)) {
        $err = 'marstek_raw.db not readable';
    } else {
        try {
            $raw = new PDO('sqlite:' . $rawPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            // Optional solar_w (B6); older DBs without the column still serve Grid/Battery.
            $hasSolar = false;
            $info = $raw->query('PRAGMA table_info(marstek_samples_1s)');
            if ($info) {
                while ($col = $info->fetch(PDO::FETCH_ASSOC)) {
                    if (isset($col['name']) && (string)$col['name'] === 'solar_w') {
                        $hasSolar = true;
                        break;
                    }
                }
            }
            $sql = $hasSolar
                ? 'SELECT ts, ac_power_w, p1_grid_w, solar_w FROM marstek_samples_1s
                   WHERE ts >= ? AND ts <= ? ORDER BY ts ASC'
                : 'SELECT ts, ac_power_w, p1_grid_w FROM marstek_samples_1s
                   WHERE ts >= ? AND ts <= ? ORDER BY ts ASC';
            $stmt = $raw->prepare($sql);
            $stmt->execute([$start, $end]);
            $lastGrid = null;
            $lastSolar = null;
            $lastBatt = null;
            $lastTs = 0;
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $ts = (int)($row['ts'] ?? 0);
                if ($ts <= 0) {
                    continue;
                }
                $lastTs = $ts;
                $ms = $ts * 1000;
                if ($row['ac_power_w'] !== null && $row['ac_power_w'] !== '') {
                    $lastBatt = (int)$row['ac_power_w'];
                    $battery[] = ['x' => $ms, 'y' => $lastBatt];
                }
                // Continuous line: hold last known grid/solar across sparse updates.
                if ($row['p1_grid_w'] !== null && $row['p1_grid_w'] !== '') {
                    $lastGrid = (int)$row['p1_grid_w'];
                }
                if ($lastGrid !== null) {
                    $grid[] = ['x' => $ms, 'y' => $lastGrid];
                }
                if ($hasSolar && isset($row['solar_w']) && $row['solar_w'] !== null && $row['solar_w'] !== '') {
                    $lastSolar = (int)$row['solar_w'];
                }
                if ($lastSolar !== null) {
                    $solar[] = ['x' => $ms, 'y' => $lastSolar];
                }
            }
            // Tip from live JSON when newer than last flushed raw row (covers flush lag).
            $liveRawTip = trim((string)($settings['marstek_live_json'] ?? ''));
            if ($liveRawTip !== '') {
                $tip = json_decode($liveRawTip, true);
                if (is_array($tip) && isset($tip['ts']) && is_numeric($tip['ts'])) {
                    $tipTs = (int)$tip['ts'];
                    if ($tipTs > $lastTs && $tipTs >= $start && $tipTs <= $end + 2) {
                        $tipMs = $tipTs * 1000;
                        if (isset($tip['ac_power_w']) && is_numeric($tip['ac_power_w'])) {
                            $lastBatt = (int)$tip['ac_power_w'];
                            $battery[] = ['x' => $tipMs, 'y' => $lastBatt];
                        }
                        if (isset($tip['p1_grid_w']) && is_numeric($tip['p1_grid_w'])) {
                            $lastGrid = (int)$tip['p1_grid_w'];
                        }
                        if ($lastGrid !== null) {
                            $grid[] = ['x' => $tipMs, 'y' => $lastGrid];
                        }
                        if (isset($tip['solar_w']) && is_numeric($tip['solar_w'])) {
                            $lastSolar = (int)$tip['solar_w'];
                        }
                        if ($lastSolar !== null) {
                            $solar[] = ['x' => $tipMs, 'y' => $lastSolar];
                        }
                        $lastTs = $tipTs;
                    }
                }
            }
        } catch (Throwable $e) {
            $err = 'raw query failed';
        }
    }
    echo json_encode([
        'ok' => ($err === null),
        'error' => $err,
        'start' => $start,
        'end' => $end,
        'data_end' => isset($lastTs) ? (int)$lastTs : null,
        'window' => $win,
        'battery' => $battery,
        'grid' => $grid,
        'solar' => $solar,
    ]);
    exit;
}

/**
 * B2c: refresh status tiles from live JSON + warehouse (5 s Live checkbox).
 *
 * @return array<string, mixed>
 */
function msk_status_snapshot(PDO $pdo, array $settings): array
{
    $storedFresh = hp_load_stored($pdo);
    $settingsFresh = hp_merge_settings($storedFresh);

    $live = [
        'soc_pct' => null,
        'ac_power_w' => null,
        'dc_power_w' => null,
        'fault_code' => null,
        'fault_label' => '',
        'ts' => null,
        'power_state' => null,
        'hold_deadband_w' => 50,
        'capacity_kwh' => null,
        'capacity_source' => null,
        'remaining_kwh' => null,
        'usable_kwh' => null,
        'usable_pct' => null,
        'headroom_kwh' => null,
        'soc_floor_pct' => 12.0,
        'batt_v' => null,
        'batt_a' => null,
        'cycles' => null,
        'cell_min_v' => null,
        'cell_max_v' => null,
        'cell_delta_v' => null,
        'total_chg_kwh' => null,
        'total_dis_kwh' => null,
        'daily_chg_kwh' => null,
        'daily_dis_kwh' => null,
        'monthly_chg_kwh' => null,
        'monthly_dis_kwh' => null,
        'rte_pct' => null,
        'roundtrip_lost_kwh' => null,
        'soc_rate_pct_per_h' => null,
        'max_discharge_w' => HP_MAX_DISCHARGE_W,
        'endurance_minutes' => null,
        'endurance_hhmm' => null,
        'work_mode' => null,
        'work_mode_label' => '',
        'inv_state' => null,
        'rs485_control' => null,
    ];
    $liveRaw = trim((string)($settingsFresh['marstek_live_json'] ?? ''));
    if ($liveRaw !== '') {
        $decoded = json_decode($liveRaw, true);
        if (is_array($decoded)) {
            $live = array_merge($live, $decoded);
        }
    }

    $mskLost = null;
    if (
        isset($live['total_chg_kwh'], $live['total_dis_kwh'], $live['usable_kwh'])
        && is_numeric($live['total_chg_kwh'])
        && is_numeric($live['total_dis_kwh'])
        && is_numeric($live['usable_kwh'])
    ) {
        $mskLost = (float)$live['total_chg_kwh'] - (float)$live['total_dis_kwh'] - (float)$live['usable_kwh'];
    } elseif (isset($live['roundtrip_lost_kwh']) && is_numeric($live['roundtrip_lost_kwh'])) {
        $mskLost = (float)$live['roundtrip_lost_kwh'];
    }
    if ($mskLost !== null && $mskLost < 0) {
        $mskLost = 0.0;
    }
    $live['roundtrip_lost_kwh'] = $mskLost;

    // B2c.13: always recompute capped RTE from lifetime EMS (survives stale poller JSON).
    $rteInfo = msk_rte_from_lifetime($live['total_chg_kwh'] ?? null, $live['total_dis_kwh'] ?? null);
    $live['rte_pct'] = $rteInfo['rte_pct'];
    $live['ems_counters_inconsistent'] = $rteInfo['inconsistent'];

    $deadband = isset($live['hold_deadband_w']) && is_numeric($live['hold_deadband_w'])
        ? (int)$live['hold_deadband_w']
        : 50;
    $floorPct = isset($live['soc_floor_pct']) && is_numeric($live['soc_floor_pct'])
        ? (float)$live['soc_floor_pct']
        : 12.0;
    $maxDisW = isset($live['max_discharge_w']) && is_numeric($live['max_discharge_w'])
        ? (int)$live['max_discharge_w']
        : HP_MAX_DISCHARGE_W;
    $live['max_discharge_w'] = $maxDisW;

    $socRate = null;
    if (isset($live['soc_rate_pct_per_h']) && is_numeric($live['soc_rate_pct_per_h'])) {
        $socRate = (float)$live['soc_rate_pct_per_h'];
    } elseif (
        isset($live['ac_power_w'], $live['capacity_kwh'])
        && is_numeric($live['ac_power_w'])
        && is_numeric($live['capacity_kwh'])
    ) {
        $acW = (float)$live['ac_power_w'];
        if (abs($acW) > $deadband) {
            $spanKwh = (float)$live['capacity_kwh'] * max(0.0, (100.0 - $floorPct) / 100.0);
            if ($spanKwh > 0) {
                $socRate = round(($acW / ($spanKwh * 1000.0)) * 100.0, 1);
            }
        }
    }
    $live['soc_rate_pct_per_h'] = $socRate;

    $enduranceMin = null;
    if (isset($live['endurance_minutes']) && is_numeric($live['endurance_minutes'])) {
        $enduranceMin = (int)$live['endurance_minutes'];
    } elseif (isset($live['usable_kwh']) && is_numeric($live['usable_kwh']) && $maxDisW > 0) {
        $enduranceMin = (int)round(((float)$live['usable_kwh'] / ($maxDisW / 1000.0)) * 60.0);
    }
    $live['endurance_minutes'] = $enduranceMin;
    if (!isset($live['endurance_hhmm']) || $live['endurance_hhmm'] === null || $live['endurance_hhmm'] === '') {
        $live['endurance_hhmm'] = msk_format_hhmm($enduranceMin);
    }

    $sampleAge = null;
    if (isset($live['ts']) && is_numeric($live['ts']) && (int)$live['ts'] > 0) {
        $sampleAge = time() - (int)$live['ts'];
    }

    $powerState = trim((string)($live['power_state'] ?? ''));
    if ($powerState === '' && isset($live['ac_power_w']) && $live['ac_power_w'] !== null && $live['ac_power_w'] !== '') {
        $w = (float)$live['ac_power_w'];
        if ($w > $deadband) {
            $powerState = 'Charge';
        } elseif ($w < -$deadband) {
            $powerState = 'Discharge';
        } else {
            $powerState = 'Hold';
        }
    }

    $hbTs = 0;
    $hbFile = __DIR__ . DIRECTORY_SEPARATOR . 'poller.heartbeat';
    if (is_readable($hbFile)) {
        $hbRawFile = trim((string)@file_get_contents($hbFile));
        if (is_numeric($hbRawFile)) {
            $hbTs = (int)$hbRawFile;
        } else {
            $hbMtime = @filemtime($hbFile);
            if ($hbMtime !== false) {
                $hbTs = (int)$hbMtime;
            }
        }
    }
    if ($hbTs <= 0) {
        $hbRaw = trim((string)($settingsFresh['marstek_poller_heartbeat_ts'] ?? ''));
        $hbTs = is_numeric($hbRaw) ? (int)$hbRaw : 0;
    }
    $hbAge = $hbTs > 0 ? (time() - $hbTs) : null;
    $hbStale = ($hbAge === null || $hbAge > 10);
    $linkOk = trim((string)($settingsFresh['marstek_link_ok'] ?? '')) === '1';

    $restartRaw = trim((string)($settingsFresh['marstek_poller_last_restart_ts'] ?? ''));
    $restartTs = is_numeric($restartRaw) ? (int)$restartRaw : 0;
    $restartReason = trim((string)($settingsFresh['marstek_poller_last_restart_reason'] ?? ''));
    $restartLabel = $restartTs > 0 ? date('d/m/Y H:i', $restartTs) : '';

    $wm = trim((string)($live['work_mode_label'] ?? ''));
    if ($wm === '' && $live['work_mode'] !== null && $live['work_mode'] !== '') {
        $wm = 'raw ' . (string)$live['work_mode'];
    }

    $today = date('Y-m-d');
    $monthKey = date('Y-m');
    $whMonthChg = null;
    $whMonthDis = null;
    $hpDay = msk_homepower_day_kwh($pdo, $today);
    $hpDayChg = $hpDay['chg'];
    $hpDayDis = $hpDay['dis'];
    $hpDaySrc = $hpDay['src'];
    try {
        $stmt = $pdo->prepare(
            'SELECT battery_charge_kwh, battery_discharge_kwh FROM monthly_history WHERE year_month = ? LIMIT 1'
        );
        $stmt->execute([$monthKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($row['battery_charge_kwh'] !== null && $row['battery_charge_kwh'] !== '') {
                $whMonthChg = (float)$row['battery_charge_kwh'];
            }
            if ($row['battery_discharge_kwh'] !== null && $row['battery_discharge_kwh'] !== '') {
                $whMonthDis = (float)$row['battery_discharge_kwh'];
            }
        }
    } catch (Throwable $e) {
        // older schema
    }

    $rateStr = '—';
    if ($live['soc_rate_pct_per_h'] !== null && $live['soc_rate_pct_per_h'] !== '') {
        $rate = (float)$live['soc_rate_pct_per_h'];
        $rateStr = ($rate > 0 ? '+' : '') . number_format($rate, 1, '.', '') . ' %/h';
    }

    $hbText = 'No heartbeat';
    if ($hbAge !== null) {
        $hbText = ($hbStale ? 'Stale' : 'Fresh') . ' (' . (int)$hbAge . ' s)';
    }

    return [
        'ok' => true,
        'soc_pct' => $live['soc_pct'],
        'soc_pct_s' => msk_num($live['soc_pct'], 1) . (($live['soc_pct'] !== null && $live['soc_pct'] !== '') ? '%' : ''),
        'power_state' => $powerState !== '' ? $powerState : '—',
        'remaining_kwh_s' => msk_num($live['remaining_kwh'], 2) . (($live['remaining_kwh'] !== null && $live['remaining_kwh'] !== '') ? ' kWh' : ''),
        'usable_kwh_s' => msk_num($live['usable_kwh'], 2) . (($live['usable_kwh'] !== null && $live['usable_kwh'] !== '') ? ' kWh' : ''),
        'usable_pct_s' => msk_num($live['usable_pct'], 1) . (($live['usable_pct'] !== null && $live['usable_pct'] !== '') ? '% usable' : ''),
        'soc_floor_pct_s' => msk_num($live['soc_floor_pct'], 0),
        'work_mode_s' => $wm !== '' ? $wm : '—',
        'work_mode_anomaly' => (($wm !== '' ? $wm : '—') !== 'Self consumption'),
        'work_mode_anomaly_title' => 'Expected: Self consumption. Our control uses Modbus overrides on top of that mode. This value should not appear in normal operation.',
        'inv_state' => $live['inv_state'],
        'headroom_kwh_s' => msk_num($live['headroom_kwh'], 2) . (($live['headroom_kwh'] !== null && $live['headroom_kwh'] !== '') ? ' kWh' : ''),
        'soc_rate_s' => $rateStr,
        'endurance_hhmm' => ($live['endurance_hhmm'] !== null && $live['endurance_hhmm'] !== '') ? (string)$live['endurance_hhmm'] : '—',
        'max_discharge_w' => $maxDisW,
        'rte_pct_s' => msk_num($live['rte_pct'], 1) . (($live['rte_pct'] !== null && $live['rte_pct'] !== '') ? '%' : ''),
        'ems_counters_inconsistent' => !empty($live['ems_counters_inconsistent']),
        'lost_kwh_s' => msk_num($live['roundtrip_lost_kwh'], 2) . (($live['roundtrip_lost_kwh'] !== null && $live['roundtrip_lost_kwh'] !== '') ? ' kWh' : ''),
        'total_chg_s' => msk_num($live['total_chg_kwh'], 2) . (($live['total_chg_kwh'] !== null && $live['total_chg_kwh'] !== '') ? ' kWh' : ''),
        'total_dis_s' => msk_num($live['total_dis_kwh'], 2) . (($live['total_dis_kwh'] !== null && $live['total_dis_kwh'] !== '') ? ' kWh' : ''),
        'ems_month_chg_s' => msk_num($live['monthly_chg_kwh'], 2) . (($live['monthly_chg_kwh'] !== null && $live['monthly_chg_kwh'] !== '') ? ' kWh' : ''),
        'ems_month_dis_s' => msk_num($live['monthly_dis_kwh'], 2) . (($live['monthly_dis_kwh'] !== null && $live['monthly_dis_kwh'] !== '') ? ' kWh' : ''),
        'ems_day_chg_s' => msk_num($live['daily_chg_kwh'], 2) . (($live['daily_chg_kwh'] !== null && $live['daily_chg_kwh'] !== '') ? ' kWh' : ''),
        'ems_day_dis_s' => msk_num($live['daily_dis_kwh'], 2) . (($live['daily_dis_kwh'] !== null && $live['daily_dis_kwh'] !== '') ? ' kWh' : ''),
        'hp_month_chg_s' => msk_num($whMonthChg, 3) . ($whMonthChg !== null ? ' kWh' : ''),
        'hp_month_dis_s' => msk_num($whMonthDis, 3) . ($whMonthDis !== null ? ' kWh' : ''),
        'hp_day_chg_s' => msk_num($hpDayChg, 3) . ($hpDayChg !== null ? ' kWh' : ''),
        'hp_day_dis_s' => msk_num($hpDayDis, 3) . ($hpDayDis !== null ? ' kWh' : ''),
        'hp_day_src' => $hpDaySrc,
        'link_ok' => $linkOk,
        'link_s' => $linkOk ? 'OK' : 'Fail / unknown',
        'hb_stale' => $hbStale,
        'hb_s' => $hbText,
        'sample_age_s' => $sampleAge === null ? '—' : ((int)$sampleAge . ' s'),
        'restart_s' => $restartLabel !== ''
            ? ($restartLabel . ($restartReason !== '' ? ' · ' . $restartReason : ''))
            : '—',
        'ac_power_w_s' => msk_int($live['ac_power_w']) . (($live['ac_power_w'] !== null && $live['ac_power_w'] !== '') ? ' W' : ''),
        'dc_power_w_s' => msk_int($live['dc_power_w']) . (($live['dc_power_w'] !== null && $live['dc_power_w'] !== '') ? ' W' : ''),
        'capacity_kwh_s' => msk_num($live['capacity_kwh'], 2) . (($live['capacity_kwh'] !== null && $live['capacity_kwh'] !== '') ? ' kWh' : ''),
        'batt_v_s' => msk_num($live['batt_v'], 1) . (($live['batt_v'] !== null && $live['batt_v'] !== '') ? ' V' : ''),
        'batt_a_s' => msk_num($live['batt_a'], 2) . (($live['batt_a'] !== null && $live['batt_a'] !== '') ? ' A' : ''),
        'cycles_s' => msk_int($live['cycles']),
        'cell_s' => msk_num($live['cell_min_v'], 3) . ' / ' . msk_num($live['cell_max_v'], 3) . ' V',
        'cell_delta_s' => 'Δ ' . msk_num($live['cell_delta_v'], 3) . ' V',
        'rs485_s' => ($live['rs485_control'] !== null && $live['rs485_control'] !== '')
            ? (string)$live['rs485_control']
            : '—',
        'fault_s' => (!empty($live['fault_label']) || (!empty($live['fault_code']) && (int)$live['fault_code'] !== 0))
            ? (string)($live['fault_label'] !== '' ? $live['fault_label'] : ('code ' . $live['fault_code']))
            : '',
        // unused arg kept for call-site clarity
        '_settings_ip' => trim((string)($settings['marstek_ip'] ?? '')),
    ];
}

if (isset($_GET['ajax']) && (string)$_GET['ajax'] === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        echo json_encode(msk_status_snapshot($pdo, $settings));
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => 'Status refresh failed.']);
    }
    exit;
}

if (isset($_GET['ajax']) && (string)$_GET['ajax'] === 'cycles') {
    header('Content-Type: application/json; charset=utf-8');
    $page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 0;
    try {
        echo json_encode(msk_cycles_page($pdo, $page, $_GET));
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => 'Charge-cycle list failed.']);
    }
    exit;
}

$configured = hp_integration_filled($settings, 'marstek');
$active = hp_integration_active($settings, 'marstek', $stored);
$p1DropHeartbeat = __DIR__ . DIRECTORY_SEPARATOR . 'poller.heartbeat';
$p1DropRec = hp_p1_drop_load($settings);
$p1DropShowActive = hp_p1_drop_show_active($settings, $configured, $active, $p1DropHeartbeat);
$p1DropShowResolved = hp_p1_drop_show_resolved($settings, $configured, $active);

// H3: health SoT is poller.heartbeat beside this page; legacy app_settings is fallback.
$hbTs = 0;
$hbFile = __DIR__ . DIRECTORY_SEPARATOR . 'poller.heartbeat';
if (is_readable($hbFile)) {
    $hbRawFile = trim((string)@file_get_contents($hbFile));
    if (is_numeric($hbRawFile)) {
        $hbTs = (int)$hbRawFile;
    } else {
        $hbMtime = @filemtime($hbFile);
        if ($hbMtime !== false) {
            $hbTs = (int)$hbMtime;
        }
    }
}
if ($hbTs <= 0) {
    $hbRaw = trim((string)($settings['marstek_poller_heartbeat_ts'] ?? ''));
    $hbTs = is_numeric($hbRaw) ? (int)$hbRaw : 0;
}
$hbAge = $hbTs > 0 ? (time() - $hbTs) : null;
$hbStale = ($hbAge === null || $hbAge > 10);

$linkOk = trim((string)($settings['marstek_link_ok'] ?? '')) === '1';
$rawWarn = trim((string)($settings['marstek_raw_size_warn'] ?? '')) === '1';

$restartRaw = trim((string)($settings['marstek_poller_last_restart_ts'] ?? ''));
$restartTs = is_numeric($restartRaw) ? (int)$restartRaw : 0;
$restartReason = trim((string)($settings['marstek_poller_last_restart_reason'] ?? ''));
$restartLabel = '';
if ($restartTs > 0) {
    $restartLabel = date('d/m/Y H:i', $restartTs);
}

$live = [
    'soc_pct' => null,
    'ac_power_w' => null,
    'dc_power_w' => null,
    'fault_code' => null,
    'fault_label' => '',
    'p1_grid_w' => null,
    'solar_w' => null,
    'house_w' => null,
    'imbalance_w' => null,
    'solar_missing' => true,
    'ts' => null,
    'power_state' => null,
    'hold_deadband_w' => 50,
    'capacity_kwh' => null,
    'capacity_source' => null,
    'remaining_kwh' => null,
    'usable_kwh' => null,
    'usable_pct' => null,
    'headroom_kwh' => null,
    'soc_floor_pct' => 12.0,
    'batt_v' => null,
    'batt_a' => null,
    'cycles' => null,
    'cell_min_v' => null,
    'cell_max_v' => null,
    'cell_delta_v' => null,
    'total_chg_kwh' => null,
    'total_dis_kwh' => null,
    'daily_chg_kwh' => null,
    'daily_dis_kwh' => null,
    'monthly_chg_kwh' => null,
    'monthly_dis_kwh' => null,
    'rte_pct' => null,
    'roundtrip_lost_kwh' => null,
    'soc_rate_pct_per_h' => null,
    'max_discharge_w' => HP_MAX_DISCHARGE_W,
    'endurance_minutes' => null,
    'endurance_hhmm' => null,
    'work_mode' => null,
    'work_mode_label' => '',
    'inv_state' => null,
    'rs485_control' => null,
];
$liveRaw = trim((string)($settings['marstek_live_json'] ?? ''));
if ($liveRaw !== '') {
    $decoded = json_decode($liveRaw, true);
    if (is_array($decoded)) {
        $live = array_merge($live, $decoded);
    }
}

// B4 / B2c.13b: lost = max(0, lifetime chg - dis - usable). Recompute from EMS + usable.
$mskLost = null;
if (
    isset($live['total_chg_kwh'], $live['total_dis_kwh'], $live['usable_kwh'])
    && is_numeric($live['total_chg_kwh'])
    && is_numeric($live['total_dis_kwh'])
    && is_numeric($live['usable_kwh'])
) {
    $mskLost = (float)$live['total_chg_kwh'] - (float)$live['total_dis_kwh'] - (float)$live['usable_kwh'];
    if ($mskLost < 0.0) {
        $mskLost = 0.0;
    }
    $mskLost = round($mskLost, 3);
} elseif (isset($live['roundtrip_lost_kwh']) && is_numeric($live['roundtrip_lost_kwh'])) {
    $mskLost = max(0.0, (float)$live['roundtrip_lost_kwh']);
}
$live['roundtrip_lost_kwh'] = $mskLost;

// B2c.13: capped RTE + inconsistency flag (do not trust uncapped poller JSON).
$rteInfo = msk_rte_from_lifetime($live['total_chg_kwh'] ?? null, $live['total_dis_kwh'] ?? null);
$live['rte_pct'] = $rteInfo['rte_pct'];
$emsCountersInconsistent = $rteInfo['inconsistent'];
$live['ems_counters_inconsistent'] = $emsCountersInconsistent;

// B5: usable-SOC %/h from live Battery W; endurance HH:MM at max discharge.
$deadbandEarly = isset($live['hold_deadband_w']) && is_numeric($live['hold_deadband_w'])
    ? (int)$live['hold_deadband_w']
    : 50;
$floorPct = isset($live['soc_floor_pct']) && is_numeric($live['soc_floor_pct'])
    ? (float)$live['soc_floor_pct']
    : 12.0;
$maxDisW = isset($live['max_discharge_w']) && is_numeric($live['max_discharge_w'])
    ? (int)$live['max_discharge_w']
    : HP_MAX_DISCHARGE_W;
$live['max_discharge_w'] = $maxDisW;

$socRate = null;
if (isset($live['soc_rate_pct_per_h']) && is_numeric($live['soc_rate_pct_per_h'])) {
    $socRate = (float)$live['soc_rate_pct_per_h'];
} elseif (
    isset($live['ac_power_w'], $live['capacity_kwh'])
    && is_numeric($live['ac_power_w'])
    && is_numeric($live['capacity_kwh'])
) {
    $acW = (float)$live['ac_power_w'];
    if (abs($acW) > $deadbandEarly) {
        $spanKwh = (float)$live['capacity_kwh'] * max(0.0, (100.0 - $floorPct) / 100.0);
        if ($spanKwh > 0.0) {
            $socRate = round(($acW / ($spanKwh * 1000.0)) * 100.0, 1);
        }
    }
}
$live['soc_rate_pct_per_h'] = $socRate;

$enduranceMin = null;
if (isset($live['endurance_minutes']) && is_numeric($live['endurance_minutes'])) {
    $enduranceMin = (int)$live['endurance_minutes'];
} elseif (isset($live['usable_kwh']) && is_numeric($live['usable_kwh']) && $maxDisW > 0) {
    $enduranceMin = (int)round(((float)$live['usable_kwh'] / ($maxDisW / 1000.0)) * 60.0);
}
$live['endurance_minutes'] = $enduranceMin;
if (!isset($live['endurance_hhmm']) || $live['endurance_hhmm'] === null || $live['endurance_hhmm'] === '') {
    $live['endurance_hhmm'] = msk_format_hhmm($enduranceMin);
}

$sampleAge = null;
if (isset($live['ts']) && is_numeric($live['ts']) && (int)$live['ts'] > 0) {
    $sampleAge = time() - (int)$live['ts'];
}

$deadband = isset($live['hold_deadband_w']) && is_numeric($live['hold_deadband_w'])
    ? (int)$live['hold_deadband_w']
    : 50;
$powerState = trim((string)($live['power_state'] ?? ''));
if ($powerState === '' && isset($live['ac_power_w']) && $live['ac_power_w'] !== null && $live['ac_power_w'] !== '') {
    $w = (float)$live['ac_power_w'];
    if ($w > $deadband) {
        $powerState = 'Charge';
    } elseif ($w < -$deadband) {
        $powerState = 'Discharge';
    } else {
        $powerState = 'Hold';
    }
}

/**
 * Format helper: em dash when null/empty.
 *
 * @param mixed $value
 * @param int $decimals
 */
function msk_num($value, int $decimals = 1): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    if (!is_numeric($value)) {
        return '—';
    }
    return number_format((float)$value, $decimals, '.', '');
}

/**
 * @param mixed $value
 */
function msk_int($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    if (!is_numeric($value)) {
        return '—';
    }
    return (string)(int)round((float)$value);
}

// Homepower day/month. B2c.14 open day = live lifetime delta; B2c.15 month = warehouse sum.
$today = date('Y-m-d');
$monthKey = date('Y-m');
$whMonthChg = null;
$whMonthDis = null;
$hpDay = msk_homepower_day_kwh($pdo, $today);
$hpDayChg = $hpDay['chg'];
$hpDayDis = $hpDay['dis'];
$hpDaySrc = $hpDay['src'];

try {
    $stmt = $pdo->prepare(
        'SELECT battery_charge_kwh, battery_discharge_kwh FROM monthly_history WHERE year_month = ? LIMIT 1'
    );
    $stmt->execute([$monthKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        if ($row['battery_charge_kwh'] !== null && $row['battery_charge_kwh'] !== '') {
            $whMonthChg = (float)$row['battery_charge_kwh'];
        }
        if ($row['battery_discharge_kwh'] !== null && $row['battery_discharge_kwh'] !== '') {
            $whMonthDis = (float)$row['battery_discharge_kwh'];
        }
    }
} catch (Throwable $e) {
    // Column may be absent on older DBs.
}

$ip = trim((string)($settings['marstek_ip'] ?? ''));
$unit = trim((string)($settings['marstek_unit_id'] ?? '1'));
$capSource = trim((string)($live['capacity_source'] ?? ''));
$capSourceLabel = $capSource === 'modbus_32105' ? 'Modbus 32105' : ($capSource !== '' ? $capSource : '—');

$wmLabel = trim((string)($live['work_mode_label'] ?? ''));
if ($wmLabel === '' && $live['work_mode'] !== null && $live['work_mode'] !== '') {
    $wmLabel = 'raw ' . (string)$live['work_mode'];
}
// B2c.16: expected EMS work mode is Self consumption; anything else is an anomaly.
$wmDisplay = $wmLabel !== '' ? $wmLabel : '—';
$wmAnomaly = ($wmDisplay !== 'Self consumption');
$wmAnomalyTitle = 'Expected: Self consumption. Our control uses Modbus overrides on top of that mode. This value should not appear in normal operation.';
$socRateLabel = '—';
if ($live['soc_rate_pct_per_h'] !== null && $live['soc_rate_pct_per_h'] !== '') {
    $rateTmp = (float)$live['soc_rate_pct_per_h'];
    $socRateLabel = ($rateTmp > 0 ? '+' : '') . msk_num($rateTmp, 1) . ' %/h';
}
$hbLabel = 'No heartbeat';
if ($hbAge !== null) {
    $hbLabel = ($hbStale ? 'Stale' : 'Fresh') . ' (' . (int)$hbAge . ' s)';
}
$restartCombined = '—';
if ($restartLabel !== '') {
    $restartCombined = $restartLabel . ($restartReason !== '' ? ' · ' . $restartReason : '');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Marstek - <?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="../chart_yaxis.js?v=a31b"></script>
</head>
<body class="bg-slate-50 text-slate-900 min-h-screen">
<main class="max-w-6xl mx-auto px-4 py-8 space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Battery</p>
            <h1 class="text-2xl font-bold">Marstek status</h1>
        </div>
        <div class="flex gap-3 text-sm">
            <a href="../" class="text-indigo-600 hover:underline">Dashboard</a>
            <a href="../settings.php" class="text-indigo-600 hover:underline">Settings</a>
        </div>
    </div>

    <?php if (!$configured): ?>
        <div class="bg-white border border-slate-200 rounded-2xl p-6 text-sm text-slate-600">
            Marstek is not configured. Open Settings, enter the Venus IP and Modbus unit ID, then Save.
        </div>
    <?php else: ?>
        <?php if (!$active): ?>
            <div class="bg-rose-50 border border-rose-200 text-rose-800 rounded-2xl p-4 text-sm">
                Marstek is configured but inactive. Fix connectivity on Settings and Save to re-probe.
            </div>
        <?php endif; ?>

        <?php if ($p1DropShowActive): ?>
            <div class="bg-rose-50 border-l-4 border-rose-500 p-3.5 rounded-r-xl shadow-sm text-rose-800 text-xs sm:text-sm font-semibold">
                <?= htmlspecialchars(hp_p1_drop_active_text($p1DropRec)) ?>
            </div>
        <?php elseif ($p1DropShowResolved): ?>
            <div class="bg-amber-50 border-l-4 border-amber-500 p-3.5 rounded-r-xl shadow-sm text-amber-900 text-xs sm:text-sm font-semibold flex items-start justify-between gap-3">
                <span><?= htmlspecialchars(hp_p1_drop_resolved_text($p1DropRec)) ?></span>
                <form method="post" action="index.php" class="flex-shrink-0">
                    <input type="hidden" name="p1_drop_dismiss" value="1">
                    <button type="submit" class="text-amber-900 hover:text-amber-700 font-bold leading-none px-1" aria-label="Dismiss resolved battery idle warning" title="Dismiss">X</button>
                </form>
            </div>
        <?php endif; ?>

        <section class="bg-white border border-slate-200 rounded-2xl p-4 shadow-sm space-y-2" aria-label="Control mode">
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Mode</p>
            <div id="mskModeBar" class="flex flex-wrap gap-1 rounded-xl bg-slate-100 p-1" role="group">
                <button type="button" data-msk-mode="native" class="msk-mode-btn flex-1 min-w-[7rem] px-3 py-2 rounded-lg text-xs sm:text-sm font-semibold border border-indigo-500 bg-indigo-50 text-indigo-900<?= $p1DropShowActive ? ' opacity-40 cursor-not-allowed' : '' ?>"<?= $p1DropShowActive ? ' disabled' : '' ?>>Native zero-sum</button>
                <button type="button" data-msk-mode="force" class="msk-mode-btn flex-1 min-w-[7rem] px-3 py-2 rounded-lg text-xs sm:text-sm font-semibold border border-transparent text-slate-700 hover:bg-white/80<?= ($active && !$p1DropShowActive) ? '' : ' opacity-40 cursor-not-allowed' ?>"<?= ($active && !$p1DropShowActive) ? '' : ' disabled' ?>>Force charge</button>
                <button type="button" data-msk-mode="hold" class="msk-mode-btn flex-1 min-w-[7rem] px-3 py-2 rounded-lg text-xs sm:text-sm font-semibold border border-transparent text-slate-700 hover:bg-white/80<?= ($active && !$p1DropShowActive) ? '' : ' opacity-40 cursor-not-allowed' ?>"<?= ($active && !$p1DropShowActive) ? '' : ' disabled' ?>>Hold</button>
                <button type="button" data-msk-mode="peak" disabled class="msk-mode-btn flex-1 min-w-[7rem] px-3 py-2 rounded-lg text-xs sm:text-sm font-semibold border border-transparent text-slate-400 cursor-not-allowed opacity-60" title="Coming in B2e">Peak shaving</button>
                <button type="button" data-msk-mode="sauna" disabled class="msk-mode-btn flex-1 min-w-[7rem] px-3 py-2 rounded-lg text-xs sm:text-sm font-semibold border border-transparent text-slate-400 cursor-not-allowed opacity-60" title="Coming in B2e">Sauna prep</button>
            </div>
            <p id="mskModeHint" class="text-[10px] text-slate-400"><?= $p1DropShowActive ? 'Modes are disabled while the battery idle fault is active.' : 'Default: Marstek Self Consumption (sum-phase zero). Hold keeps the pack idle until a time or de-hold. Peak shaving and Sauna prep are placeholders until B2e.' ?></p>
        </section>

        <?php if ($active): ?>
        <section id="mskForcePane" class="hidden bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Force charge</h2>
            <p class="text-xs text-slate-500">Grid-charge the pack to a goal SOC, then return to Self Consumption. Charge power is selectable in <strong><?= (int)HP_FORCE_CHARGE_W_STEP ?> W</strong> steps (<?= (int)HP_FORCE_CHARGE_W_MIN ?>–<?= (int)HP_FORCE_CHARGE_W_MAX ?>). Poller applies the write; keep the Marstek watchdog Task enabled. Changing W while active re-applies on the next poller cycle. Confirm Start or Cancel in-page (no admin password).</p>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-sm">
                    <span class="block text-xs text-slate-500 mb-1">Goal SOC (%)</span>
                    <input type="number" id="mskForceGoal" min="<?= (int)HP_FORCE_GOAL_SOC_MIN ?>" max="<?= (int)HP_FORCE_GOAL_SOC_MAX ?>" step="1" value="80"
                           class="w-28 border border-slate-200 rounded-xl px-3 py-2 font-mono text-sm disabled:bg-slate-50 disabled:text-slate-400">
                </label>
                <div class="text-sm">
                    <span class="block text-xs text-slate-500 mb-1">Charge power (W)</span>
                    <div class="flex items-center gap-2">
                        <button type="button" id="mskForceWMinus" class="px-3 py-2 rounded-xl border border-slate-300 text-sm font-semibold text-slate-700 disabled:opacity-40 disabled:cursor-not-allowed" aria-label="Decrease charge power by 500 W">−<?= (int)HP_FORCE_CHARGE_W_STEP ?></button>
                        <span id="mskForceWLabel" class="font-mono font-semibold min-w-[4.5rem] text-center"><?= (int)HP_FORCE_CHARGE_W_DEFAULT ?></span>
                        <button type="button" id="mskForceWPlus" class="px-3 py-2 rounded-xl border border-slate-300 text-sm font-semibold text-slate-700 disabled:opacity-40 disabled:cursor-not-allowed" aria-label="Increase charge power by 500 W">+<?= (int)HP_FORCE_CHARGE_W_STEP ?></button>
                    </div>
                </div>
                <button type="button" id="mskForceStartBtn" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed">Start charging</button>
                <button type="button" id="mskForceCancelBtn" disabled class="px-4 py-2 rounded-xl border border-slate-300 text-slate-700 text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed">Cancel</button>
            </div>
            <p id="mskForceStatus" class="text-sm text-slate-600">Loading status…</p>
            <p class="text-[10px] text-slate-400">Goal <?= (int)HP_FORCE_GOAL_SOC_MIN ?>–<?= (int)HP_FORCE_GOAL_SOC_MAX ?>%. Default <?= (int)HP_FORCE_CHARGE_W_DEFAULT ?> W. Start is disabled when goal is below live SOC. Cancel returns to Self Consumption.</p>
        </section>
        <section id="mskHoldPane" class="hidden bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Hold</h2>
            <p class="text-xs text-slate-500">Keep the battery from charging or discharging until a chosen time, or until you de-hold. Poller applies the proven idle write. Confirm Start or De-hold in-page (no admin password).</p>
            <div class="space-y-2 text-sm">
                <label class="flex items-center gap-2">
                    <input type="radio" name="mskHoldKind" id="mskHoldUntil" value="until" checked>
                    <span>Until date and time</span>
                </label>
                <input type="datetime-local" id="mskHoldUntilLocal" class="w-full max-w-xs border border-slate-200 rounded-xl px-3 py-2 font-mono text-sm">
                <label class="flex items-center gap-2">
                    <input type="radio" name="mskHoldKind" id="mskHoldIndef" value="indefinite">
                    <span>Until I de-hold</span>
                </label>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" id="mskHoldStartBtn" class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed">Start Hold</button>
                <button type="button" id="mskHoldDeholdBtn" disabled class="px-4 py-2 rounded-xl border border-slate-300 text-slate-700 text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed">De-hold</button>
            </div>
            <p id="mskHoldStatus" class="text-sm text-slate-600">Hold is idle.</p>
        </section>
        <div id="mskForceModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 px-4" role="dialog" aria-modal="true" aria-labelledby="mskForceModalTitle">
            <div class="bg-white rounded-2xl shadow-lg border border-slate-200 max-w-md w-full p-6 space-y-4">
                <h3 id="mskForceModalTitle" class="text-lg font-bold text-slate-900">Confirm</h3>
                <p id="mskForceModalBody" class="text-sm text-slate-600"></p>
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" id="mskForceModalDismiss" class="px-4 py-2 rounded-xl border border-slate-300 text-sm font-semibold text-slate-700">Back</button>
                    <button type="button" id="mskForceModalConfirm" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-sm font-semibold">Confirm</button>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Status</h2>
                <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 cursor-pointer select-none">
                    <input type="checkbox" id="mskStatusLive" class="rounded border-slate-300">
                    Live (5 s)
                </label>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                <div>
                    <p class="text-xs text-slate-500" title="State of Charge (%)">SOC</p>
                    <p id="mskStatSoc" class="text-xl font-mono font-semibold"><?= htmlspecialchars(msk_num($live['soc_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['soc_pct'] !== null && $live['soc_pct'] !== '') ? '%' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Hold = Battery W between -<?= (int)$deadband ?> and +<?= (int)$deadband ?> W.">Battery state</p>
                    <?php
                    $stateClass = 'text-slate-700';
                    if ($powerState === 'Charge') {
                        $stateClass = 'text-sky-700';
                    } elseif ($powerState === 'Discharge') {
                        $stateClass = 'text-amber-700';
                    } elseif ($powerState === 'Hold') {
                        $stateClass = 'text-slate-600';
                    }
                    ?>
                    <p id="mskStatState" class="text-xl font-semibold <?= $stateClass ?>"><?= htmlspecialchars($powerState !== '' ? $powerState : '—', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Remaining total</p>
                    <p id="mskStatRemaining" class="text-xl font-mono font-semibold"><?= htmlspecialchars(msk_num($live['remaining_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['remaining_kwh'] !== null && $live['remaining_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Useful remaining (above <?= htmlspecialchars(msk_num($live['soc_floor_pct'], 0), ENT_QUOTES, 'UTF-8') ?>%)</p>
                    <p id="mskStatUsable" class="text-xl font-mono font-semibold"><?= htmlspecialchars(msk_num($live['usable_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['usable_kwh'] !== null && $live['usable_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p id="mskStatUsablePct" class="text-[10px] text-slate-400"><?= htmlspecialchars(msk_num($live['usable_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['usable_pct'] !== null && $live['usable_pct'] !== '') ? '% usable' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Headroom to 100%</p>
                    <p id="mskStatHeadroom" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['headroom_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['headroom_kwh'] !== null && $live['headroom_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Usable-SOC percent per hour from live Battery W">Charge / discharge speed</p>
                    <p id="mskStatRate" class="text-sm font-mono font-semibold"><?= htmlspecialchars($socRateLabel, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Time until usable empty at max discharge <?= (int)$maxDisW ?> W">Endurance @ max discharge</p>
                    <p id="mskStatEndurance" class="text-sm font-mono font-semibold"><?= htmlspecialchars(
                        ($live['endurance_hhmm'] !== null && $live['endurance_hhmm'] !== '')
                            ? (string)$live['endurance_hhmm']
                            : '—',
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?></p>
                    <p class="text-[10px] text-slate-400"><?= (int)$maxDisW ?> W · usable → floor</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="B2c.13: min(100, 100 x lifetime discharge / lifetime charge)">Lifetime RTE</p>
                    <p id="mskStatRte" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['rte_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['rte_pct'] !== null && $live['rte_pct'] !== '') ? '%' : '' ?></p>
                    <p class="text-[10px] text-slate-400">capped at 100%</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Charge in that did not come back out and is not still usable above the 12% floor">Lifetime loss</p>
                    <p id="mskStatLost" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['roundtrip_lost_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['roundtrip_lost_kwh'] !== null && $live['roundtrip_lost_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime charge</p>
                    <p id="mskStatLifeChg" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['total_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['total_chg_kwh'] !== null && $live['total_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">EMS raw</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime discharge</p>
                    <p id="mskStatLifeDis" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['total_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['total_dis_kwh'] !== null && $live['total_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">EMS raw</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Month charge (EMS)</p>
                    <p id="mskStatEmsMonthChg" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['monthly_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['monthly_chg_kwh'] !== null && $live['monthly_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">device monthly register</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Month discharge (EMS)</p>
                    <p id="mskStatEmsMonthDis" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['monthly_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['monthly_dis_kwh'] !== null && $live['monthly_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">device monthly register</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Month charge (Homepower)</p>
                    <p id="mskStatHpMonthChg" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($whMonthChg, 3), ENT_QUOTES, 'UTF-8') ?><?= ($whMonthChg !== null ? ' kWh' : '') ?></p>
                    <p class="text-[10px] text-slate-400">warehouse sum · <?= htmlspecialchars($monthKey, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Month discharge (Homepower)</p>
                    <p id="mskStatHpMonthDis" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($whMonthDis, 3), ENT_QUOTES, 'UTF-8') ?><?= ($whMonthDis !== null ? ' kWh' : '') ?></p>
                    <p class="text-[10px] text-slate-400">warehouse sum · <?= htmlspecialchars($monthKey, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Day charge (EMS)</p>
                    <p id="mskStatEmsDayChg" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['daily_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['daily_chg_kwh'] !== null && $live['daily_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Day discharge (EMS)</p>
                    <p id="mskStatEmsDayDis" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($live['daily_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['daily_dis_kwh'] !== null && $live['daily_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Day charge (Homepower)</p>
                    <p id="mskStatHpDayChg" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($hpDayChg, 3), ENT_QUOTES, 'UTF-8') ?><?= ($hpDayChg !== null ? ' kWh' : '') ?></p>
                    <p id="mskStatHpDaySrc" class="text-[10px] text-slate-400"><?= htmlspecialchars($hpDaySrc !== '' ? $hpDaySrc : '—', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Day discharge (Homepower)</p>
                    <p id="mskStatHpDayDis" class="text-sm font-mono font-semibold"><?= htmlspecialchars(msk_num($hpDayDis, 3), ENT_QUOTES, 'UTF-8') ?><?= ($hpDayDis !== null ? ' kWh' : '') ?></p>
                </div>
            </div>
            <div id="mskStatEmsInconsistent" class="<?= !empty($emsCountersInconsistent) ? '' : 'hidden' ?> rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm p-3">
                EMS counters inconsistent (lifetime discharge &gt; charge). RTE shown capped at 100%; charge/discharge tiles stay raw EMS.
            </div>
            <div id="mskStatFaultWrap" class="<?= (!empty($live['fault_label']) || (!empty($live['fault_code']) && (int)$live['fault_code'] !== 0)) ? '' : 'hidden' ?> rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm p-3">
                Fault: <span id="mskStatFault"><?= htmlspecialchars(
                    (string)(($live['fault_label'] ?? '') !== '' ? $live['fault_label'] : (isset($live['fault_code']) ? ('code ' . $live['fault_code']) : '')),
                    ENT_QUOTES,
                    'UTF-8'
                ) ?></span>
            </div>
            <?php if ($rawWarn): ?>
                <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm p-3">
                    marstek_raw.db exceeded the soft size cap; retention tightened toward 14 days.
                </div>
            <?php endif; ?>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
            <details id="mskChartDetails" class="group">
                <summary class="cursor-pointer list-none flex flex-wrap items-center justify-between gap-2">
                    <span class="text-sm font-bold uppercase tracking-wider text-slate-500">Live now</span>
                    <span class="text-xs text-slate-400 group-open:hidden">Expand for sliding Grid / Battery / Solar</span>
                </summary>
                <div class="mt-4 space-y-3 border-t border-slate-100 pt-4">
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="text-xs text-slate-500 mr-1">Window</span>
                        <button type="button" data-msk-win="60" class="msk-win-btn px-2.5 py-1 rounded-lg border text-xs font-semibold border-indigo-500 bg-indigo-50 text-indigo-800">1 min</button>
                        <button type="button" data-msk-win="120" class="msk-win-btn px-2.5 py-1 rounded-lg border text-xs font-semibold border-slate-200 text-slate-600">2 min</button>
                        <button type="button" data-msk-win="300" class="msk-win-btn px-2.5 py-1 rounded-lg border text-xs font-semibold border-slate-200 text-slate-600">5 min</button>
                        <button type="button" id="mskChartRefresh" class="ml-2 px-2.5 py-1 rounded-lg border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50">Refresh</button>
                        <label class="ml-2 inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 cursor-pointer select-none">
                            <input type="checkbox" id="mskChartLive" class="rounded border-slate-300" checked>
                            Live (1 s)
                        </label>
                        <span id="mskChartLiveHint" class="text-[10px] text-slate-400"></span>
                    </div>
                    <div class="flex flex-wrap items-center gap-4 text-xs font-semibold text-slate-700">
                        <span class="text-slate-500 font-normal">Series</span>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                            <input type="checkbox" id="mskSeriesGrid" class="rounded border-slate-300" checked> Grid total
                            <span id="mskLiveGridW" class="font-mono font-normal text-slate-500 tabular-nums">—</span>
                        </label>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                            <input type="checkbox" id="mskSeriesBatt" class="rounded border-slate-300" checked> Battery
                            <span id="mskLiveBattW" class="font-mono font-normal text-slate-500 tabular-nums">—</span>
                        </label>
                        <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                            <input type="checkbox" id="mskSeriesSolar" class="rounded border-slate-300"> Solar
                            <span id="mskLiveSolarW" class="font-mono font-normal text-slate-500 tabular-nums">—</span>
                        </label>
                    </div>
                    <p class="text-[11px] text-slate-500">Sliding window ending at now from <code>marstek_raw</code>. Battery + Grid from poller at 1 s; Solar held from logger (~5 s). Live starts on expand (1 s poll, auto-off 10 min). Collapse stops Live.</p>
                    <div id="mskLiveChart" class="w-full h-72"></div>
                    <p id="mskChartMsg" class="text-xs text-slate-500"></p>
                </div>
            </details>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Pack status &amp; statistics</h2>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-4 text-sm">
                <div>
                    <p class="text-xs text-slate-500">Modbus link</p>
                    <p id="mskPackLink" class="text-sm font-semibold <?= $linkOk ? 'text-emerald-700' : 'text-rose-700' ?>"><?= $linkOk ? 'OK' : 'Fail / unknown' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Poller heartbeat</p>
                    <p id="mskPackHb" class="text-sm font-semibold <?= $hbStale ? 'text-amber-700' : 'text-emerald-700' ?>"><?= htmlspecialchars($hbLabel, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Sample age</p>
                    <p id="mskPackSampleAge" class="text-sm font-mono font-semibold"><?= $sampleAge === null ? '—' : ((int)$sampleAge . ' s') ?></p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-xs text-slate-500">Last poller start / restart</p>
                    <p id="mskPackRestart" class="font-mono text-sm text-slate-900"><?= htmlspecialchars($restartCombined, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Config IP</p>
                    <p class="font-mono text-sm font-semibold"><?= htmlspecialchars($ip !== '' ? $ip : '—', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
            <details id="mskTechDetails" class="group">
                <summary class="cursor-pointer list-none flex flex-wrap items-center justify-between gap-2">
                    <span class="text-sm font-bold uppercase tracking-wider text-slate-500">Technical info</span>
                    <span class="text-xs text-slate-400 group-open:hidden">Expand for pack electrics / EMS work mode</span>
                </summary>
                <div class="mt-4 space-y-3 border-t border-slate-100 pt-4">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                        <div>
                            <p class="text-xs text-slate-500">Battery W AC (L6)</p>
                            <p id="mskTechAcW" class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['ac_power_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['ac_power_w'] !== null && $live['ac_power_w'] !== '') ? ' W' : '' ?></p>
                            <p class="text-[10px] text-slate-400">+ charge / - discharge</p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Battery W DC</p>
                            <p id="mskTechDcW" class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['dc_power_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['dc_power_w'] !== null && $live['dc_power_w'] !== '') ? ' W' : '' ?></p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Pack capacity</p>
                            <p id="mskTechCap" class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['capacity_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['capacity_kwh'] !== null && $live['capacity_kwh'] !== '') ? ' kWh' : '' ?></p>
                            <p class="text-[10px] text-slate-400"><?= htmlspecialchars($capSourceLabel, ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Pack V / A</p>
                            <p id="mskTechBattV" class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['batt_v'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['batt_v'] !== null && $live['batt_v'] !== '') ? ' V' : '' ?></p>
                            <p id="mskTechBattA" class="text-[10px] text-slate-400"><?= htmlspecialchars(msk_num($live['batt_a'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['batt_a'] !== null && $live['batt_a'] !== '') ? ' A' : '' ?></p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Cycles</p>
                            <p id="mskTechCycles" class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['cycles']), ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Cell min / max</p>
                            <p id="mskTechCell" class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['cell_min_v'], 3), ENT_QUOTES, 'UTF-8') ?> / <?= htmlspecialchars(msk_num($live['cell_max_v'], 3), ENT_QUOTES, 'UTF-8') ?> V</p>
                            <p id="mskTechCellDelta" class="text-[10px] text-slate-400">Δ <?= htmlspecialchars(msk_num($live['cell_delta_v'], 3), ENT_QUOTES, 'UTF-8') ?> V</p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Unit ID</p>
                            <p class="font-mono font-semibold"><?= htmlspecialchars($unit !== '' ? $unit : '—', ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">RS485 control raw</p>
                            <p id="mskTechRs485" class="font-mono font-semibold"><?= htmlspecialchars(
                                ($live['rs485_control'] !== null && $live['rs485_control'] !== '')
                                    ? (string)$live['rs485_control']
                                    : '—',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?></p>
                        </div>
                        <div>
                            <p class="text-xs text-slate-500">Work mode (EMS)</p>
                            <p id="mskTechWorkMode"
                               class="<?= $wmAnomaly ? 'text-sm font-bold text-rose-700' : 'text-sm font-semibold text-slate-900' ?>"
                               <?php if ($wmAnomaly): ?>title="<?= htmlspecialchars($wmAnomalyTitle, ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>
                            ><?= htmlspecialchars($wmDisplay, ENT_QUOTES, 'UTF-8') ?></p>
                            <?php if ($live['inv_state'] !== null && $live['inv_state'] !== ''): ?>
                                <p id="mskTechInv" class="text-[10px] text-slate-400">inv_state <?= htmlspecialchars((string)$live['inv_state'], ENT_QUOTES, 'UTF-8') ?></p>
                            <?php else: ?>
                                <p id="mskTechInv" class="text-[10px] text-slate-400 hidden"></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </details>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm space-y-4" aria-label="Charge cycles">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Charge cycles</h2>
                <div class="flex flex-wrap gap-2">
                    <button type="button" id="mskCyclesClear" class="px-2.5 py-1 rounded-lg border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50">Clear filters</button>
                    <button type="button" id="mskCyclesRefresh" class="px-2.5 py-1 rounded-lg border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50">Refresh</button>
                </div>
            </div>
            <p class="text-[11px] text-slate-500">Physical Charge segments (from Hold/Discharge, &ge;60 s, &Delta;SOC &ge;1%). Max net draw = max grid import. Peak 15-min = max clock-aligned quarter mean grid import. Retention 1 year.</p>
            <div id="mskCycleOpenWrap" class="hidden rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm space-y-2">
                <p class="text-xs font-bold uppercase tracking-wider text-sky-800">In progress</p>
                <div id="mskCycleOpenBody" class="font-mono text-xs text-slate-800 space-y-1"></div>
            </div>
            <form id="mskCyclesFilters" class="space-y-3 rounded-xl border border-slate-100 bg-slate-50/80 p-3" onsubmit="return false;">
                <label class="block text-xs text-slate-600">
                    <span class="font-semibold text-slate-500 uppercase tracking-wider">Search</span>
                    <input type="search" name="q" id="mskCfQ" placeholder="Substring across reason, cause, numbers…"
                           class="mt-1 w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm bg-white">
                </label>
                <details class="group">
                    <summary class="cursor-pointer list-none text-xs font-semibold uppercase tracking-wider text-slate-500">Column filters</summary>
                    <div class="mt-3 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 text-xs">
                        <label class="block">Start from<input type="datetime-local" name="start_from" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Start to<input type="datetime-local" name="start_to" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">End from<input type="datetime-local" name="end_from" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">End to<input type="datetime-local" name="end_to" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Elapsed min (s)<input type="number" name="elapsed_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Elapsed max (s)<input type="number" name="elapsed_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Reason
                            <select name="reason" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white">
                                <option value="">All</option>
                                <option value="Force">Force</option>
                                <option value="Native">Native</option>
                            </select>
                        </label>
                        <label class="block">End cause
                            <select name="end_cause" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white">
                                <option value="">All</option>
                                <option value="Hold">Hold</option>
                                <option value="Discharge">Discharge</option>
                                <option value="goal">goal</option>
                                <option value="cancel">cancel</option>
                                <option value="fault">fault</option>
                                <option value="poller_restart">poller_restart</option>
                                <option value="mode_change">mode_change</option>
                            </select>
                        </label>
                        <label class="block">SOC start min<input type="number" step="0.1" name="soc_start_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">SOC start max<input type="number" step="0.1" name="soc_start_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">SOC end min<input type="number" step="0.1" name="soc_end_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">SOC end max<input type="number" step="0.1" name="soc_end_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">&Delta;SOC min<input type="number" step="0.1" name="soc_delta_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">&Delta;SOC max<input type="number" step="0.1" name="soc_delta_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">&Delta;rem min<input type="number" step="0.001" name="rem_delta_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">&Delta;rem max<input type="number" step="0.001" name="rem_delta_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">&Delta;use min<input type="number" step="0.001" name="use_delta_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">&Delta;use max<input type="number" step="0.001" name="use_delta_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Max import min<input type="number" name="max_import_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Max import max<input type="number" name="max_import_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Avg chg min<input type="number" name="avg_chg_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Avg chg max<input type="number" name="avg_chg_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Max chg min<input type="number" name="max_chg_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Max chg max<input type="number" name="max_chg_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Peak 15m min<input type="number" name="peak15_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Peak 15m max<input type="number" name="peak15_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Goal min %<input type="number" name="goal_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Goal max %<input type="number" name="goal_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Setpoint min W<input type="number" name="setpoint_min" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Setpoint max W<input type="number" name="setpoint_max" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                        <label class="block">Intent id<input type="number" name="intent_id" class="msk-cf mt-1 w-full border border-slate-200 rounded-lg px-2 py-1 bg-white"></label>
                    </div>
                </details>
            </form>
            <div class="overflow-x-auto border border-slate-100 rounded-xl">
                <table class="min-w-[64rem] w-full text-left text-xs">
                    <thead class="bg-slate-50 text-slate-500 uppercase tracking-wider">
                        <tr>
                            <th class="px-2 py-2 font-semibold">Start</th>
                            <th class="px-2 py-2 font-semibold">End</th>
                            <th class="px-2 py-2 font-semibold">Elapsed</th>
                            <th class="px-2 py-2 font-semibold">Reason</th>
                            <th class="px-2 py-2 font-semibold">End cause</th>
                            <th class="px-2 py-2 font-semibold">SOC</th>
                            <th class="px-2 py-2 font-semibold">&Delta;rem / &Delta;use</th>
                            <th class="px-2 py-2 font-semibold">Max import</th>
                            <th class="px-2 py-2 font-semibold">Avg/max chg</th>
                            <th class="px-2 py-2 font-semibold">Peak 15m</th>
                            <th class="px-2 py-2 font-semibold">Force</th>
                        </tr>
                    </thead>
                    <tbody id="mskCyclesBody" class="divide-y divide-slate-100 text-slate-800">
                        <tr><td colspan="11" class="px-2 py-4 text-slate-500">Loading…</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span id="mskCyclesMeta">—</span>
                <div class="flex items-center gap-2">
                    <button type="button" id="mskCyclesPrev" class="hidden px-3 py-1.5 rounded-lg border border-slate-300 font-semibold text-slate-700 hover:bg-slate-50" aria-label="Previous page">Previous</button>
                    <button type="button" id="mskCyclesNext" class="hidden px-3 py-1.5 rounded-lg border border-slate-300 font-semibold text-slate-700 hover:bg-slate-50" aria-label="Next page">Next</button>
                </div>
            </div>
            <p id="mskCyclesMsg" class="text-xs text-slate-500"></p>
        </section>
    <?php endif; ?>
</main>
<?php if ($configured && $active): ?>
<script>
(function () {
  'use strict';
  var goalMin = <?= json_encode(HP_FORCE_GOAL_SOC_MIN) ?>;
  var goalMax = <?= json_encode(HP_FORCE_GOAL_SOC_MAX) ?>;
  var chargeWMin = <?= (int)HP_FORCE_CHARGE_W_MIN ?>;
  var chargeWMax = <?= (int)HP_FORCE_CHARGE_W_MAX ?>;
  var chargeWStep = <?= (int)HP_FORCE_CHARGE_W_STEP ?>;
  var chargeW = <?= (int)HP_FORCE_CHARGE_W_DEFAULT ?>;
  var goalInput = document.getElementById('mskForceGoal');
  var startBtn = document.getElementById('mskForceStartBtn');
  var cancelBtn = document.getElementById('mskForceCancelBtn');
  var wMinusBtn = document.getElementById('mskForceWMinus');
  var wPlusBtn = document.getElementById('mskForceWPlus');
  var wLabel = document.getElementById('mskForceWLabel');
  var statusEl = document.getElementById('mskForceStatus');
  var modal = document.getElementById('mskForceModal');
  var modalTitle = document.getElementById('mskForceModalTitle');
  var modalBody = document.getElementById('mskForceModalBody');
  var modalDismiss = document.getElementById('mskForceModalDismiss');
  var modalConfirm = document.getElementById('mskForceModalConfirm');
  var forcePane = document.getElementById('mskForcePane');
  var modeBar = document.getElementById('mskModeBar');
  if (!goalInput || !startBtn || !cancelBtn || !statusEl || !modal || !modalConfirm || !modalDismiss || !wMinusBtn || !wPlusBtn || !wLabel || !forcePane || !modeBar) {
    return;
  }

  var pollTimer = null;
  var liveSoc = null;
  var openIntent = null;
  var openHold = null;
  var p1DropActive = <?= $p1DropShowActive ? 'true' : 'false' ?>;
  var powerRequestInFlight = false;
  /** @type {null|function(): void} */
  var pendingConfirm = null;
  /** @type {'native'|'force'|'hold'} */
  var currentMode = 'native';
  var holdPane = document.getElementById('mskHoldPane');
  var holdStartBtn = document.getElementById('mskHoldStartBtn');
  var holdDeholdBtn = document.getElementById('mskHoldDeholdBtn');
  var holdUntilRadio = document.getElementById('mskHoldUntil');
  var holdIndefRadio = document.getElementById('mskHoldIndef');
  var holdUntilLocal = document.getElementById('mskHoldUntilLocal');
  var holdStatusEl = document.getElementById('mskHoldStatus');

  /**
   * @param {number} w
   * @return {number}
   */
  function clampChargeW(w) {
    var stepped = Math.round(w / chargeWStep) * chargeWStep;
    if (stepped < chargeWMin) {
      return chargeWMin;
    }
    if (stepped > chargeWMax) {
      return chargeWMax;
    }
    return stepped;
  }

  function syncWLabel() {
    var cancelling = !!(openIntent && openIntent.status === 'cancel_requested');
    var lockW = powerRequestInFlight || cancelling;
    wLabel.textContent = String(chargeW);
    wMinusBtn.disabled = lockW || chargeW <= chargeWMin;
    wPlusBtn.disabled = lockW || chargeW >= chargeWMax;
  }

  /**
   * @param {string} text
   * @param {boolean=} isErr
   */
  function setStatus(text, isErr) {
    statusEl.textContent = text || '';
    statusEl.className = isErr ? 'text-sm text-rose-700' : 'text-sm text-slate-600';
  }

  /**
   * @param {string} action
   * @param {Object=} extra
   * @return {Promise<Object>}
   */
  function postAction(action, extra) {
    var body = new FormData();
    body.append('ajax', '1');
    body.append('action', action);
    if (extra) {
      Object.keys(extra).forEach(function (k) {
        body.append(k, String(extra[k]));
      });
    }
    return fetch(window.location.pathname, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); });
  }

  function hideModal() {
    pendingConfirm = null;
    modal.classList.add('hidden');
  }

  /**
   * @param {string} title
   * @param {string} body
   * @param {function(): void} onConfirm
   */
  function showConfirm(title, body, onConfirm) {
    pendingConfirm = onConfirm;
    modalTitle.textContent = title;
    modalBody.textContent = body;
    modal.classList.remove('hidden');
    modalConfirm.focus();
  }

  function paintModeButtons() {
    modeBar.querySelectorAll('.msk-mode-btn').forEach(function (btn) {
      var mode = btn.getAttribute('data-msk-mode');
      var on = mode === currentMode;
      var disabled = btn.disabled;
      btn.classList.toggle('border-indigo-500', on && !disabled);
      btn.classList.toggle('bg-indigo-50', on && !disabled);
      btn.classList.toggle('text-indigo-900', on && !disabled);
      btn.classList.toggle('border-transparent', !on || disabled);
      if (!disabled) {
        btn.classList.toggle('text-slate-700', !on);
      }
    });
  }

  /**
   * @param {'native'|'force'} mode
   */
  function applyMode(mode) {
    currentMode = mode;
    forcePane.classList.toggle('hidden', mode !== 'force');
    if (holdPane) {
      holdPane.classList.toggle('hidden', mode !== 'hold');
    }
    paintModeButtons();
  }

  function intentBusy() {
    return !!(openIntent && (openIntent.status === 'pending' || openIntent.status === 'active' || openIntent.status === 'cancel_requested'));
  }

  function holdBusy() {
    return !!(openHold && (openHold.status === 'pending' || openHold.status === 'active' || openHold.status === 'cancel_requested'));
  }

  function holdUntilLabel(intent) {
    if (!intent || intent.target_start_ts == null || intent.target_start_ts === '') {
      return 'until de-hold';
    }
    var ts = Number(intent.target_start_ts) * 1000;
    if (!Number.isFinite(ts)) {
      return 'until de-hold';
    }
    return 'until ' + new Date(ts).toLocaleString('en-GB', { timeZone: 'Europe/Brussels' });
  }

  /**
   * Remaining timed Hold as dd HH:MM. Days are at least two digits; past until-time clamps to 00 00:00.
   * @param {number} untilTs unix seconds
   * @return {string}
   */
  function holdRemainDdHhMm(untilTs) {
    var remainSec = Math.max(0, Math.floor(untilTs - (Date.now() / 1000)));
    var days = Math.floor(remainSec / 86400);
    var hours = Math.floor((remainSec % 86400) / 3600);
    var mins = Math.floor((remainSec % 3600) / 60);
    var dd = days < 10 ? '0' + String(days) : String(days);
    var hh = hours < 10 ? '0' + String(hours) : String(hours);
    var mm = mins < 10 ? '0' + String(mins) : String(mins);
    return dd + ' ' + hh + ':' + mm;
  }

  function updateHoldButtons() {
    if (!holdStartBtn || !holdDeholdBtn || !holdStatusEl) {
      return;
    }
    var busy = holdBusy();
    var untilOk = !!(holdIndefRadio && holdIndefRadio.checked) || !!(holdUntilLocal && holdUntilLocal.value);
    holdStartBtn.disabled = p1DropActive || busy || !untilOk;
    holdDeholdBtn.disabled = p1DropActive || !busy;
    if (holdUntilLocal) {
      holdUntilLocal.disabled = busy || !!(holdIndefRadio && holdIndefRadio.checked);
    }
    if (holdUntilRadio) {
      holdUntilRadio.disabled = busy;
    }
    if (holdIndefRadio) {
      holdIndefRadio.disabled = busy;
    }
    if (busy) {
      var line = 'Hold ' + String(openHold.status || '') + ' ' + holdUntilLabel(openHold) + '.';
      var untilTs = openHold.target_start_ts == null || openHold.target_start_ts === ''
        ? NaN
        : Number(openHold.target_start_ts);
      if (Number.isFinite(untilTs) && untilTs > 0) {
        line += ' ' + holdRemainDdHhMm(untilTs) + ' left';
      }
      holdStatusEl.textContent = line;
    } else {
      holdStatusEl.textContent = 'Hold is idle.';
    }
  }

  function setModeBarDisabled(disabled) {
    modeBar.querySelectorAll('.msk-mode-btn').forEach(function (btn) {
      var mode = btn.getAttribute('data-msk-mode');
      if (mode === 'peak' || mode === 'sauna') {
        return;
      }
      btn.disabled = disabled;
      btn.classList.toggle('opacity-40', disabled);
      btn.classList.toggle('cursor-not-allowed', disabled);
    });
  }

  function updateActionButtons() {
    var goal = parseFloat(String(goalInput.value));
    var goalOk = Number.isFinite(goal) && goal >= goalMin && goal <= goalMax;
    var belowSoc = (liveSoc !== null && Number.isFinite(goal) && goal < liveSoc);
    var busy = intentBusy();
    startBtn.disabled = p1DropActive || !goalOk || belowSoc || busy || liveSoc === null;
    cancelBtn.disabled = !busy;
    goalInput.disabled = busy;
    syncWLabel();
    if (busy) {
      var st = String(openIntent.status || '');
      var tg = openIntent.target_soc_pct != null ? String(openIntent.target_soc_pct) : '?';
      var iw = openIntent.charge_w != null ? Number(openIntent.charge_w) : chargeW;
      setStatus('Force-charge ' + st + ' -> goal ' + tg + '% @ ' + iw + ' W. Live SOC: ' + (liveSoc !== null ? liveSoc.toFixed(1) + '%' : '-'), false);
    } else if (belowSoc) {
      setStatus('Goal is below live SOC (' + liveSoc.toFixed(1) + '%). Raise the goal or wait.', true);
    } else if (liveSoc === null) {
      setStatus('Waiting for live SOC from the poller...', false);
    } else {
      setStatus('Ready. Live SOC ' + liveSoc.toFixed(1) + '%. Start charges at ' + chargeW + ' W until goal.', false);
    }
  }

  function refreshIntent() {
    return postAction('intent_status').then(function (data) {
      if (!data || !data.ok) {
        return;
      }
      liveSoc = (data.soc_pct === null || data.soc_pct === undefined) ? null : Number(data.soc_pct);
      openIntent = data.intent || null;
      openHold = data.hold || null;
      p1DropActive = !!data.p1_drop_active;
      setModeBarDisabled(p1DropActive);
      if (openIntent && openIntent.charge_w != null && Number.isFinite(Number(openIntent.charge_w))) {
        chargeW = clampChargeW(Number(openIntent.charge_w));
      }
      if (holdBusy() && currentMode !== 'hold') {
        applyMode('hold');
      } else if (intentBusy() && currentMode !== 'force') {
        applyMode('force');
      } else if (p1DropActive && currentMode !== 'native') {
        applyMode('native');
      }
      updateActionButtons();
      updateHoldButtons();
    }).catch(function () {
      /* ignore transient */
    });
  }

  /**
   * @param {number} delta
   */
  function bumpChargeW(delta) {
    var next = clampChargeW(chargeW + delta);
    if (next === chargeW) {
      syncWLabel();
      return;
    }
    var busy = !!(openIntent && (openIntent.status === 'pending' || openIntent.status === 'active'));
    if (!busy) {
      chargeW = next;
      updateActionButtons();
      return;
    }
    powerRequestInFlight = true;
    syncWLabel();
    postAction('intent_set_power', { charge_w: next })
      .then(function (data) {
        powerRequestInFlight = false;
        if (!data || !data.ok) {
          setStatus((data && data.error) ? data.error : 'Power update failed.', true);
          return refreshIntent();
        }
        chargeW = clampChargeW(data.charge_w != null ? Number(data.charge_w) : next);
        if (data.intent) {
          openIntent = data.intent;
        } else if (openIntent) {
          openIntent.charge_w = chargeW;
        }
        setStatus(data.message || ('Charge power set to ' + chargeW + ' W.'), false);
        updateActionButtons();
      })
      .catch(function () {
        powerRequestInFlight = false;
        setStatus('Power update failed.', true);
        return refreshIntent();
      });
  }

  function doStart() {
    startBtn.disabled = true;
    postAction('intent_start', { goal_soc: goalInput.value, charge_w: chargeW })
      .then(function (data) {
        if (!data || !data.ok) {
          setStatus((data && data.error) ? data.error : 'Start failed.', true);
          updateActionButtons();
          return;
        }
        if (data.charge_w != null) {
          chargeW = clampChargeW(Number(data.charge_w));
        }
        setStatus(data.message || (data.already_at_goal ? 'Already at goal.' : 'Started.'), false);
        return refreshIntent();
      })
      .catch(function () {
        setStatus('Start request failed.', true);
        updateActionButtons();
      });
  }

  /**
   * @param {function(): void=} afterOk
   */
  function doCancel(afterOk) {
    cancelBtn.disabled = true;
    postAction('intent_cancel')
      .then(function (data) {
        if (!data || !data.ok) {
          setStatus((data && data.error) ? data.error : 'Cancel failed.', true);
        } else {
          setStatus(data.message || 'Cancel requested.', false);
        }
        return refreshIntent().then(function () {
          if (typeof afterOk === 'function') {
            afterOk();
          }
        });
      })
      .catch(function () {
        setStatus('Cancel request failed.', true);
        updateActionButtons();
      });
  }

  modeBar.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('[data-msk-mode]') : null;
    if (!btn || btn.disabled) {
      return;
    }
    var mode = btn.getAttribute('data-msk-mode');
    if (mode !== 'native' && mode !== 'force' && mode !== 'hold') {
      return;
    }
    if (p1DropActive) {
      return;
    }
    if (mode === currentMode) {
      return;
    }
    if (mode === 'hold' && intentBusy()) {
      showConfirm(
        'Force charge is active',
        'Enabling Hold will disable Force charge and keep the battery idle.',
        function () {
          doCancel(function () {
            applyMode('hold');
          });
        }
      );
      return;
    }
    if (mode === 'force' && holdBusy()) {
      showConfirm(
        'Hold is active',
        'Enabling Force charge will disable Hold.',
        function () {
          doHoldCancel(function () {
            applyMode('force');
          });
        }
      );
      return;
    }
    if (mode === 'native' && intentBusy()) {
      showConfirm(
        'Return to Native zero-sum?',
        'This cancels the active force-charge and returns the Marstek to Self Consumption.',
        function () {
          doCancel(function () {
            applyMode('native');
          });
        }
      );
      return;
    }
    if (mode === 'native' && holdBusy()) {
      showConfirm(
        'Return to Native zero-sum?',
        'This de-holds and returns the Marstek to Self Consumption.',
        function () {
          doHoldCancel(function () {
            applyMode('native');
          });
        }
      );
      return;
    }
    applyMode(mode);
  });

  modalDismiss.addEventListener('click', hideModal);
  modal.addEventListener('click', function (ev) {
    if (ev.target === modal) {
      hideModal();
    }
  });
  modalConfirm.addEventListener('click', function () {
    var fn = pendingConfirm;
    hideModal();
    if (typeof fn === 'function') {
      fn();
    }
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && !modal.classList.contains('hidden')) {
      hideModal();
    }
  });

  goalInput.addEventListener('input', updateActionButtons);

  wMinusBtn.addEventListener('click', function () {
    if (wMinusBtn.disabled) {
      return;
    }
    bumpChargeW(-chargeWStep);
  });
  wPlusBtn.addEventListener('click', function () {
    if (wPlusBtn.disabled) {
      return;
    }
    bumpChargeW(chargeWStep);
  });

  startBtn.addEventListener('click', function () {
    if (startBtn.disabled) {
      return;
    }
    var goal = parseFloat(String(goalInput.value));
    showConfirm(
      'Start force-charge?',
      'Charge at ' + chargeW + ' W until about ' + goal + '% SOC, then return to Self Consumption.',
      doStart
    );
  });

  cancelBtn.addEventListener('click', function () {
    if (cancelBtn.disabled) {
      return;
    }
    showConfirm(
      'Cancel force-charge?',
      'Stop forced charging and return the Marstek to Self Consumption.',
      function () { doCancel(); }
    );
  });

  function doHoldCancel(afterOk) {
    if (holdDeholdBtn) {
      holdDeholdBtn.disabled = true;
    }
    postAction('hold_cancel').then(function (data) {
      if (!data || !data.ok) {
        if (holdStatusEl) {
          holdStatusEl.textContent = (data && data.error) ? data.error : 'De-hold failed.';
        }
        updateHoldButtons();
        return;
      }
      refreshIntent().then(function () {
        if (typeof afterOk === 'function') {
          afterOk();
        }
      });
    }).catch(function () {
      if (holdStatusEl) {
        holdStatusEl.textContent = 'De-hold request failed.';
      }
      updateHoldButtons();
    });
  }

  if (holdStartBtn) {
    holdStartBtn.addEventListener('click', function () {
      if (holdStartBtn.disabled) {
        return;
      }
      var indefinite = !!(holdIndefRadio && holdIndefRadio.checked);
      var untilLocal = holdUntilLocal ? String(holdUntilLocal.value || '') : '';
      var warn = intentBusy()
        ? 'Force charge is active. Enabling Hold will disable Force charge. '
        : '';
      showConfirm(
        'Start Hold?',
        warn + (indefinite
          ? 'Keep the battery idle until you de-hold.'
          : 'Keep the battery idle until ' + untilLocal.replace('T', ' ') + '.'),
        function () {
          postAction('hold_start', {
            indefinite: indefinite ? '1' : '0',
            until_local: untilLocal
          }).then(function (data) {
            if (!data || !data.ok) {
              if (holdStatusEl) {
                holdStatusEl.textContent = (data && data.error) ? data.error : 'Hold start failed.';
              }
              return;
            }
            refreshIntent();
          }).catch(function () {
            if (holdStatusEl) {
              holdStatusEl.textContent = 'Hold start failed.';
            }
          });
        }
      );
    });
  }
  if (holdDeholdBtn) {
    holdDeholdBtn.addEventListener('click', function () {
      if (holdDeholdBtn.disabled) {
        return;
      }
      showConfirm(
        'De-hold?',
        'Stop Hold and return the Marstek to Self Consumption.',
        function () { doHoldCancel(function () { applyMode('native'); }); }
      );
    });
  }
  if (holdUntilRadio) {
    holdUntilRadio.addEventListener('change', updateHoldButtons);
  }
  if (holdIndefRadio) {
    holdIndefRadio.addEventListener('change', updateHoldButtons);
  }
  if (holdUntilLocal) {
    holdUntilLocal.addEventListener('input', updateHoldButtons);
  }

  applyMode('native');
  syncWLabel();
  updateHoldButtons();
  setModeBarDisabled(p1DropActive);
  pollTimer = setInterval(refreshIntent, 3000);
  // Timed Hold remaining dd HH:MM rolls on the minute; tick locally between status polls.
  setInterval(function () {
    if (holdBusy() && openHold && openHold.target_start_ts != null && openHold.target_start_ts !== '') {
      updateHoldButtons();
    }
  }, 1000);
  refreshIntent();
})();
</script>
<?php endif; ?>
<?php if ($configured): ?>
<script>
(function () {
  'use strict';
  var liveCb = document.getElementById('mskStatusLive');
  if (!liveCb) {
    return;
  }
  var timer = null;
  var STATUS_MS = 5000;

  /**
   * @param {string} id
   * @param {string} text
   */
  function setText(id, text) {
    var el = document.getElementById(id);
    if (el) {
      el.textContent = text;
    }
  }

  function paintStatus(data) {
    if (!data || !data.ok) {
      return;
    }
    setText('mskStatSoc', data.soc_pct_s || '—');
    setText('mskStatState', data.power_state || '—');
    var stateEl = document.getElementById('mskStatState');
    if (stateEl) {
      stateEl.className = 'text-xl font-semibold text-slate-700';
      if (data.power_state === 'Charge') {
        stateEl.className = 'text-xl font-semibold text-sky-700';
      } else if (data.power_state === 'Discharge') {
        stateEl.className = 'text-xl font-semibold text-amber-700';
      } else if (data.power_state === 'Hold') {
        stateEl.className = 'text-xl font-semibold text-slate-600';
      }
    }
    setText('mskStatRemaining', data.remaining_kwh_s || '—');
    setText('mskStatUsable', data.usable_kwh_s || '—');
    setText('mskStatUsablePct', data.usable_pct_s || '');
    setText('mskStatHeadroom', data.headroom_kwh_s || '—');
    setText('mskStatRate', data.soc_rate_s || '—');
    setText('mskStatEndurance', data.endurance_hhmm || '—');
    setText('mskStatRte', data.rte_pct_s || '—');
    var emsInc = document.getElementById('mskStatEmsInconsistent');
    if (emsInc) {
      if (data.ems_counters_inconsistent) {
        emsInc.classList.remove('hidden');
      } else {
        emsInc.classList.add('hidden');
      }
    }
    setText('mskStatLost', data.lost_kwh_s || '—');
    setText('mskStatLifeChg', data.total_chg_s || '—');
    setText('mskStatLifeDis', data.total_dis_s || '—');
    setText('mskStatEmsMonthChg', data.ems_month_chg_s || '—');
    setText('mskStatEmsMonthDis', data.ems_month_dis_s || '—');
    setText('mskStatHpMonthChg', data.hp_month_chg_s || '—');
    setText('mskStatHpMonthDis', data.hp_month_dis_s || '—');
    setText('mskStatEmsDayChg', data.ems_day_chg_s || '—');
    setText('mskStatEmsDayDis', data.ems_day_dis_s || '—');
    setText('mskStatHpDayChg', data.hp_day_chg_s || '—');
    setText('mskStatHpDayDis', data.hp_day_dis_s || '—');
    setText('mskStatHpDaySrc', data.hp_day_src || '—');
    setText('mskPackLink', data.link_s || '—');
    var linkEl = document.getElementById('mskPackLink');
    if (linkEl) {
      linkEl.className = 'text-sm font-semibold ' + (data.link_ok ? 'text-emerald-700' : 'text-rose-700');
    }
    setText('mskPackHb', data.hb_s || '—');
    var hbEl = document.getElementById('mskPackHb');
    if (hbEl) {
      hbEl.className = 'text-sm font-semibold ' + (data.hb_stale ? 'text-amber-700' : 'text-emerald-700');
    }
    setText('mskPackSampleAge', data.sample_age_s || '—');
    setText('mskPackRestart', data.restart_s || '—');
    setText('mskTechAcW', data.ac_power_w_s || '—');
    setText('mskTechDcW', data.dc_power_w_s || '—');
    setText('mskTechCap', data.capacity_kwh_s || '—');
    setText('mskTechBattV', data.batt_v_s || '—');
    setText('mskTechBattA', data.batt_a_s || '—');
    setText('mskTechCycles', data.cycles_s || '—');
    setText('mskTechCell', data.cell_s || '—');
    setText('mskTechCellDelta', data.cell_delta_s || '');
    setText('mskTechRs485', data.rs485_s || '—');
    var wmEl = document.getElementById('mskTechWorkMode');
    if (wmEl) {
      var wmText = data.work_mode_s || '—';
      wmEl.textContent = wmText;
      var wmBad = !!data.work_mode_anomaly || wmText !== 'Self consumption';
      if (wmBad) {
        wmEl.className = 'text-sm font-bold text-rose-700';
        wmEl.setAttribute('title', data.work_mode_anomaly_title || 'Expected: Self consumption. Our control uses Modbus overrides on top of that mode. This value should not appear in normal operation.');
      } else {
        wmEl.className = 'text-sm font-semibold text-slate-900';
        wmEl.removeAttribute('title');
      }
    }
    var inv = document.getElementById('mskTechInv');
    if (inv) {
      if (data.inv_state !== null && data.inv_state !== undefined && data.inv_state !== '') {
        inv.textContent = 'inv_state ' + String(data.inv_state);
        inv.classList.remove('hidden');
      } else {
        inv.textContent = '';
        inv.classList.add('hidden');
      }
    }
    var faultWrap = document.getElementById('mskStatFaultWrap');
    var faultEl = document.getElementById('mskStatFault');
    if (faultWrap && faultEl) {
      if (data.fault_s) {
        faultEl.textContent = data.fault_s;
        faultWrap.classList.remove('hidden');
      } else {
        faultEl.textContent = '';
        faultWrap.classList.add('hidden');
      }
    }
  }

  function fetchStatus() {
    var url = window.location.pathname + (window.location.pathname.indexOf('?') >= 0 ? '&' : '?') + 'ajax=status';
    return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(paintStatus)
      .catch(function () { /* ignore */ });
  }

  function stopStatusLive() {
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
  }

  function startStatusLive() {
    stopStatusLive();
    fetchStatus();
    timer = setInterval(fetchStatus, STATUS_MS);
  }

  liveCb.addEventListener('change', function () {
    if (liveCb.checked) {
      startStatusLive();
    } else {
      stopStatusLive();
    }
  });
})();
</script>
<?php endif; ?>
<?php if ($configured): ?>
<script>
(function () {
    'use strict';
    const HP = <?= json_encode($hpPalette, JSON_UNESCAPED_SLASHES) ?>;
    const details = document.getElementById('mskChartDetails');
    const host = document.getElementById('mskLiveChart');
    const msg = document.getElementById('mskChartMsg');
    const liveCb = document.getElementById('mskChartLive');
    const liveHint = document.getElementById('mskChartLiveHint');
    const refreshBtn = document.getElementById('mskChartRefresh');
    const seriesGrid = document.getElementById('mskSeriesGrid');
    const seriesBatt = document.getElementById('mskSeriesBatt');
    const seriesSolar = document.getElementById('mskSeriesSolar');
    const liveGridW = document.getElementById('mskLiveGridW');
    const liveBattW = document.getElementById('mskLiveBattW');
    const liveSolarW = document.getElementById('mskLiveSolarW');
    if (!details || !host) {
        return;
    }

    let windowSec = 60;
    let chart = null;
    let apexReady = false;
    let apexLoading = false;
    let fetchInflight = false;
    let liveTimer = null;
    let liveStartedAt = 0;
    let lastPayload = null;
    /** @type {{battery: Array, grid: Array, solar: Array}} */
    let pointCache = { battery: [], grid: [], solar: [] };
    let rafId = null;
    let lastPaintMs = 0;
    const LIVE_MS = 1000;
    const LIVE_MAX_MS = 10 * 60 * 1000;
    const PAINT_MIN_MS = 33; // ~30 fps smooth scroll
    const marstekYScale = typeof hpCreateYScaleState === 'function'
        ? hpCreateYScaleState()
        : { fitted: null, offset: 0, beginPaint: function () { return true; }, setFitted: function (f) { this.fitted = f; }, nudge: function () { return false; } };

    /**
     * @returns {string}
     */
    function marstekWindowKey() {
        return String(windowSec)
            + '|g' + (wantGrid() ? '1' : '0')
            + '|b' + (wantBatt() ? '1' : '0')
            + '|s' + (wantSolar() ? '1' : '0');
    }

    /**
     * A30: snap W domain (force 0); reuse across live paints until window/series key changes.
     *
     * @param {Array<Array<{x:number,y:number}>>} seriesList
     * @returns {{min:number,max:number,step?:number}}
     */
    function marstekDomain(seriesList) {
        marstekYScale.beginPaint(marstekWindowKey());
        if (!marstekYScale.fitted || !marstekYScale.fitted.watt) {
            let domain;
            if (typeof hpSnapDomain === 'function') {
                const acc = { min: Infinity, max: -Infinity };
                for (let s = 0; s < seriesList.length; s++) {
                    const pts = seriesList[s];
                    for (let i = 0; i < pts.length; i++) {
                        const y = pts[i] && pts[i].y;
                        if (y === null || y === undefined || !Number.isFinite(Number(y))) {
                            continue;
                        }
                        const n = Number(y);
                        if (n < acc.min) acc.min = n;
                        if (n > acc.max) acc.max = n;
                    }
                }
                domain = hpSnapDomain(
                    Number.isFinite(acc.min) ? acc.min : 0,
                    Number.isFinite(acc.max) ? acc.max : 1000,
                    { kind: 'W', forceZero: true }
                );
            } else {
                domain = wattExtent100(seriesList);
                domain.step = 100;
            }
            marstekYScale.setFitted({ watt: domain });
        }
        let applied = marstekYScale.fitted.watt;
        if (typeof hpApplyYOffset === 'function') {
            const shifted = hpApplyYOffset(applied, marstekYScale.offset);
            if (shifted) {
                applied = shifted;
            } else {
                marstekYScale.offset = 0;
            }
        }
        return applied;
    }

    function setMsg(text, isErr) {
        if (!msg) {
            return;
        }
        msg.textContent = text || '';
        msg.className = 'text-xs ' + (isErr ? 'text-rose-600' : 'text-slate-500');
    }

    function wantGrid() {
        return !!(seriesGrid && seriesGrid.checked);
    }
    function wantBatt() {
        return !!(seriesBatt && seriesBatt.checked);
    }
    function wantSolar() {
        return !!(seriesSolar && seriesSolar.checked);
    }

    function paintWinButtons() {
        document.querySelectorAll('.msk-win-btn').forEach(function (btn) {
            const on = parseInt(btn.getAttribute('data-msk-win'), 10) === windowSec;
            btn.classList.toggle('border-indigo-500', on);
            btn.classList.toggle('bg-indigo-50', on);
            btn.classList.toggle('text-indigo-800', on);
            btn.classList.toggle('border-slate-200', !on);
            btn.classList.toggle('text-slate-600', !on);
        });
    }

    function stopSmooth() {
        if (rafId !== null) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        lastPaintMs = 0;
    }

    function stopLive(reason) {
        if (liveTimer) {
            clearInterval(liveTimer);
            liveTimer = null;
        }
        stopSmooth();
        liveStartedAt = 0;
        if (liveCb) {
            liveCb.checked = false;
        }
        if (liveHint) {
            liveHint.textContent = reason || '';
        }
    }

    function destroyChart() {
        stopSmooth();
        if (chart) {
            try {
                chart.destroy();
            } catch (e) { /* ignore */ }
            chart = null;
        }
        host.innerHTML = '';
    }

    /**
     * Clip to window and pin a tip at viewEnd so the line always reaches "now".
     * @param {Array<{x:number,y:number}>} pts
     * @param {number} startMs
     * @param {number} endMs
     * @return {Array<{x:number,y:number}>}
     */
    function clipExtend(pts, startMs, endMs) {
        if (!pts || !pts.length) {
            return [];
        }
        const out = [];
        for (let i = 0; i < pts.length; i++) {
            const p = pts[i];
            if (p.x >= startMs - 1500 && p.x <= endMs + 500) {
                out.push(p);
            }
        }
        if (!out.length) {
            const last = pts[pts.length - 1];
            out.push({ x: startMs, y: last.y });
            out.push({ x: endMs, y: last.y });
            return out;
        }
        const last = out[out.length - 1];
        if (last.x < endMs) {
            out.push({ x: endMs, y: last.y });
        }
        return out;
    }

    function loadApex(cb) {
        if (apexReady) {
            cb();
            return;
        }
        if (apexLoading) {
            return;
        }
        apexLoading = true;
        const s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/apexcharts';
        s.onload = function () {
            apexReady = true;
            apexLoading = false;
            cb();
        };
        s.onerror = function () {
            apexLoading = false;
            setMsg('Failed to load ApexCharts.', true);
        };
        document.head.appendChild(s);
    }

    /**
     * Y domain: floor min to 100 W below lowest point; ceil max to 100 W above highest.
     * @param {Array<Array<{x:number,y:number}>>} seriesList
     * @return {{min:number,max:number}}
     */
    function wattExtent100(seriesList) {
        let min = Infinity;
        let max = -Infinity;
        for (let s = 0; s < seriesList.length; s++) {
            const pts = seriesList[s];
            for (let i = 0; i < pts.length; i++) {
                const y = pts[i] && pts[i].y;
                if (y === null || y === undefined || !Number.isFinite(Number(y))) {
                    continue;
                }
                const n = Number(y);
                if (n < min) min = n;
                if (n > max) max = n;
            }
        }
        if (!Number.isFinite(min) || !Number.isFinite(max)) {
            return { min: 0, max: 100 };
        }
        let lo = Math.floor(min / 100) * 100;
        let hi = Math.ceil(max / 100) * 100;
        if (lo === hi) {
            lo -= 100;
            hi += 100;
        }
        return { min: lo, max: hi };
    }

    /**
     * @param {Array<{x:number,y:number}>} pts
     * @return {number|null}
     */
    function lastY(pts) {
        if (!pts || !pts.length) {
            return null;
        }
        const y = pts[pts.length - 1].y;
        return (y === null || y === undefined || !Number.isFinite(Number(y))) ? null : Number(y);
    }

    /**
     * @param {HTMLElement|null} el
     * @param {boolean} on
     * @param {number|null} w
     */
    function setLiveCounter(el, on, w) {
        if (!el) {
            return;
        }
        if (!on) {
            el.textContent = '';
            return;
        }
        if (w === null || !Number.isFinite(w)) {
            el.textContent = '—';
            return;
        }
        el.textContent = Math.round(w) + ' W';
    }

    function paintLiveCounters() {
        setLiveCounter(liveGridW, wantGrid(), lastY(pointCache.grid));
        setLiveCounter(liveBattW, wantBatt(), lastY(pointCache.battery));
        setLiveCounter(liveSolarW, wantSolar(), lastY(pointCache.solar));
    }

    function yAxesFor(seriesNames, domain) {
        const yaxes = [];
        for (let i = 0; i < seriesNames.length; i++) {
            if (typeof hpBuildYAxis === 'function') {
                yaxes.push(hpBuildYAxis(
                    { min: domain.min, max: domain.max, step: domain.step || 100, kind: 'W' },
                    {
                        show: i === 0,
                        suffix: i === 0 ? ' W' : '',
                        decimals: 0,
                        seriesName: seriesNames[i],
                        title: i === 0
                            ? { text: 'W', style: { color: '#64748b', fontSize: '11px' } }
                            : undefined,
                        labels: i === 0 ? undefined : { show: false }
                    }
                ));
            } else {
                yaxes.push({
                    seriesName: seriesNames[i],
                    min: domain.min,
                    max: domain.max,
                    forceNiceScale: false,
                    show: i === 0,
                    title: i === 0
                        ? { text: 'W', style: { color: '#64748b', fontSize: '11px' } }
                        : undefined,
                    labels: i === 0
                        ? {
                            formatter: function (v) {
                                return (v === null || v === undefined || !Number.isFinite(Number(v)))
                                    ? ''
                                    : (Math.round(Number(v)) + ' W');
                            },
                            style: { fontSize: '10px', colors: '#94a3b8' }
                        }
                        : { show: false },
                    axisBorder: { show: i === 0 },
                    axisTicks: { show: i === 0 }
                });
            }
        }
        return yaxes.length === 1 ? yaxes[0] : yaxes;
    }

    /**
     * Build series clipped to the live window with tips pinned at wall-clock now.
     * @return {{series: Array, colors: string[], strokeW: number[], lists: Array, names: string[]}|null}
     */
    function frameSeries() {
        const endMs = Date.now();
        const startMs = endMs - (windowSec * 1000);
        const series = [];
        const colors = [];
        const strokeW = [];
        const lists = [];
        if (wantGrid()) {
            const g = clipExtend(pointCache.grid, startMs, endMs);
            if (g.length) {
                series.push({ name: 'Grid', type: 'line', data: g });
                colors.push(HP.grid);
                strokeW.push(2);
                lists.push(g);
            }
        }
        if (wantBatt()) {
            const b = clipExtend(pointCache.battery, startMs, endMs);
            if (b.length) {
                series.push({ name: 'Battery', type: 'line', data: b });
                colors.push(HP.battery);
                strokeW.push(2);
                lists.push(b);
            }
        }
        if (wantSolar()) {
            const s = clipExtend(pointCache.solar, startMs, endMs);
            if (s.length) {
                series.push({ name: 'Solar', type: 'line', data: s });
                colors.push(HP.solar);
                strokeW.push(2);
                lists.push(s);
            }
        }
        if (!series.length) {
            return null;
        }
        return {
            series: series,
            colors: colors,
            strokeW: strokeW,
            lists: lists,
            names: series.map(function (x) { return x.name; }),
            startMs: startMs,
            endMs: endMs
        };
    }

    function paintSmooth(ts) {
        rafId = requestAnimationFrame(paintSmooth);
        if (!chart || !details.open) {
            return;
        }
        if (ts - lastPaintMs < PAINT_MIN_MS) {
            return;
        }
        lastPaintMs = ts;
        const framed = frameSeries();
        if (!framed) {
            return;
        }
        // A30 L2: live paint does not refit Y; reuse snapped domain for this window.
        const domain = marstekDomain(framed.lists);
        // No Apex animation on axis: RAF already provides continuous 1:1 time scroll.
        chart.updateOptions({
            colors: framed.colors,
            stroke: { curve: 'smooth', width: framed.strokeW },
            xaxis: { min: framed.startMs, max: framed.endMs },
            yaxis: yAxesFor(framed.names, domain)
        }, false, false);
        chart.updateSeries(framed.series, false);
        paintLiveCounters();
    }

    function startSmooth() {
        stopSmooth();
        lastPaintMs = 0;
        rafId = requestAnimationFrame(paintSmooth);
    }

    function ingestPayload(payload) {
        lastPayload = payload;
        pointCache = {
            battery: Array.isArray(payload.battery) ? payload.battery : [],
            grid: Array.isArray(payload.grid) ? payload.grid : [],
            solar: Array.isArray(payload.solar) ? payload.solar : []
        };
    }

    function ensureChart() {
        const framed = frameSeries();
        if (!framed) {
            destroyChart();
            setMsg('No samples for selected series in this window.', false);
            return;
        }
        if (chart) {
            startSmooth();
            return;
        }
        const domain = marstekDomain(framed.lists);
        const tipTitle = {
            formatter: function (seriesName) {
                if (seriesName === 'Grid') {
                    return 'Grid (P1 total)';
                }
                if (seriesName === 'Solar') {
                    return 'Solar (logger ~5 s)';
                }
                return seriesName;
            }
        };
        const options = {
            series: framed.series,
            chart: {
                type: 'line',
                height: 288,
                animations: { enabled: false },
                toolbar: { show: false },
                zoom: { enabled: false }
            },
            colors: framed.colors,
            stroke: { curve: 'smooth', width: framed.strokeW },
            dataLabels: { enabled: false },
            legend: { show: true, position: 'top' },
            xaxis: {
                type: 'datetime',
                min: framed.startMs,
                max: framed.endMs,
                labels: { datetimeUTC: false, format: 'HH:mm', style: { fontSize: '10px', colors: '#94a3b8' } }
            },
            yaxis: yAxesFor(framed.names, domain),
            grid: { borderColor: '#f1f5f9', strokeDashArray: 4 },
            tooltip: {
                shared: true,
                x: { format: 'HH:mm' },
                y: {
                    formatter: function (val) {
                        if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                            return '';
                        }
                        return Math.round(Number(val)) + ' W';
                    },
                    title: tipTitle
                }
            },
            annotations: {
                yaxis: [{ y: 0, borderColor: '#94a3b8', borderWidth: 1 }]
            }
        };
        chart = new ApexCharts(host, options);
        chart.render().then(function () {
            startSmooth();
            paintLiveCounters();
            if (typeof hpMountYScaleButtons === 'function') {
                hpMountYScaleButtons(host, {
                    onUp: function () {
                        if (marstekYScale.nudge(1) && chart) {
                            const framed2 = frameSeries();
                            if (framed2) {
                                chart.updateOptions({
                                    yaxis: yAxesFor(framed2.names, marstekDomain(framed2.lists))
                                }, false, false);
                            }
                        }
                    },
                    onDown: function () {
                        if (marstekYScale.nudge(-1) && chart) {
                            const framed2 = frameSeries();
                            if (framed2) {
                                chart.updateOptions({
                                    yaxis: yAxesFor(framed2.names, marstekDomain(framed2.lists))
                                }, false, false);
                            }
                        }
                    }
                });
            }
            setMsg('Live · ' + (windowSec / 60) + ' min window · smooth scroll', false);
        });
    }

    function fetchChart(quiet) {
        if (fetchInflight) {
            return;
        }
        fetchInflight = true;
        if (!quiet) {
            setMsg('Loading…', false);
        }
        const url = 'index.php?ajax=chart&window=' + encodeURIComponent(String(windowSec))
            + '&_=' + String(Date.now());
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                fetchInflight = false;
                if (!data || !data.ok) {
                    setMsg((data && data.error) ? data.error : 'Chart load failed', true);
                    return;
                }
                ingestPayload(data);
                loadApex(function () {
                    ensureChart();
                });
            })
            .catch(function () {
                fetchInflight = false;
                setMsg('Chart request failed', true);
            });
    }

    function startLive() {
        if (liveTimer) {
            clearInterval(liveTimer);
            liveTimer = null;
        }
        if (liveCb) {
            liveCb.checked = true;
        }
        liveStartedAt = Date.now();
        if (liveHint) {
            liveHint.textContent = 'Live on (auto-off 10 min)';
        }
        liveTimer = setInterval(function () {
            if (!details.open) {
                stopLive('Collapsed');
                destroyChart();
                return;
            }
            if (Date.now() - liveStartedAt >= LIVE_MAX_MS) {
                stopLive('Live auto-off after 10 min');
                return;
            }
            fetchChart(true);
        }, LIVE_MS);
        fetchChart(false);
    }

    details.addEventListener('toggle', function () {
        if (details.open) {
            paintWinButtons();
            // B6: auto-start Live on expand.
            startLive();
        } else {
            stopLive('Collapsed');
            destroyChart();
            lastPayload = null;
        }
    });

    document.querySelectorAll('.msk-win-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            windowSec = parseInt(btn.getAttribute('data-msk-win'), 10) || 60;
            paintWinButtons();
            destroyChart();
            if (details.open) {
                fetchChart(false);
            }
        });
    });

    [seriesGrid, seriesBatt, seriesSolar].forEach(function (el) {
        if (!el) {
            return;
        }
        el.addEventListener('change', function () {
            paintLiveCounters();
            if (lastPayload) {
                destroyChart();
                loadApex(function () {
                    ensureChart();
                });
            } else if (details.open) {
                fetchChart(false);
            }
        });
    });

    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () {
            if (!details.open) {
                details.open = true;
                return;
            }
            fetchChart(false);
        });
    }

    if (liveCb) {
        liveCb.addEventListener('change', function () {
            if (liveCb.checked) {
                if (!details.open) {
                    details.open = true;
                    return;
                }
                startLive();
            } else {
                stopLive('Paused');
            }
        });
    }

    paintWinButtons();
})();
</script>
<script>
(function () {
  'use strict';
  var body = document.getElementById('mskCyclesBody');
  var openWrap = document.getElementById('mskCycleOpenWrap');
  var openBody = document.getElementById('mskCycleOpenBody');
  var meta = document.getElementById('mskCyclesMeta');
  var msg = document.getElementById('mskCyclesMsg');
  var prevBtn = document.getElementById('mskCyclesPrev');
  var nextBtn = document.getElementById('mskCyclesNext');
  var refreshBtn = document.getElementById('mskCyclesRefresh');
  var clearBtn = document.getElementById('mskCyclesClear');
  var filterForm = document.getElementById('mskCyclesFilters');
  if (!body || !openWrap || !openBody || !meta || !prevBtn || !nextBtn || !filterForm) {
    return;
  }
  var page = 0;
  var busy = false;
  var filterTimer = null;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function dash(v) {
    if (v === null || v === undefined || v === '') {
      return '—';
    }
    return String(v);
  }

  function filterQuery() {
    var fd = new FormData(filterForm);
    var parts = [];
    fd.forEach(function (val, key) {
      var s = String(val == null ? '' : val).trim();
      if (s !== '') {
        parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(s));
      }
    });
    return parts.join('&');
  }

  function rowHtml(r) {
    var soc = dash(r.soc_start) + ' → ' + dash(r.soc_end);
    if (r.soc_delta !== null && r.soc_delta !== undefined && r.soc_delta !== '' && r.soc_delta !== '—') {
      soc += ' (' + (String(r.soc_delta).charAt(0) === '-' ? '' : '+') + dash(r.soc_delta) + ')';
    }
    var energy = dash(r.remaining_delta) + ' / ' + dash(r.usable_delta) + ' kWh';
    var chg = dash(r.avg_charge_w) + ' / ' + dash(r.max_charge_w) + ' W';
    var force = '—';
    if (r.reason === 'Force' || (r.goal_soc_pct && r.goal_soc_pct !== '—') || (r.setpoint_w && r.setpoint_w !== '—')) {
      force = 'goal ' + dash(r.goal_soc_pct) + '% @ ' + dash(r.setpoint_w) + ' W';
      if (r.intent_id) {
        force += ' #' + r.intent_id;
      }
    }
    return '<tr>'
      + '<td class="px-2 py-1.5 whitespace-nowrap font-mono">' + esc(r.start_s) + '</td>'
      + '<td class="px-2 py-1.5 whitespace-nowrap font-mono">' + esc(r.end_s) + '</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(r.elapsed_s) + '</td>'
      + '<td class="px-2 py-1.5">' + esc(r.reason) + '</td>'
      + '<td class="px-2 py-1.5">' + esc(r.end_cause) + '</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(soc) + '</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(energy) + '</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(dash(r.max_net_draw_w)) + ' W</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(chg) + '</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(dash(r.peak_15min_w)) + ' W</td>'
      + '<td class="px-2 py-1.5 font-mono">' + esc(force) + '</td>'
      + '</tr>';
  }

  function paintOpen(o) {
    if (!o) {
      openWrap.classList.add('hidden');
      openBody.innerHTML = '';
      return;
    }
    openWrap.classList.remove('hidden');
    openBody.innerHTML =
      '<div>Started ' + esc(o.start_s) + ' · elapsed ' + esc(o.elapsed_s) + ' · ' + esc(o.reason) + '</div>'
      + '<div>SOC ' + esc(dash(o.soc_start)) + ' → ' + esc(dash(o.soc_end))
      + ' · max import ' + esc(dash(o.max_net_draw_w)) + ' W'
      + ' · avg/max chg ' + esc(dash(o.avg_charge_w)) + '/' + esc(dash(o.max_charge_w)) + ' W'
      + ' · peak 15m ' + esc(dash(o.peak_15min_w)) + ' W</div>';
  }

  function loadCycles() {
    if (busy) {
      return;
    }
    busy = true;
    if (msg) {
      msg.textContent = '';
    }
    var fq = filterQuery();
    var url = 'index.php?ajax=cycles&page=' + encodeURIComponent(String(page))
      + (fq ? '&' + fq : '');
    fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        busy = false;
        if (!data || !data.ok) {
          body.innerHTML = '<tr><td colspan="11" class="px-2 py-4 text-rose-700">Failed to load cycles.</td></tr>';
          if (msg) {
            msg.textContent = (data && data.error) ? data.error : 'Load failed';
          }
          return;
        }
        page = data.page || 0;
        paintOpen(data.open || null);
        var rows = data.rows || [];
        if (!rows.length) {
          body.innerHTML = '<tr><td colspan="11" class="px-2 py-4 text-slate-500">No closed charge cycles match.</td></tr>';
        } else {
          body.innerHTML = rows.map(rowHtml).join('');
        }
        var total = data.total_closed || 0;
        var size = data.page_size || 100;
        var from = total === 0 ? 0 : (page * size) + 1;
        var to = Math.min(total, (page + 1) * size);
        meta.textContent = total === 0
          ? '0 closed cycles (filtered)'
          : ('Showing ' + from + '-' + to + ' of ' + total + ' closed');
        if (data.has_prev) {
          prevBtn.classList.remove('hidden');
        } else {
          prevBtn.classList.add('hidden');
        }
        if (data.has_next) {
          nextBtn.classList.remove('hidden');
        } else {
          nextBtn.classList.add('hidden');
        }
      })
      .catch(function () {
        busy = false;
        body.innerHTML = '<tr><td colspan="11" class="px-2 py-4 text-rose-700">Failed to load cycles.</td></tr>';
      });
  }

  function onFilterChange() {
    page = 0;
    if (filterTimer) {
      clearTimeout(filterTimer);
    }
    filterTimer = setTimeout(loadCycles, 300);
  }

  filterForm.addEventListener('input', onFilterChange);
  filterForm.addEventListener('change', onFilterChange);

  prevBtn.addEventListener('click', function () {
    if (page > 0) {
      page -= 1;
      loadCycles();
    }
  });
  nextBtn.addEventListener('click', function () {
    page += 1;
    loadCycles();
  });
  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () { loadCycles(); });
  }
  if (clearBtn) {
    clearBtn.addEventListener('click', function () {
      filterForm.reset();
      page = 0;
      loadCycles();
    });
  }
  loadCycles();
  setInterval(loadCycles, 15000);
})();
</script>
<?php endif; ?>
</body>
</html>
