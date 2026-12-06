<?php
# --- file: marstek/index.php ---
/**
 * B1c Marstek status page (/marstek): live pack/flows/today + link health.
 * Optional collapsed 1 s graph from marstek_raw (2/5/10 min; Refresh + Live).
 * B2b/B5: Force-charge pane (goal SOC + ±500 W Start/Cancel; live W re-apply).
 * B4: lifetime round-trip loss (chg - dis - usable) + calculated RTE % on Pack pane.
 * B5: Pack usable-SOC %/h + max-discharge endurance HH:MM @ 2500 W.
 */
date_default_timezone_set('Europe/Brussels');
require_once dirname(__DIR__) . '/site_settings.php';

const HP_FORCE_GOAL_SOC_MIN = 40.0;
const HP_FORCE_GOAL_SOC_MAX = 95.0;
const HP_FORCE_CHARGE_W_DEFAULT = 2000;
const HP_FORCE_CHARGE_W_MIN = 500;
const HP_FORCE_CHARGE_W_MAX = 2500;
const HP_FORCE_CHARGE_W_STEP = 500;
const HP_FORCE_CHARGE_W = HP_FORCE_CHARGE_W_DEFAULT; // back-compat
const HP_MAX_DISCHARGE_W = 2500;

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

$hp = hp_boot();
hp_require_ready($hp);
$settings = $hp['settings'];
$stored = $hp['stored'];
$pdo = $hp['pdo'];
$pageTitle = trim((string)($settings['site_page_title'] ?? '')) ?: 'Energy Dashboard';
$hpPalette = hp_chart_palette();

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
            ]);
            exit;
        }
        if ($action === 'intent_start' || $action === 'intent_cancel' || $action === 'intent_set_power') {
            if (!hp_integration_filled($settings, 'marstek') || !hp_integration_active($settings, 'marstek', $stored)) {
                echo json_encode(['ok' => false, 'error' => 'Marstek is not active.']);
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

// AJAX: 1 s Battery W + P1 grid W + SOC from marstek_raw.db (collapse graph only).
if (isset($_GET['ajax']) && (string)$_GET['ajax'] === 'chart') {
    header('Content-Type: application/json; charset=utf-8');
    $win = (int)($_GET['window'] ?? 120);
    if ($win !== 120 && $win !== 300 && $win !== 600) {
        $win = 120;
    }
    $end = time();
    $start = $end - $win;
    $rawPath = dirname(hp_db_path()) . DIRECTORY_SEPARATOR . 'marstek_raw.db';
    $battery = [];
    $grid = [];
    $soc = [];
    $err = null;
    if (!is_readable($rawPath)) {
        $err = 'marstek_raw.db not readable';
    } else {
        try {
            $raw = new PDO('sqlite:' . $rawPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $stmt = $raw->prepare(
                'SELECT ts, ac_power_w, p1_grid_w, soc_pct FROM marstek_samples_1s
                 WHERE ts >= ? AND ts <= ? ORDER BY ts ASC'
            );
            $stmt->execute([$start, $end]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $ts = (int)($row['ts'] ?? 0);
                if ($ts <= 0) {
                    continue;
                }
                $ms = $ts * 1000;
                if ($row['ac_power_w'] !== null && $row['ac_power_w'] !== '') {
                    $battery[] = ['x' => $ms, 'y' => (int)$row['ac_power_w']];
                }
                // Poller stores P1 on even seconds (~2 s); omit nulls (gaps, not zero-fill).
                if ($row['p1_grid_w'] !== null && $row['p1_grid_w'] !== '') {
                    $grid[] = ['x' => $ms, 'y' => (int)$row['p1_grid_w']];
                }
                if ($row['soc_pct'] !== null && $row['soc_pct'] !== '') {
                    $soc[] = ['x' => $ms, 'y' => (float)$row['soc_pct']];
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
        'window' => $win,
        'battery' => $battery,
        'grid' => $grid,
        'soc' => $soc,
    ]);
    exit;
}

$configured = hp_integration_filled($settings, 'marstek');
$active = hp_integration_active($settings, 'marstek', $stored);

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
    $restartLabel = date('Y-m-d H:i:s', $restartTs);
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

// B4: lost = lifetime chg - dis - usable (above 12% floor). Prefer poller field; recompute if missing.
$mskLost = null;
if (isset($live['roundtrip_lost_kwh']) && is_numeric($live['roundtrip_lost_kwh'])) {
    $mskLost = (float)$live['roundtrip_lost_kwh'];
} elseif (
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
}
$live['roundtrip_lost_kwh'] = $mskLost;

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

// Homepower today: warehouse daily_history + readings integral (local calendar).
$today = date('Y-m-d');
$todayStart = $today . ' 00:00:00';
$whChg = null;
$whDis = null;
$rdChg = null;
$rdDis = null;
try {
    $stmt = $pdo->prepare(
        'SELECT battery_charge_kwh, battery_discharge_kwh FROM daily_history WHERE date = ? LIMIT 1'
    );
    $stmt->execute([$today]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        if ($row['battery_charge_kwh'] !== null && $row['battery_charge_kwh'] !== '') {
            $whChg = (float)$row['battery_charge_kwh'];
        }
        if ($row['battery_discharge_kwh'] !== null && $row['battery_discharge_kwh'] !== '') {
            $whDis = (float)$row['battery_discharge_kwh'];
        }
    }
} catch (Throwable $e) {
    // Column may be absent on older DBs until schema ensure.
}

try {
    $stmt = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN battery_power_w > 0 THEN battery_power_w ELSE 0 END) AS chg_w_sum,
            SUM(CASE WHEN battery_power_w < 0 THEN -battery_power_w ELSE 0 END) AS dis_w_sum,
            COUNT(battery_power_w) AS n
         FROM readings
         WHERE timestamp >= ? AND battery_power_w IS NOT NULL"
    );
    $stmt->execute([$todayStart]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($row) && (int)($row['n'] ?? 0) > 0) {
        // 1-min mean W -> kWh: sum(W) * (1/60) / 1000
        $rdChg = round(((float)$row['chg_w_sum']) / 60.0 / 1000.0, 3);
        $rdDis = round(((float)$row['dis_w_sum']) / 60.0 / 1000.0, 3);
    }
} catch (Throwable $e) {
    // battery columns may be missing before first Marstek minute snap.
}

$ip = trim((string)($settings['marstek_ip'] ?? ''));
$unit = trim((string)($settings['marstek_unit_id'] ?? '1'));
$capSource = trim((string)($live['capacity_source'] ?? ''));
$capSourceLabel = $capSource === 'modbus_32105' ? 'Modbus 32105' : ($capSource !== '' ? $capSource : '—');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Marstek - <?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 text-slate-900 min-h-screen">
<main class="max-w-3xl mx-auto px-4 py-8 space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Battery (observe + force charge)</p>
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

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Live</h2>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                <div>
                    <p class="text-xs text-slate-500" title="State of Charge (%)">SOC</p>
                    <p class="text-xl font-mono font-semibold"><?= htmlspecialchars(msk_num($live['soc_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['soc_pct'] !== null && $live['soc_pct'] !== '') ? '%' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Battery W (L6)</p>
                    <p class="text-xl font-mono font-semibold"><?= htmlspecialchars(msk_int($live['ac_power_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['ac_power_w'] !== null && $live['ac_power_w'] !== '') ? ' W' : '' ?></p>
                    <p class="text-[10px] text-slate-400">+ charge / - discharge</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">State</p>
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
                    <p class="text-xl font-semibold <?= $stateClass ?>"><?= htmlspecialchars($powerState !== '' ? $powerState : '—', ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="text-[10px] text-slate-400">Hold deadband ±<?= (int)$deadband ?> W</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Remaining</p>
                    <p class="text-xl font-mono font-semibold"><?= htmlspecialchars(msk_num($live['remaining_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['remaining_kwh'] !== null && $live['remaining_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Modbus link</p>
                    <p class="text-sm font-semibold <?= $linkOk ? 'text-emerald-700' : 'text-rose-700' ?>">
                        <?= $linkOk ? 'OK' : 'Fail / unknown' ?>
                    </p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Poller heartbeat</p>
                    <p class="text-sm font-semibold <?= $hbStale ? 'text-amber-700' : 'text-emerald-700' ?>">
                        <?php if ($hbAge === null): ?>
                            No heartbeat
                        <?php elseif ($hbStale): ?>
                            Stale (<?= (int)$hbAge ?> s)
                        <?php else: ?>
                            Fresh (<?= (int)$hbAge ?> s)
                        <?php endif; ?>
                    </p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Sample age</p>
                    <p class="text-sm font-mono font-semibold">
                        <?= $sampleAge === null ? '—' : ((int)$sampleAge . ' s') ?>
                    </p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Work mode</p>
                    <p class="text-sm font-semibold">
                        <?php
                        $wm = trim((string)($live['work_mode_label'] ?? ''));
                        if ($wm === '' && $live['work_mode'] !== null && $live['work_mode'] !== '') {
                            $wm = 'raw ' . (string)$live['work_mode'];
                        }
                        echo htmlspecialchars($wm !== '' ? $wm : '—', ENT_QUOTES, 'UTF-8');
                        ?>
                    </p>
                    <?php if ($live['inv_state'] !== null && $live['inv_state'] !== ''): ?>
                        <p class="text-[10px] text-slate-400">inv_state <?= htmlspecialchars((string)$live['inv_state'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="text-sm text-slate-600 border-t border-slate-100 pt-3">
                <p class="text-xs text-slate-500 mb-1">Last poller start / restart</p>
                <?php if ($restartLabel !== ''): ?>
                    <p class="font-mono text-slate-900"><?= htmlspecialchars($restartLabel, ENT_QUOTES, 'UTF-8') ?>
                        <?php if ($restartReason !== ''): ?>
                            <span class="text-slate-500">· <?= htmlspecialchars($restartReason, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                    </p>
                <?php else: ?>
                    <p class="text-slate-500">—</p>
                <?php endif; ?>
            </div>
            <?php if (!empty($live['fault_label']) || (!empty($live['fault_code']) && (int)$live['fault_code'] !== 0)): ?>
                <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm p-3">
                    Fault:
                    <?= htmlspecialchars(
                        (string)($live['fault_label'] !== '' ? $live['fault_label'] : ('code ' . $live['fault_code'])),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </div>
            <?php endif; ?>
            <?php if ($rawWarn): ?>
                <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm p-3">
                    marstek_raw.db exceeded the soft size cap; retention tightened toward 14 days.
                </div>
            <?php endif; ?>
        </section>

        <?php if ($active): ?>
        <section id="mskForcePane" class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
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

        <section class="bg-white border border-slate-200 rounded-2xl p-6 shadow-sm">
            <details id="mskChartDetails" class="group">
                <summary class="cursor-pointer list-none flex flex-wrap items-center justify-between gap-2">
                    <span class="text-sm font-bold uppercase tracking-wider text-slate-500">Live 1 s graph</span>
                    <span class="text-xs text-slate-400 group-open:hidden">Expand for Battery / Grid / SOC</span>
                </summary>
                <div class="mt-4 space-y-3 border-t border-slate-100 pt-4">
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="text-xs text-slate-500 mr-1">Window</span>
                        <button type="button" data-msk-win="120" class="msk-win-btn px-2.5 py-1 rounded-lg border text-xs font-semibold border-indigo-500 bg-indigo-50 text-indigo-800">2 min</button>
                        <button type="button" data-msk-win="300" class="msk-win-btn px-2.5 py-1 rounded-lg border text-xs font-semibold border-slate-200 text-slate-600">5 min</button>
                        <button type="button" data-msk-win="600" class="msk-win-btn px-2.5 py-1 rounded-lg border text-xs font-semibold border-slate-200 text-slate-600">10 min</button>
                        <button type="button" id="mskChartRefresh" class="ml-2 px-2.5 py-1 rounded-lg border border-slate-200 text-xs font-semibold text-slate-700 hover:bg-slate-50">Refresh</button>
                        <label class="ml-2 inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700 cursor-pointer select-none">
                            <input type="checkbox" id="mskChartLive" class="rounded border-slate-300">
                            Live (5 s)
                        </label>
                        <span id="mskChartLiveHint" class="text-[10px] text-slate-400"></span>
                    </div>
                    <p class="text-[11px] text-slate-500">From <code>marstek_raw</code> 1 s samples (Battery L6, P1 grid total, SOC). P1 is stored ~every 2 s. Fetch on first expand + Refresh; Live polls every 5 s and auto-offs after 10 min. Collapsing stops Live and destroys the chart.</p>
                    <div id="mskLiveChart" class="w-full h-72"></div>
                    <p id="mskChartMsg" class="text-xs text-slate-500"></p>
                </div>
            </details>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Pack</h2>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                <div>
                    <p class="text-xs text-slate-500">Capacity</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['capacity_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['capacity_kwh'] !== null && $live['capacity_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400"><?= htmlspecialchars($capSourceLabel, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Usable (above <?= htmlspecialchars(msk_num($live['soc_floor_pct'], 0), ENT_QUOTES, 'UTF-8') ?>% floor)</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['usable_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['usable_kwh'] !== null && $live['usable_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400"><?= htmlspecialchars(msk_num($live['usable_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['usable_pct'] !== null && $live['usable_pct'] !== '') ? '% usable' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Headroom to 100%</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['headroom_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['headroom_kwh'] !== null && $live['headroom_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Pack V / A</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['batt_v'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['batt_v'] !== null && $live['batt_v'] !== '') ? ' V' : '' ?></p>
                    <p class="text-[10px] text-slate-400"><?= htmlspecialchars(msk_num($live['batt_a'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['batt_a'] !== null && $live['batt_a'] !== '') ? ' A' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">DC / batt W (L6)</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['dc_power_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['dc_power_w'] !== null && $live['dc_power_w'] !== '') ? ' W' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Usable-SOC percent per hour from live Battery W (+ charge / - discharge; blank when Hold)">Charge / discharge speed</p>
                    <p class="font-mono font-semibold"><?php
                        if ($live['soc_rate_pct_per_h'] === null || $live['soc_rate_pct_per_h'] === '') {
                            echo '—';
                        } else {
                            $rate = (float)$live['soc_rate_pct_per_h'];
                            echo htmlspecialchars(($rate > 0 ? '+' : '') . msk_num($rate, 1), ENT_QUOTES, 'UTF-8') . ' %/h';
                        }
                    ?></p>
                    <p class="text-[10px] text-slate-400">usable span (<?= htmlspecialchars(msk_num($floorPct, 0), ENT_QUOTES, 'UTF-8') ?>→100%)</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Time until usable empty at max discharge <?= (int)$maxDisW ?> W">Endurance @ max discharge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(
                        ($live['endurance_hhmm'] !== null && $live['endurance_hhmm'] !== '')
                            ? (string)$live['endurance_hhmm']
                            : '—',
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?></p>
                    <p class="text-[10px] text-slate-400"><?= (int)$maxDisW ?> W · usable → floor</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Cycles</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['cycles']), ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Cell min / max</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['cell_min_v'], 3), ENT_QUOTES, 'UTF-8') ?> / <?= htmlspecialchars(msk_num($live['cell_max_v'], 3), ENT_QUOTES, 'UTF-8') ?> V</p>
                    <p class="text-[10px] text-slate-400">Δ <?= htmlspecialchars(msk_num($live['cell_delta_v'], 3), ENT_QUOTES, 'UTF-8') ?> V</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime charge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['total_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['total_chg_kwh'] !== null && $live['total_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">Modbus lifetime</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime discharge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['total_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['total_dis_kwh'] !== null && $live['total_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">Modbus lifetime</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Charge in that did not come back out and is not still usable above the 12% floor">Lifetime lost</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['roundtrip_lost_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['roundtrip_lost_kwh'] !== null && $live['roundtrip_lost_kwh'] !== '') ? ' kWh' : '' ?></p>
                    <p class="text-[10px] text-slate-400">chg − dis − usable</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500" title="Calculated: 100 x lifetime discharge / lifetime charge">Lifetime RTE</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['rte_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['rte_pct'] !== null && $live['rte_pct'] !== '') ? '%' : '' ?></p>
                    <p class="text-[10px] text-slate-400">calculated dis / chg</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Month charge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['monthly_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['monthly_chg_kwh'] !== null && $live['monthly_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Month discharge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['monthly_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['monthly_dis_kwh'] !== null && $live['monthly_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
            </div>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Power flows</h2>
            <p class="text-xs text-slate-500">House = solar + grid − battery (L6). Solar from latest logger reading (SMA/WebBox). Grid from P1 (import +, export −).</p>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                <div>
                    <p class="text-xs text-slate-500">Grid (P1)</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['p1_grid_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['p1_grid_w'] !== null && $live['p1_grid_w'] !== '') ? ' W' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Solar</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['solar_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['solar_w'] !== null && $live['solar_w'] !== '') ? ' W' : '' ?></p>
                    <?php if (!empty($live['solar_missing'])): ?>
                        <p class="text-[10px] text-slate-400">no recent reading</p>
                    <?php endif; ?>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Battery (L6)</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['ac_power_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['ac_power_w'] !== null && $live['ac_power_w'] !== '') ? ' W' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">House (derived)</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['house_w']), ENT_QUOTES, 'UTF-8') ?><?= ($live['house_w'] !== null && $live['house_w'] !== '') ? ' W' : '' ?></p>
                    <?php if (!empty($live['solar_missing']) && $live['house_w'] !== null && $live['house_w'] !== ''): ?>
                        <p class="text-[10px] text-amber-700">partial (solar treated as 0)</p>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-4 shadow-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Today</h2>
            <p class="text-xs text-slate-500">Local calendar <?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>. Marstek daily counters are device EMS totals (not app net-vs-PV split). Homepower rows are warehouse / 1-min integral.</p>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
                <div>
                    <p class="text-xs text-slate-500">Marstek daily charge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['daily_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['daily_chg_kwh'] !== null && $live['daily_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Marstek daily discharge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['daily_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['daily_dis_kwh'] !== null && $live['daily_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Homepower day charge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($whChg !== null ? $whChg : $rdChg, 3), ENT_QUOTES, 'UTF-8') ?><?= (($whChg !== null || $rdChg !== null) ? ' kWh' : '') ?></p>
                    <p class="text-[10px] text-slate-400"><?= $whChg !== null ? 'daily_history' : ($rdChg !== null ? 'readings integral' : '—') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Homepower day discharge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($whDis !== null ? $whDis : $rdDis, 3), ENT_QUOTES, 'UTF-8') ?><?= (($whDis !== null || $rdDis !== null) ? ' kWh' : '') ?></p>
                    <p class="text-[10px] text-slate-400"><?= $whDis !== null ? 'daily_history' : ($rdDis !== null ? 'readings integral' : '—') ?></p>
                </div>
            </div>
            <?php if ($whChg !== null && $rdChg !== null): ?>
                <p class="text-[10px] text-slate-400">Readings integral (in progress): charge <?= htmlspecialchars(msk_num($rdChg, 3), ENT_QUOTES, 'UTF-8') ?> kWh · discharge <?= htmlspecialchars(msk_num($rdDis, 3), ENT_QUOTES, 'UTF-8') ?> kWh</p>
            <?php endif; ?>
        </section>

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-2 shadow-sm text-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Config</h2>
            <p>IP: <span class="font-mono"><?= htmlspecialchars($ip, ENT_QUOTES, 'UTF-8') ?></span></p>
            <p>Unit ID: <span class="font-mono"><?= htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') ?></span></p>
            <?php if ($live['rs485_control'] !== null && $live['rs485_control'] !== ''): ?>
                <p>RS485 control raw: <span class="font-mono"><?= htmlspecialchars((string)$live['rs485_control'], ENT_QUOTES, 'UTF-8') ?></span></p>
            <?php endif; ?>
            <p class="text-xs text-slate-500">Register map: <code>marstek/registers.py</code>. Force-charge writes go through the poller (B2b/B5). Reload for status tiles; the 1 s graph has its own Refresh / Live. Change IP / unit ID under Settings.</p>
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
    if (!goalInput || !startBtn || !cancelBtn || !statusEl || !modal || !modalConfirm || !modalDismiss || !wMinusBtn || !wPlusBtn || !wLabel) {
        return;
    }

    var pollTimer = null;
    var liveSoc = null;
    var openIntent = null;
    /** True while intent_set_power AJAX is in flight. */
    var powerRequestInFlight = false;
    /** @type {null|function(): void} */
    var pendingConfirm = null;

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
     * In-page confirm (no window.confirm / alert).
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

    function updateActionButtons() {
        var goal = parseFloat(String(goalInput.value));
        var goalOk = Number.isFinite(goal) && goal >= goalMin && goal <= goalMax;
        var belowSoc = (liveSoc !== null && Number.isFinite(goal) && goal < liveSoc);
        var busy = !!(openIntent && (openIntent.status === 'pending' || openIntent.status === 'active' || openIntent.status === 'cancel_requested'));
        startBtn.disabled = !goalOk || belowSoc || busy || liveSoc === null;
        cancelBtn.disabled = !busy;
        goalInput.disabled = busy;
        // B5: W buttons stay usable while active (live re-apply); lock only during cancel / power AJAX.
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
            if (openIntent && openIntent.charge_w != null && Number.isFinite(Number(openIntent.charge_w))) {
                chargeW = clampChargeW(Number(openIntent.charge_w));
            }
            updateActionButtons();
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
        // Live intent: persist charge_w so poller re-applies (B5.3).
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

    function doCancel() {
        cancelBtn.disabled = true;
        postAction('intent_cancel')
            .then(function (data) {
                if (!data || !data.ok) {
                    setStatus((data && data.error) ? data.error : 'Cancel failed.', true);
                } else {
                    setStatus(data.message || 'Cancel requested.', false);
                }
                return refreshIntent();
            })
            .catch(function () {
                setStatus('Cancel request failed.', true);
                updateActionButtons();
            });
    }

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
            doCancel
        );
    });

    syncWLabel();
    pollTimer = setInterval(refreshIntent, 3000);
    refreshIntent();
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
    if (!details || !host) {
        return;
    }

    let windowSec = 120;
    let chart = null;
    let apexReady = false;
    let apexLoading = false;
    let fetchInflight = false;
    let openedOnce = false;
    let liveTimer = null;
    let liveStartedAt = 0;
    const LIVE_MS = 5000;
    const LIVE_MAX_MS = 10 * 60 * 1000;

    function setMsg(text, isErr) {
        if (!msg) {
            return;
        }
        msg.textContent = text || '';
        msg.className = 'text-xs ' + (isErr ? 'text-rose-600' : 'text-slate-500');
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

    function stopLive(reason) {
        if (liveTimer) {
            clearInterval(liveTimer);
            liveTimer = null;
        }
        liveStartedAt = 0;
        if (liveCb) {
            liveCb.checked = false;
        }
        if (liveHint) {
            liveHint.textContent = reason || '';
        }
    }

    function destroyChart() {
        if (chart) {
            try {
                chart.destroy();
            } catch (e) { /* ignore */ }
            chart = null;
        }
        host.innerHTML = '';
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

    function wattExtent(seriesList) {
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
            return { min: -1000, max: 1000 };
        }
        if (min === max) {
            if (min === 0) {
                return { min: -100, max: 100 };
            }
            const pad = Math.max(50, Math.abs(min) * 0.1);
            return { min: min - pad, max: max + pad };
        }
        const pad = Math.max(20, (max - min) * 0.08);
        let lo = min - pad;
        let hi = max + pad;
        if (min >= 0) {
            lo = 0;
        }
        if (max <= 0) {
            hi = 0;
        }
        return { min: Math.round(lo), max: Math.round(hi) };
    }

    function renderSeries(payload) {
        const batt = Array.isArray(payload.battery) ? payload.battery : [];
        const grid = Array.isArray(payload.grid) ? payload.grid : [];
        const soc = Array.isArray(payload.soc) ? payload.soc : [];
        if (!batt.length && !grid.length && !soc.length) {
            destroyChart();
            setMsg('No 1 s samples in this window.', false);
            return;
        }
        const series = [];
        const colors = [];
        const strokeW = [];
        // Grid first so import/export reads left of Battery in legend.
        if (grid.length) {
            series.push({ name: 'Grid', type: 'line', data: grid });
            colors.push(HP.grid);
            strokeW.push(2);
        }
        if (batt.length) {
            series.push({ name: 'Battery', type: 'line', data: batt });
            colors.push(HP.battery);
            strokeW.push(2);
        }
        if (soc.length) {
            series.push({ name: 'SOC', type: 'line', data: soc });
            colors.push(HP.soc);
            strokeW.push(2);
        }
        const powerNames = [];
        if (grid.length) powerNames.push('Grid');
        if (batt.length) powerNames.push('Battery');
        const domain = wattExtent([grid, batt]);
        const wattLabels = {
            formatter: function (v) {
                return (v === null || v === undefined || !Number.isFinite(Number(v))) ? '' : (Math.round(Number(v)) + ' W');
            },
            style: { fontSize: '10px', colors: '#94a3b8' }
        };
        const yaxes = [];
        for (let i = 0; i < powerNames.length; i++) {
            yaxes.push({
                seriesName: powerNames[i],
                min: domain.min,
                max: domain.max,
                forceNiceScale: false,
                show: i === 0,
                title: i === 0
                    ? { text: 'W', style: { color: '#64748b', fontSize: '11px' } }
                    : undefined,
                labels: i === 0 ? wattLabels : { show: false },
                axisBorder: { show: i === 0 },
                axisTicks: { show: i === 0 }
            });
        }
        if (soc.length) {
            yaxes.push({
                seriesName: 'SOC',
                opposite: true,
                min: 0,
                max: 100,
                tickAmount: 5,
                forceNiceScale: false,
                title: { text: 'SOC %', style: { color: HP.soc, fontSize: '11px' } },
                labels: {
                    formatter: function (v) {
                        return (v === null || v === undefined || !Number.isFinite(Number(v))) ? '' : (Number(v).toFixed(0) + '%');
                    },
                    style: { fontSize: '10px', colors: HP.soc }
                }
            });
        }
        const options = {
            series: series,
            chart: {
                type: 'line',
                height: 288,
                animations: { enabled: false },
                toolbar: { show: false },
                zoom: { enabled: false }
            },
            colors: colors,
            stroke: { curve: 'straight', width: strokeW },
            dataLabels: { enabled: false },
            legend: { show: true, position: 'top' },
            xaxis: {
                type: 'datetime',
                labels: { datetimeUTC: false, format: 'HH:mm:ss', style: { fontSize: '10px', colors: '#94a3b8' } }
            },
            yaxis: yaxes.length === 1 ? yaxes[0] : yaxes,
            grid: { borderColor: '#f1f5f9', strokeDashArray: 4 },
            tooltip: {
                shared: true,
                x: { format: 'HH:mm:ss' },
                y: {
                    formatter: function (val, opts) {
                        const name = opts && opts.w && opts.w.globals
                            ? opts.w.globals.seriesNames[opts.seriesIndex]
                            : '';
                        if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                            return '';
                        }
                        if (name === 'SOC') {
                            return Number(val).toFixed(1) + '%';
                        }
                        return Math.round(Number(val)) + ' W';
                    },
                    title: {
                        formatter: function (seriesName) {
                            if (seriesName === 'SOC') {
                                return 'State of Charge (%)';
                            }
                            if (seriesName === 'Grid') {
                                return 'Grid (P1 total)';
                            }
                            return seriesName;
                        }
                    }
                }
            },
            annotations: {
                yaxis: [{ y: 0, borderColor: '#94a3b8', borderWidth: 1 }]
            }
        };
        destroyChart();
        chart = new ApexCharts(host, options);
        chart.render().then(function () {
            setMsg(
                'Window ' + (windowSec / 60) + ' min · '
                + grid.length + ' Grid pts · '
                + batt.length + ' Battery pts · '
                + soc.length + ' SOC pts',
                false
            );
        });
    }

    function fetchChart() {
        if (fetchInflight) {
            return;
        }
        fetchInflight = true;
        setMsg('Loading…', false);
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
                loadApex(function () {
                    renderSeries(data);
                });
            })
            .catch(function () {
                fetchInflight = false;
                setMsg('Chart request failed', true);
            });
    }

    function startLive() {
        stopLive('');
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
            fetchChart();
        }, LIVE_MS);
        fetchChart();
    }

    details.addEventListener('toggle', function () {
        if (details.open) {
            if (!openedOnce) {
                openedOnce = true;
                paintWinButtons();
                fetchChart();
            } else if (!chart) {
                fetchChart();
            }
        } else {
            stopLive('Collapsed');
            destroyChart();
        }
    });

    document.querySelectorAll('.msk-win-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            windowSec = parseInt(btn.getAttribute('data-msk-win'), 10) || 120;
            paintWinButtons();
            if (details.open) {
                fetchChart();
            }
        });
    });

    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () {
            if (!details.open) {
                details.open = true;
            }
            fetchChart();
        });
    }

    if (liveCb) {
        liveCb.addEventListener('change', function () {
            if (liveCb.checked) {
                if (!details.open) {
                    details.open = true;
                }
                startLive();
            } else {
                stopLive('');
            }
        });
    }

    paintWinButtons();
})();
</script>
<?php endif; ?>
</body>
</html>
