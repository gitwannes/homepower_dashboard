<?php
# --- file: marstek/index.php ---
/**
 * B1c Marstek status page (/marstek): live pack/flows/today + link health.
 * Optional collapsed 1 s graph from marstek_raw (2/5/10 min; Refresh + Live).
 * B2b: Force-charge pane (goal SOC + Start/Cancel) behind Settings admin unlock.
 */
date_default_timezone_set('Europe/Brussels');
require_once dirname(__DIR__) . '/site_settings.php';

/** Same unlock window length as Settings (A20). */
const HP_MARSTEK_UNLOCK_SECONDS = 300;
const HP_FORCE_GOAL_SOC_MIN = 40.0;
const HP_FORCE_GOAL_SOC_MAX = 95.0;
const HP_FORCE_CHARGE_W = 2000;

/**
 * Ensure marstek_intent exists (poller also creates it).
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
            applied_at INTEGER
        )'
    );
}

/**
 * @return array<string, mixed>|null
 */
function msk_open_force_intent(PDO $pdo): ?array
{
    msk_ensure_intent_schema($pdo);
    $stmt = $pdo->query(
        "SELECT id, intent_type, target_soc_pct, status, created_at, applied_at
         FROM marstek_intent
         WHERE intent_type = 'force_charge'
           AND status IN ('pending', 'active', 'cancel_requested')
         ORDER BY id DESC LIMIT 1"
    );
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    if ($row === false || !is_array($row)) {
        return null;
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

// B2b AJAX: unlock check + force_charge intent start/cancel/status.
if (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $action = isset($_POST['action']) ? (string)$_POST['action'] : '';
    try {
        if ($action === 'unlock_check') {
            $password = isset($_POST['admin_password']) ? (string)$_POST['admin_password'] : '';
            echo json_encode(['ok' => hp_admin_ok($pdo, $password)]);
            exit;
        }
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
                'charge_w' => HP_FORCE_CHARGE_W,
                'goal_min' => HP_FORCE_GOAL_SOC_MIN,
                'goal_max' => HP_FORCE_GOAL_SOC_MAX,
                'intent' => $open,
            ]);
            exit;
        }
        if ($action === 'intent_start' || $action === 'intent_cancel') {
            $password = isset($_POST['admin_password']) ? (string)$_POST['admin_password'] : '';
            if (!hp_admin_ok($pdo, $password)) {
                echo json_encode(['ok' => false, 'error' => 'Admin password incorrect.']);
                exit;
            }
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
                "INSERT INTO marstek_intent (intent_type, target_soc_pct, status, created_at)
                 VALUES ('force_charge', ?, 'pending', ?)"
            );
            $ins->execute([$goal, time()]);
            echo json_encode([
                'ok' => true,
                'message' => 'Force-charge started (goal ' . $goal . '% @ ' . HP_FORCE_CHARGE_W . ' W).',
                'intent_id' => (int)$pdo->lastInsertId(),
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
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Force charge</h2>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="mskForceUnlockBtn" class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white text-xs font-semibold">Unlock</button>
                    <span id="mskForceUnlockCountdown" class="hidden text-xs font-semibold text-slate-600 tabular-nums" aria-live="polite"></span>
                </div>
            </div>
            <p class="text-xs text-slate-500">Grid-charge the pack at a fixed <strong><?= (int)HP_FORCE_CHARGE_W ?> W</strong> to a goal SOC, then return to Self Consumption. Same admin password as Settings. Poller applies the write; keep the Marstek watchdog Task enabled.</p>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-sm">
                    <span class="block text-xs text-slate-500 mb-1">Goal SOC (%)</span>
                    <input type="number" id="mskForceGoal" min="<?= (int)HP_FORCE_GOAL_SOC_MIN ?>" max="<?= (int)HP_FORCE_GOAL_SOC_MAX ?>" step="1" value="80" disabled
                           class="w-28 border border-slate-200 rounded-xl px-3 py-2 font-mono text-sm disabled:bg-slate-50 disabled:text-slate-400">
                </label>
                <button type="button" id="mskForceStartBtn" disabled class="px-4 py-2 rounded-xl bg-emerald-600 text-white text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed">Start charging</button>
                <button type="button" id="mskForceCancelBtn" disabled class="px-4 py-2 rounded-xl border border-slate-300 text-slate-700 text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed">Cancel</button>
            </div>
            <p id="mskForceStatus" class="text-sm text-slate-600">Locked. Unlock to start a force-charge.</p>
            <p class="text-[10px] text-slate-400">Goal <?= (int)HP_FORCE_GOAL_SOC_MIN ?>–<?= (int)HP_FORCE_GOAL_SOC_MAX ?>%. Start is disabled when goal is below live SOC. Cancel returns to Self Consumption.</p>
        </section>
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
                    <p class="text-xs text-slate-500">Cycles</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_int($live['cycles']), ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Cell min / max</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['cell_min_v'], 3), ENT_QUOTES, 'UTF-8') ?> / <?= htmlspecialchars(msk_num($live['cell_max_v'], 3), ENT_QUOTES, 'UTF-8') ?> V</p>
                    <p class="text-[10px] text-slate-400">Δ <?= htmlspecialchars(msk_num($live['cell_delta_v'], 3), ENT_QUOTES, 'UTF-8') ?> V</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime RTE</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['rte_pct'], 1), ENT_QUOTES, 'UTF-8') ?><?= ($live['rte_pct'] !== null && $live['rte_pct'] !== '') ? '%' : '' ?></p>
                    <p class="text-[10px] text-slate-400">dis / chg</p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime charge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['total_chg_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['total_chg_kwh'] !== null && $live['total_chg_kwh'] !== '') ? ' kWh' : '' ?></p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Lifetime discharge</p>
                    <p class="font-mono font-semibold"><?= htmlspecialchars(msk_num($live['total_dis_kwh'], 2), ENT_QUOTES, 'UTF-8') ?><?= ($live['total_dis_kwh'] !== null && $live['total_dis_kwh'] !== '') ? ' kWh' : '' ?></p>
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
            <p class="text-xs text-slate-500">Register map: <code>marstek/registers.py</code>. Force-charge writes go through the poller (B2b). Reload for status tiles; the 1 s graph has its own Refresh / Live. Change IP / unit ID under Settings.</p>
        </section>
    <?php endif; ?>
</main>
<?php if ($configured && $active): ?>
<script>
(function () {
    'use strict';
    var unlockSec = <?= (int)HP_MARSTEK_UNLOCK_SECONDS ?>;
    var goalMin = <?= json_encode(HP_FORCE_GOAL_SOC_MIN) ?>;
    var goalMax = <?= json_encode(HP_FORCE_GOAL_SOC_MAX) ?>;
    var unlockBtn = document.getElementById('mskForceUnlockBtn');
    var countdownEl = document.getElementById('mskForceUnlockCountdown');
    var goalInput = document.getElementById('mskForceGoal');
    var startBtn = document.getElementById('mskForceStartBtn');
    var cancelBtn = document.getElementById('mskForceCancelBtn');
    var statusEl = document.getElementById('mskForceStatus');
    if (!unlockBtn || !goalInput || !startBtn || !cancelBtn || !statusEl) {
        return;
    }

    var unlocked = false;
    var unlockPassword = '';
    var unlockUntil = 0;
    var unlockTimer = null;
    var unlockTick = null;
    var pollTimer = null;
    var liveSoc = null;
    var openIntent = null;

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
        if (unlockPassword) {
            body.append('admin_password', unlockPassword);
        }
        if (extra) {
            Object.keys(extra).forEach(function (k) {
                body.append(k, String(extra[k]));
            });
        }
        return fetch(window.location.pathname, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    function formatRemain(ms) {
        var s = Math.max(0, Math.ceil(ms / 1000));
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    function refreshCountdown() {
        if (!countdownEl) {
            return;
        }
        if (!unlocked || unlockUntil <= 0) {
            countdownEl.classList.add('hidden');
            countdownEl.textContent = '';
            return;
        }
        var left = unlockUntil - Date.now();
        if (left <= 0) {
            lockControls('Unlock expired.');
            return;
        }
        countdownEl.classList.remove('hidden');
        countdownEl.textContent = 'Unlocked ' + formatRemain(left);
    }

    function lockControls(msg) {
        unlocked = false;
        unlockPassword = '';
        unlockUntil = 0;
        if (unlockTimer) {
            clearTimeout(unlockTimer);
            unlockTimer = null;
        }
        if (unlockTick) {
            clearInterval(unlockTick);
            unlockTick = null;
        }
        goalInput.disabled = true;
        startBtn.disabled = true;
        cancelBtn.disabled = true;
        unlockBtn.textContent = 'Unlock';
        unlockBtn.disabled = false;
        refreshCountdown();
        if (msg) {
            setStatus(msg, false);
        }
    }

    function updateActionButtons() {
        var goal = parseFloat(String(goalInput.value));
        var goalOk = Number.isFinite(goal) && goal >= goalMin && goal <= goalMax;
        var belowSoc = (liveSoc !== null && Number.isFinite(goal) && goal < liveSoc);
        var busy = !!(openIntent && (openIntent.status === 'pending' || openIntent.status === 'active' || openIntent.status === 'cancel_requested'));
        startBtn.disabled = !unlocked || !goalOk || belowSoc || busy || liveSoc === null;
        cancelBtn.disabled = !unlocked || !busy;
        goalInput.disabled = !unlocked || busy;
        if (!unlocked) {
            return;
        }
        if (busy) {
            var st = String(openIntent.status || '');
            var tg = openIntent.target_soc_pct != null ? String(openIntent.target_soc_pct) : '?';
            setStatus('Force-charge ' + st + ' -> goal ' + tg + '% @ <?= (int)HP_FORCE_CHARGE_W ?> W. Live SOC: ' + (liveSoc !== null ? liveSoc.toFixed(1) + '%' : '—'), false);
        } else if (belowSoc) {
            setStatus('Goal is below live SOC (' + liveSoc.toFixed(1) + '%). Raise the goal or wait.', true);
        } else if (liveSoc === null) {
            setStatus('Waiting for live SOC from the poller…', false);
        } else {
            setStatus('Ready. Live SOC ' + liveSoc.toFixed(1) + '%. Start charges at <?= (int)HP_FORCE_CHARGE_W ?> W until goal.', false);
        }
    }

    function refreshIntent() {
        return postAction('intent_status').then(function (data) {
            if (!data || !data.ok) {
                return;
            }
            liveSoc = (data.soc_pct === null || data.soc_pct === undefined) ? null : Number(data.soc_pct);
            openIntent = data.intent || null;
            updateActionButtons();
        }).catch(function () {
            /* ignore transient */
        });
    }

    function startUnlockWindow(password) {
        unlocked = true;
        unlockPassword = password;
        unlockUntil = Date.now() + unlockSec * 1000;
        unlockBtn.textContent = 'Lock';
        if (unlockTimer) {
            clearTimeout(unlockTimer);
        }
        if (unlockTick) {
            clearInterval(unlockTick);
        }
        unlockTimer = setTimeout(function () {
            lockControls('Unlock expired.');
        }, unlockSec * 1000);
        unlockTick = setInterval(refreshCountdown, 500);
        refreshCountdown();
        updateActionButtons();
        refreshIntent();
    }

    unlockBtn.addEventListener('click', function () {
        if (unlocked) {
            lockControls('Locked.');
            return;
        }
        var password = window.prompt('Admin password (same as Settings)');
        if (password === null || password === '') {
            return;
        }
        unlockBtn.disabled = true;
        var body = new FormData();
        body.append('ajax', '1');
        body.append('action', 'unlock_check');
        body.append('admin_password', password);
        fetch(window.location.pathname, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                unlockBtn.disabled = false;
                if (!data || !data.ok) {
                    setStatus('Admin password incorrect.', true);
                    return;
                }
                startUnlockWindow(password);
            })
            .catch(function () {
                unlockBtn.disabled = false;
                setStatus('Unlock request failed.', true);
            });
    });

    goalInput.addEventListener('input', updateActionButtons);

    startBtn.addEventListener('click', function () {
        if (!unlocked || startBtn.disabled) {
            return;
        }
        startBtn.disabled = true;
        postAction('intent_start', { goal_soc: goalInput.value })
            .then(function (data) {
                if (!data || !data.ok) {
                    setStatus((data && data.error) ? data.error : 'Start failed.', true);
                    updateActionButtons();
                    return;
                }
                if (data.already_at_goal) {
                    setStatus(data.message || 'Already at goal.', false);
                } else {
                    setStatus(data.message || 'Started.', false);
                }
                return refreshIntent();
            })
            .catch(function () {
                setStatus('Start request failed.', true);
                updateActionButtons();
            });
    });

    cancelBtn.addEventListener('click', function () {
        if (!unlocked || cancelBtn.disabled) {
            return;
        }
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
    });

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
