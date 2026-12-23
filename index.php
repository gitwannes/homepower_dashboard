<?php
# --- file: index.php ---
date_default_timezone_set('Europe/Brussels');
require_once __DIR__ . '/site_settings.php';
require_once __DIR__ . '/live_chart.php';
require_once __DIR__ . '/gas_water.php';
require_once __DIR__ . '/wanos_bridge.php';
require_once __DIR__ . '/marstek/p1_drop.php';

$hp = hp_boot();
hp_require_ready($hp);
$dbFile = $hp['db'];
$hpSettings = $hp['settings'];
$hpStored = $hp['stored'];
$refreshRate = 60;
$openRawModal = isset($_GET['rawreadings']);

// A15: filled-but-inactive integrations -> homepage errors; P1 inactive empties the pulse chart.
$integrationLabels = hp_integration_labels();
$inactiveIntegrationErrors = [];
foreach (hp_integration_active_keys() as $intId => $_activeKey) {
    if (hp_integration_filled($hpSettings, $intId) && !hp_integration_active($hpSettings, $intId, $hpStored)) {
        $label = $integrationLabels[$intId] ?? $intId;
        $inactiveIntegrationErrors[] = $label . ' is configured but inactive. Open Settings, fix credentials if needed, and Save to re-probe.';
    }
}
$p1IntegrationActive = hp_integration_active($hpSettings, 'p1', $hpStored);
$smaIntegrationActive = hp_integration_active($hpSettings, 'sma', $hpStored);
$webboxIntegrationActive = hp_integration_active($hpSettings, 'sunnywebbox', $hpStored);
$marstekIntegrationActive = hp_integration_active($hpSettings, 'marstek', $hpStored);
$marstekIntegrationConfigured = hp_integration_filled($hpSettings, 'marstek');
$p1DropHeartbeat = __DIR__ . DIRECTORY_SEPARATOR . 'marstek' . DIRECTORY_SEPARATOR . 'poller.heartbeat';
$p1DropShowActive = hp_p1_drop_show_active(
    $hpSettings,
    $marstekIntegrationConfigured,
    $marstekIntegrationActive,
    $p1DropHeartbeat
);
$p1DropRec = hp_p1_drop_load($hpSettings);
$showLiveYield = $smaIntegrationActive || $webboxIntegrationActive;
$hpPalette = hp_chart_palette();

// Raw Meter Registers: optional built-in rows + flagged virtual meters (A21) + header timestamp (A28).
$rawShowImportT1 = hp_raw_show_optional($hpSettings, 'raw_show_import_t1');
$rawShowImportT2 = hp_raw_show_optional($hpSettings, 'raw_show_import_t2');
$rawShowExportT1 = hp_raw_show_optional($hpSettings, 'raw_show_export_t1');
$rawShowExportT2 = hp_raw_show_optional($hpSettings, 'raw_show_export_t2');
$rawShowSolarToday = hp_raw_show_optional($hpSettings, 'raw_show_solar_today');
$rawShowSolarLifetime = hp_raw_show_optional($hpSettings, 'raw_show_solar_lifetime');
$rawVirtualMeters = [];
try {
    $vmCtx = hp_vm_load_source_context($hp['pdo']);
    foreach (hp_vm_list_raw_registers($hp['pdo']) as $vmRow) {
        $rawVirtualMeters[] = hp_vm_evaluate($vmRow, $vmCtx);
    }
} catch (Throwable $e) {
    $rawVirtualMeters = [];
}

// W2: live WanOS values for Raw modal open (JSON).
if (isset($_GET['action']) && $_GET['action'] === 'wanos_live') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        hp_wanos_ensure_schema($hp['pdo']);
        $payload = hp_wanos_resolved_rows($hp['pdo'], $hpSettings, $hpStored);
        $power = hp_wanos_resolved_power_rows($hp['pdo'], $hpSettings, $hpStored);
        $rows = array_merge($payload['rows'] ?? [], $power['rows'] ?? []);
        $live = !empty($payload['live']) || !empty($power['live']);
        echo json_encode(['ok' => $live, 'rows' => $rows, 'error' => $payload['error'] ?? ($power['error'] ?? '')]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'rows' => [], 'error' => $e->getMessage()]);
    }
    exit;
}

// 1. Action Handler: Force Poll
// B99: the header "Poll now" moved to Settings (admin unlock). This GET stays only for the
// "Run Poller Now" button on the P1-unavailable card below (operator decision).
if (isset($_GET['action']) && $_GET['action'] === 'poll') {
    $poll = hp_run_logger_poll();
    if ($poll['code'] === -1) {
        die("Error: " . htmlspecialchars($poll['error']));
    }
    $returnCode = $poll['code'];
    $cmd = $poll['cmd'];
    $output = $poll['output'] === '' ? [] : explode("\n", $poll['output']);

    if ($returnCode === 0) {
        header("Location: index.php");
        exit;
    } else {
        echo "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Poller Error</title><script src='https://cdn.tailwindcss.com'></script></head><body class='bg-slate-50 p-6 flex items-center justify-center min-h-screen'><div class='max-w-xl w-full bg-white p-6 rounded-2xl shadow border border-slate-200'><h2 class='text-lg font-bold text-red-600 mb-2'>Poller Execution Failed (Exit Code: $returnCode)</h2><p class='text-xs text-slate-500 mb-3'>Command: <code class='bg-slate-100 px-1 py-0.5 rounded'>" . htmlspecialchars($cmd) . "</code></p><pre class='bg-slate-900 text-slate-200 p-4 rounded-xl text-xs font-mono overflow-x-auto whitespace-pre-wrap leading-relaxed'>" . htmlspecialchars(implode("\n", $output)) . "</pre><div class='mt-4 flex justify-end'><a href='index.php' class='px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold rounded-lg'>&larr; Back to Dashboard</a></div></div></body></html>";
        exit;
    }
}

// 2. CSV Streaming
if (isset($_GET['download']) && $_GET['download'] === 'logs') {
    if (!file_exists($dbFile) || !is_readable($dbFile)) {
        die('Database not found.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Content-Disposition: attachment; filename="system_logs_' . date('Ymd_His') . '.csv"');
    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        fputcsv($output, ['ID', 'First Seen', 'Last Seen', 'Status', 'Count', 'Message'], ';');
        $stmt = $pdo->query('SELECT id, first_seen, last_seen, status, count, message FROM system_logs ORDER BY id ASC');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [$row['id'], $row['first_seen'], $row['last_seen'], $row['status'], $row['count'], $row['message']], ';');
        }
    } catch (Exception $e) {
    }
    fclose($output);
    exit;
}

// Poller and database problems. Missing site config is handled by settings.php.
$fatalError = null;

// 4. Load Data from SQLite
$state = null;
$displayHistory = [];
$chartGrid = [];
$chartSolar = [];
$chartHome = [];
$chartBattery = [];
$chartSoc = [];
$liveBatterySoc = null;
$liveBatteryW = null;
// Deadband (W) for Charge / Discharge / Hold; poller writes hold_deadband_w, fallback matches registers.HOLD_DEADBAND_W.
$liveBatteryDeadbandW = 50;
$chartBalance = [
    'production' => [],
    'consumption' => [],
    'self_sufficient' => [],
    'grid' => [],
    'surplus' => [],
];
$chartPhases = ['l1' => [], 'l2' => [], 'l3' => []];
$hasPhaseChartData = false;
$chartGasRate = [];
$chartWaterRate = [];
$showGasPulse = false;
$showWaterPulse = false;
// A5b: fixed 2-hour live pulse (exploration lives on analytics).
$nowPulse = time();
$chartWindow = [
    'start' => $nowPulse - (2 * 3600),
    'end' => $nowPulse,
    'preset' => '2h',
    'custom' => false,
];
$chartView = hp_chart_view();
$logHistory = [];

if (!$fatalError) {
    if (file_exists($dbFile) && is_readable($dbFile)) {
        try {
            $pdo = new PDO("sqlite:" . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // Read latest snapshot
            $stmt = $pdo->query("SELECT updated_at, data_json FROM latest_state WHERE id = 1");
            $stateRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($stateRow) {
                $state = json_decode($stateRow['data_json'], true);
                $state['updated_at'] = $stateRow['updated_at'];
                if (!empty($state['fatal_error'])) {
                    $fatalError = $state['fatal_error'];
                }
            } else {
                $fatalError = "Waiting for initial poll from logger.py...";
            }

            if (!$fatalError) {
                $stmt = $pdo->query("SELECT timestamp, active_power, solar_power, import_t1, import_t2, export_t1, export_t2, gas, water FROM readings ORDER BY id DESC LIMIT 120");
                $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rawRows as $r) {
                    $sol = $r['solar_power'] ?? 0;
                    $displayHistory[] = [
                        date('d/m/Y H:i:s', strtotime($r['timestamp'])),
                        $r['active_power'],
                        $sol,
                        $r['import_t1'], $r['import_t2'], $r['export_t1'], $r['export_t2'], $r['gas'], $r['water']
                    ];
                }

                $chartRows = [];
                try {
                    $chartStmt = $pdo->prepare(
                        'SELECT timestamp, active_power, solar_power, power_l1_w, power_l2_w, power_l3_w,
                                battery_power_w, battery_soc_pct
                         FROM readings WHERE timestamp >= ? AND timestamp <= ? ORDER BY timestamp ASC'
                    );
                    $chartStmt->execute([
                        date('Y-m-d H:i:s', $chartWindow['start']),
                        date('Y-m-d H:i:s', $chartWindow['end']),
                    ]);
                    $chartRows = $chartStmt->fetchAll(PDO::FETCH_ASSOC);
                } catch (Throwable $e) {
                    try {
                        $chartStmt = $pdo->prepare(
                            'SELECT timestamp, active_power, solar_power, power_l1_w, power_l2_w, power_l3_w
                             FROM readings WHERE timestamp >= ? AND timestamp <= ? ORDER BY timestamp ASC'
                        );
                        $chartStmt->execute([
                            date('Y-m-d H:i:s', $chartWindow['start']),
                            date('Y-m-d H:i:s', $chartWindow['end']),
                        ]);
                        $chartRows = $chartStmt->fetchAll(PDO::FETCH_ASSOC);
                    } catch (Throwable $e2) {
                        $chartStmt = $pdo->prepare(
                            'SELECT timestamp, active_power, solar_power FROM readings
                             WHERE timestamp >= ? AND timestamp <= ? ORDER BY timestamp ASC'
                        );
                        $chartStmt->execute([
                            date('Y-m-d H:i:s', $chartWindow['start']),
                            date('Y-m-d H:i:s', $chartWindow['end']),
                        ]);
                        $chartRows = $chartStmt->fetchAll(PDO::FETCH_ASSOC);
                    }
                }
                $chartBuilt = hp_live_chart_series($chartRows);
                $chartHome = $chartBuilt['home'];
                $chartSolar = $chartBuilt['solar'];
                $chartGrid = $chartBuilt['grid'];
                $chartBatteryPack = hp_live_chart_battery_series($chartRows);
                $chartBattery = $chartBatteryPack['battery'];
                $chartSoc = $chartBatteryPack['soc'];
                if ($marstekIntegrationActive) {
                    $liveRaw = trim((string)($hpSettings['marstek_live_json'] ?? ''));
                    if ($liveRaw !== '') {
                        $liveObj = json_decode($liveRaw, true);
                        if (is_array($liveObj)) {
                            if (isset($liveObj['soc_pct']) && $liveObj['soc_pct'] !== null && $liveObj['soc_pct'] !== '') {
                                $liveBatterySoc = (float)$liveObj['soc_pct'];
                            }
                            // Single source of truth: deadband comes from the poller, not a hardcoded value.
                            if (isset($liveObj['hold_deadband_w']) && is_numeric($liveObj['hold_deadband_w'])) {
                                $liveBatteryDeadbandW = (int)$liveObj['hold_deadband_w'];
                            }
                            if (isset($liveObj['ac_power_w']) && $liveObj['ac_power_w'] !== null && $liveObj['ac_power_w'] !== '') {
                                $liveBatteryW = (int)$liveObj['ac_power_w'];
                            }
                        }
                    }
                }
                $chartBalance = hp_live_chart_balance_series($chartRows);
                $chartPhases = hp_live_chart_phases_series($chartRows);
                $hasPhaseChartData = hp_phases_series_has_data($chartPhases);
                if ($chartView === 'phases' && !$hasPhaseChartData) {
                    $chartView = 'exchange';
                }

                // A11: same 2 h window as Grid exchange - instant m3/h from 1-min counter deltas.
                $chartGasRate = gw_live_rate_series(
                    $pdo,
                    'gas',
                    (int)$chartWindow['start'],
                    (int)$chartWindow['end']
                );
                $chartWaterRate = gw_live_rate_series(
                    $pdo,
                    'water',
                    (int)$chartWindow['start'],
                    (int)$chartWindow['end']
                );
                $showGasPulse = false;
                foreach ($chartGasRate as $pt) {
                    if (isset($pt[1]) && $pt[1] !== null) {
                        $showGasPulse = true;
                        break;
                    }
                }
                // Water pulse only when live P1 lists water_meter (not old phantom water=0 rows).
                $showWaterPulse = false;
                if (gw_water_available($pdo)) {
                    foreach ($chartWaterRate as $pt) {
                        if (isset($pt[1]) && $pt[1] !== null) {
                            $showWaterPulse = true;
                            break;
                        }
                    }
                }

                $stmt = $pdo->query("SELECT id, first_seen, last_seen, status, count, message FROM system_logs ORDER BY id DESC LIMIT 50");
                $logHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

        } catch (Exception $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'no such table') !== false) {
                $fatalError = "Waiting for initial poll from logger.py...";
            } else {
                $fatalError = "Database error: " . $msg;
            }
        }
    } else {
        $fatalError = "Database file not found at " . htmlspecialchars($dbFile) . ". Run logger.py -poll to initialize.";
    }
}

// Helpers & Unpack state
$p1 = $state['p1_data'] ?? null;
$sma = $state['sma_data'] ?? null;
$webbox = $state['webbox_data'] ?? null;
$calc = $state['calculated'] ?? null;
$alerts = $state['alerts'] ?? [];
$hasSolar = !empty($state['has_solar']) && $showLiveYield;
$hasSma = !empty($state['has_sma']) && $smaIntegrationActive;
$hasWebbox = !empty($state['has_webbox']) && $webboxIntegrationActive;
$sensorbox = $webbox['sensorbox'] ?? null;

// W2: WanOS display rows (fetch on page load; modal open reuses same request).
$wanosResolved = ['live' => false, 'rows' => []];
try {
    hp_wanos_ensure_schema($hp['pdo']);
    $wanosResolved = hp_wanos_resolved_rows($hp['pdo'], $hpSettings, $hpStored);
} catch (Throwable $e) {
    $wanosResolved = ['live' => false, 'rows' => [], 'error' => $e->getMessage()];
}
$wanosRows = $wanosResolved['rows'] ?? [];
$wanosAmbient = null;
$wanosUtilityWaters = [];
$wanosRawWaters = [];
foreach ($wanosRows as $wr) {
    if (($wr['kind'] ?? '') === 'ambient' && !empty($wr['on_main'])) {
        $wanosAmbient = $wr;
    }
    if (strpos((string)($wr['kind'] ?? ''), 'water') === 0) {
        if (!empty($wr['on_main'])) {
            $wanosUtilityWaters[] = $wr;
        }
        if (!empty($wr['on_raw'])) {
            $wanosRawWaters[] = $wr;
        }
    }
}
$wanosPowerResolved = ['live' => false, 'rows' => []];
try {
    hp_wanos_ensure_power_schema($hp['pdo']);
    $wanosPowerResolved = hp_wanos_resolved_power_rows($hp['pdo'], $hpSettings, $hpStored);
} catch (Throwable $e) {
    $wanosPowerResolved = ['live' => false, 'rows' => [], 'error' => $e->getMessage()];
}
$wanosPowerRows = $wanosPowerResolved['rows'] ?? [];
$showSensorReadings = (!empty($sensorbox) && $hasWebbox) || $wanosAmbient !== null || count($wanosPowerRows) > 0;

// P1 inactive: keep the page shell but clear the live pulse (lock 8 / 15).
if (!$p1IntegrationActive) {
    $displayHistory = [];
    $chartGrid = [];
    $chartSolar = [];
    $chartHome = [];
    $chartBalance = [
        'production' => [],
        'consumption' => [],
        'self_sufficient' => [],
        'grid' => [],
        'surplus' => [],
    ];
    $chartPhases = ['l1' => [], 'l2' => [], 'l3' => []];
    $hasPhaseChartData = false;
}

// Dynamic Water & Gas presence check
$hasWater = false;
$rawWater = null;
$hasGas = false;
$rawGas = null;

if ($p1 && isset($p1['external']) && is_array($p1['external'])) {
    foreach ($p1['external'] as $ext) {
        if ($ext['type'] === 'gas_meter') {
            $hasGas = true;
            $rawGas = (float)$ext['value'];
        }
        if ($ext['type'] === 'water_meter') {
            $hasWater = true;
            $rawWater = (float)$ext['value'];
        }
    }
}

function num($val, $decimals = 2) {
    if (is_string($val)) $val = str_replace(',', '.', $val);
    return is_numeric($val) ? number_format((float)$val, $decimals, ',', '.') : '0,00';
}
function formatRawParts($val, $decimals = 3) {
    $str = number_format((float)$val, $decimals, ',', '.');
    if ($decimals > 0) {
        $parts = explode(',', $str);
        return ['int' => $parts[0], 'dec' => ',' . $parts[1]];
    }
    return ['int' => $str, 'dec' => ''];
}
function formatDsmrTime($ts) {
    if (!$ts) return "N/A";
    $ts_str = (string)$ts;
    if (strlen($ts_str) < 12) return $ts;
    return substr($ts_str, 4, 2) . '/' . substr($ts_str, 2, 2) . '/20' . substr($ts_str, 0, 2) . ' ' . substr($ts_str, 6, 2) . ':' . substr($ts_str, 8, 2);
}
/** Unix epoch -> local dd/mm/YYYY HH:MM (same shape as Gas Utility Meters subtext; seconds dropped 2026-12-09). */
function formatUnixLocal($unix) {
    if ($unix === null || $unix === '' || !is_numeric($unix)) {
        return 'N/A';
    }
    $i = (int)$unix;
    if ($i <= 0) {
        return 'N/A';
    }
    return date('d/m/Y H:i', $i);
}

// Badge Freshness
$p1Age = isset($state['updated_at']) ? (time() - strtotime($state['updated_at'])) : 9999;
$p1Status = ($p1Age <= 180) ? 'Online' : 'Offline';

$badgeClass = ($p1Status === 'Online') ? "bg-emerald-50 text-emerald-700 border-emerald-200" : "bg-rose-50 text-rose-700 border-rose-200";
$badgeDot = ($p1Status === 'Online') ? "bg-emerald-500" : "bg-rose-500";
$badgeText = ($state && isset($state['updated_at'])) ? "Last poll: " . date('H:i', strtotime($state['updated_at'])) : "Last poll: N/A";

// Presentation strings from settings (generic defaults when a title was left blank).
$siteTitle = trim($hpSettings['site_title']) !== '' ? $hpSettings['site_title'] : 'Energy Dashboard';
$siteTagline = trim($hpSettings['site_tagline']) !== '' ? $hpSettings['site_tagline'] : 'Home Energy Hub';
$pageTitle = trim($hpSettings['site_page_title']) !== '' ? $hpSettings['site_page_title'] : $siteTitle;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://cdn.jsdelivr.net/npm/apexcharts@3.54.1"></script>
    <script src="chart_yaxis.js?v=a31b"></script>
    <script src="chart_datetime.js?v=a33a"></script>
    <script src="chart_phases_series.js?v=a33b"></script>
    <style>
        body { background-color: #f8fafc; font-family: system-ui, -apple-system, sans-serif; }
        .card { @apply bg-white p-5 rounded-2xl shadow-sm border border-slate-100 flex flex-col; }
        .card-title { @apply text-slate-500 text-xs font-bold uppercase tracking-wider mb-4 flex items-center gap-2; }
        .table-scroll::-webkit-scrollbar { width: 8px; height: 8px; }
        .table-scroll::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 4px; }
        .table-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        .metric-switch {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px;
            border: 2px solid #0f172a;
            border-radius: 999px;
            background: #e2e8f0;
        }
        .metric-switch button {
            appearance: none;
            -webkit-appearance: none;
            margin: 0;
            border: 0;
            border-radius: 999px;
            padding: 6px 14px;
            font: 700 12px/1.2 system-ui, sans-serif;
            color: #334155;
            background: transparent;
            cursor: pointer;
        }
        .metric-switch button.metric-on {
            background: #0f172a;
            color: #ffffff;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.25);
        }
        .is-hidden { display: none !important; }
    </style>
</head>
<body class="p-4 md:p-8">

<?php if ($fatalError): ?>
    <!-- FATAL ERROR ONLY: Foundation Failure Screen -->
    <div class="flex items-center justify-center min-h-[85vh]">
        <div class="max-w-xl w-full bg-white p-8 rounded-3xl shadow-sm border border-slate-200 text-center space-y-4">
            <div class="w-14 h-14 bg-rose-50 text-rose-600 rounded-2xl flex items-center justify-center mx-auto">
                <i data-lucide="alert-octagon" class="w-8 h-8"></i>
            </div>
            <h2 class="text-xl font-bold text-slate-900">P1 System Unavailable</h2>
            <div class="text-sm text-slate-700 bg-rose-50/70 border border-rose-200 p-4 rounded-2xl font-mono text-left whitespace-pre-wrap"><?= htmlspecialchars($fatalError) ?></div>
            <p class="text-xs text-slate-400">P1 smart meter data is required to operate the energy dashboard.</p>

            <div class="pt-2 flex items-center justify-center gap-3 flex-wrap">
                <!-- Button to trigger logger.py -->
                <a href="index.php?action=poll" class="inline-flex items-center gap-2 px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold rounded-xl shadow-sm transition-all cursor-pointer">
                    <i data-lucide="play" class="w-3.5 h-3.5"></i> Run Poller Now (logger.py)
                </a>
                <!-- Button to reload page -->
                <a href="index.php" class="inline-flex items-center gap-2 px-5 py-2.5 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold rounded-xl transition-all cursor-pointer">
                    <i data-lucide="refresh-cw" class="w-3.5 h-3.5"></i> Reload Page
                </a>
            </div>
        </div>
    </div>
    <script>lucide.createIcons();</script>
</body>
</html>
<?php exit; endif; ?>

<!-- HEALTHY DASHBOARD -->
<div class="max-w-7xl mx-auto space-y-6">

    <!-- Header -->
    <header class="flex flex-col xl:flex-row xl:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl md:text-3xl font-extrabold text-slate-900 tracking-tight flex items-center gap-3">
                <i data-lucide="zap" class="w-8 h-8 text-indigo-600"></i>
                <?= htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') ?>
            </h1>
            <p class="text-slate-500 text-sm mt-0.5">
                <?= htmlspecialchars($siteTagline, ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <div class="flex items-center flex-wrap gap-3">
            <a href="analytics.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">
                <i data-lucide="line-chart" class="w-3.5 h-3.5 text-indigo-600"></i> Analytics
            </a>
            <a href="summary.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">
                <i data-lucide="calendar-range" class="w-3.5 h-3.5 text-emerald-600"></i> Summary
            </a>
            <a href="topn.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">
                <i data-lucide="trophy" class="w-3.5 h-3.5 text-amber-500"></i> Top-N
            </a>
            <?= hp_nav_weather() ?>
            <?= hp_nav_standby() ?>
            <?= hp_nav_battery() ?>
            <button type="button" onclick="openRawModal()" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all cursor-pointer">
                <i data-lucide="table-properties" class="w-3.5 h-3.5 text-blue-600"></i> Raw readings
            </button>
            <div class="flex items-center gap-2.5 bg-white border border-slate-200 px-3.5 py-1.5 rounded-full shadow-sm text-sm">
                <label class="relative inline-flex items-center cursor-pointer">
                    <input type="checkbox" id="autoRefreshToggle" class="sr-only peer" checked>
                    <div class="w-8 h-4 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-3 after:w-3 after:transition-all peer-checked:bg-blue-600"></div>
                </label>
                <span class="text-xs font-semibold text-slate-600 select-none">Auto-refresh</span>
                <span id="countdownBadge" class="inline-flex items-center justify-center min-w-[28px] px-1.5 py-0.5 rounded text-xs font-mono font-bold bg-blue-50 text-blue-600 border border-blue-200"><?= (int)$refreshRate ?>s</span>
            </div>

            <!-- Header Badge -->
            <div class="flex items-center gap-2 text-xs border px-3 py-1.5 rounded-full font-semibold shadow-sm cursor-help <?= $badgeClass ?>" title="Page loaded at <?= date('H:i') ?>">
                <span class="relative flex h-2.5 w-2.5">
                  <span class="animate-ping absolute inline-flex h-full w-full rounded-full <?= $badgeDot ?> opacity-75"></span>
                  <span class="relative inline-flex rounded-full h-2.5 w-2.5 <?= $badgeDot ?>"></span>
                </span>
                <?= $badgeText ?>
            </div>
        </div>
    </header>

    <!-- Top Alert Banners: inactive integrations (A15) + inverter auth warnings + B2i -->
    <?php if (!empty($inactiveIntegrationErrors) || !empty($alerts) || $p1DropShowActive): ?>
        <div class="space-y-2">
            <?php if ($p1DropShowActive): ?>
                <div class="bg-rose-50 border-l-4 border-rose-500 p-3.5 rounded-r-xl shadow-sm text-rose-800 flex items-center justify-between text-xs sm:text-sm font-semibold">
                    <div class="flex items-center gap-2.5">
                        <i data-lucide="alert-triangle" class="w-4 h-4 text-rose-600 flex-shrink-0"></i>
                        <span><?= htmlspecialchars(hp_p1_drop_active_text($p1DropRec)) ?></span>
                    </div>
                </div>
            <?php endif; ?>
            <?php foreach ($inactiveIntegrationErrors as $alt): ?>
                <div class="bg-rose-50 border-l-4 border-rose-500 p-3.5 rounded-r-xl shadow-sm text-rose-800 flex items-center justify-between text-xs sm:text-sm font-semibold">
                    <div class="flex items-center gap-2.5">
                        <i data-lucide="alert-triangle" class="w-4 h-4 text-rose-600 flex-shrink-0"></i>
                        <span><?= htmlspecialchars($alt) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php foreach ($alerts as $alt): ?>
                <div class="bg-rose-50 border-l-4 border-rose-500 p-3.5 rounded-r-xl shadow-sm text-rose-800 flex items-center justify-between text-xs sm:text-sm font-semibold">
                    <div class="flex items-center gap-2.5">
                        <i data-lucide="alert-triangle" class="w-4 h-4 text-rose-600 flex-shrink-0"></i>
                        <span><?= htmlspecialchars($alt) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($hasSolar): ?>
    <?php
        $isExporting = $p1['active_power_w'] < 0;
        $battState = hp_battery_power_state($liveBatteryW, $liveBatteryDeadbandW);
        $battHeroColor = $hpPalette['battery'];
        if ($battState === 'Discharge') {
            $battHeroColor = $hpPalette['grid']; // red accent when discharging
        } elseif ($battState === 'Hold') {
            $battHeroColor = '#64748b';
        }
        // B1c2: house = solar + grid - battery (L6). Prefer live battery W on the page.
        $homeDisplayW = (float)($calc['home_consumption_w'] ?? 0);
        if ($marstekIntegrationActive && $liveBatteryW !== null) {
            $homeDisplayW = max(0, (float)$calc['total_solar_w'] + (float)$p1['active_power_w'] - (float)$liveBatteryW);
        }
        $selfConsump = min((float)$calc['total_solar_w'], $homeDisplayW);
        $solarWHero = (float)$calc['total_solar_w'];
        $gridWHero = (float)$p1['active_power_w'];
        $battWHero = ($marstekIntegrationActive && $liveBatteryW !== null) ? (float)$liveBatteryW : null;
        $homeFeeds = hp_home_feed_shares_w($solarWHero, $gridWHero, $battWHero, $homeDisplayW);
        $solarDest = hp_solar_dest_shares_w($solarWHero, $homeDisplayW, $gridWHero, $battWHero);
        $homeBarHtml = '';
        if ($homeFeeds !== null) {
            $homeBarHtml = hp_hero_share_bar_html([
                ['label' => 'Solar', 'color' => $hpPalette['solar'], 'watts' => $homeFeeds['solar']],
                ['label' => 'Grid', 'color' => $hpPalette['grid'], 'watts' => $homeFeeds['grid']],
                ['label' => 'Battery', 'color' => $hpPalette['battery'], 'watts' => $homeFeeds['battery']],
            ], $homeDisplayW);
        }
        $solarBarHtml = '';
        if ($solarDest !== null) {
            $solarBarHtml = hp_hero_share_bar_html([
                ['label' => 'Home', 'color' => $hpPalette['home'], 'watts' => $solarDest['home']],
                ['label' => 'Battery', 'color' => $hpPalette['battery'], 'watts' => $solarDest['battery']],
                ['label' => 'Grid', 'color' => $hpPalette['surplus'], 'watts' => $solarDest['grid']],
            ], $solarWHero);
        }
        // Gutter ops between hero W numbers (md+). Hidden when cards stack.
        $heroOpClass = 'hidden md:flex items-center justify-center shrink-0 px-0.5 text-4xl lg:text-5xl font-black text-slate-300 select-none leading-none';
    ?>
    <!-- WITH SOLAR: Solar + Grid [- Battery] = Home (L6). Ops between cards on md+. -->
    <div class="flex flex-col md:flex-row md:items-stretch gap-4 md:gap-2" role="group" aria-label="Home = Solar + Grid<?= $marstekIntegrationActive ? ' - Battery' : '' ?>">
        <!-- 1. Solar Generation -->
        <div class="card justify-between flex-1 min-w-0" style="border-top:4px solid <?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>">
            <h2 class="card-title"><i data-lucide="sun" class="w-4 h-4" style="color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"></i> Solar Generation</h2>
            <div class="flex flex-col items-center justify-center py-4">
                <div class="text-5xl font-black tracking-tight" style="color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= num($calc['total_solar_w'], 0) ?> <span class="text-2xl font-normal text-slate-400">W</span>
                </div>
                <div class="mt-2 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold" style="background:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>1a;color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>">
                    <i data-lucide="sun" class="w-3.5 h-3.5"></i> Active Generation
                </div>
                <?= $solarBarHtml ?>
            </div>
            <div class="pt-3 border-t border-slate-100 text-xs text-slate-500">
                Today's Yield: <strong class="text-slate-800"><?= num($calc['today_solar_kwh'], 2) ?> kWh</strong>
            </div>
        </div>

        <div class="<?= htmlspecialchars($heroOpClass, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true">+</div>

        <!-- 2. Net Grid Flow (signed: term in Home = Solar + Grid - Battery) -->
        <div class="card justify-between flex-1 min-w-0" style="border-top:4px solid <?= htmlspecialchars($isExporting ? $hpPalette['surplus'] : $hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>">
            <h2 class="card-title"><i data-lucide="arrow-down-up" class="w-4 h-4" style="color:<?= htmlspecialchars($isExporting ? $hpPalette['surplus'] : $hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"></i> Net Grid Flow</h2>
            <div class="flex flex-col items-center justify-center py-4">
                <div class="text-5xl font-black tracking-tight" style="color:<?= htmlspecialchars($isExporting ? $hpPalette['surplus'] : $hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= num($p1['active_power_w'], 0) ?> <span class="text-2xl font-normal text-slate-400">W</span>
                </div>
                <div class="mt-2 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold" style="background:<?= htmlspecialchars($isExporting ? $hpPalette['surplus'] : $hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>1a;color:<?= htmlspecialchars($isExporting ? $hpPalette['surplus'] : $hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>">
                    <i data-lucide="<?= $isExporting ? 'arrow-down-left' : 'arrow-up-right' ?>" class="w-3.5 h-3.5"></i>
                    <?= $isExporting ? 'Injecting surplus' : 'Importing from grid' ?>
                </div>
            </div>
            <div class="pt-3 border-t border-slate-100 text-xs text-slate-500">
                Active Tariff: <strong class="text-slate-800"><?= $p1['active_tariff'] == 1 ? 'Peak' : 'Off-peak' ?></strong>
            </div>
        </div>

        <?php if ($marstekIntegrationActive): ?>
        <div class="<?= htmlspecialchars($heroOpClass, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true">&minus;</div>

        <!-- 3. Battery (L6) -->
        <div class="card justify-between flex-1 min-w-0" style="border-top:4px solid <?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>">
            <h2 class="card-title"><i data-lucide="battery-charging" class="w-4 h-4" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></i> Battery</h2>
            <div class="flex flex-col items-center justify-center py-4">
                <div class="text-5xl font-black tracking-tight" style="color:<?= htmlspecialchars($battHeroColor, ENT_QUOTES, 'UTF-8') ?>">
                    <?= $liveBatteryW !== null ? num($liveBatteryW, 0) : '—' ?>
                    <?php if ($liveBatteryW !== null): ?><span class="text-2xl font-normal text-slate-400">W</span><?php endif; ?>
                </div>
                <div class="mt-2 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold" title="Hold = Battery W between -<?= (int)$liveBatteryDeadbandW ?> and +<?= (int)$liveBatteryDeadbandW ?> W. This is a deadband, not sensor accuracy. Small swings around zero are shown as Hold so the state does not flicker." style="background:<?= htmlspecialchars($battHeroColor, ENT_QUOTES, 'UTF-8') ?>1a;color:<?= htmlspecialchars($battHeroColor, ENT_QUOTES, 'UTF-8') ?>">
                    <i data-lucide="activity" class="w-3.5 h-3.5"></i>
                    <?= htmlspecialchars($battState, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div class="pt-3 border-t border-slate-100 text-xs text-slate-500" title="State of Charge (%)">
                SOC: <strong class="text-slate-800"><?= $liveBatterySoc !== null ? hp_h(number_format($liveBatterySoc, 1)) . '%' : '—' ?></strong>
            </div>
            <p class="text-[10px] text-slate-400 mt-1 text-center">+ charge / - discharge (L6)</p>
        </div>
        <?php endif; ?>

        <div class="<?= htmlspecialchars($heroOpClass, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true">=</div>

        <!-- 4. Home Consumption (result) -->
        <div class="card justify-between flex-1 min-w-0" style="border-top:4px solid <?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>">
            <h2 class="card-title"><i data-lucide="home" class="w-4 h-4" style="color:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"></i> Home Consumption</h2>
            <div class="flex flex-col items-center justify-center py-4">
                <div class="text-5xl font-black tracking-tight" style="color:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= num($homeDisplayW, 0) ?> <span class="text-2xl font-normal text-slate-400">W</span>
                </div>
                <?= $homeBarHtml ?>
            </div>
            <div class="pt-3 border-t border-slate-100 text-xs text-slate-500">
                Direct self-consumption: <strong class="text-slate-800"><?= num($selfConsump, 0) ?> W</strong>
            </div>
        </div>
    </div>

    <!-- Row 2 (With Solar): Capacity & Phases -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div class="card border-t-4 border-t-amber-600 justify-between">
            <h2 class="card-title"><i data-lucide="shield-alert" class="w-4 h-4 text-amber-600"></i> Capacity Peak (Flanders)</h2>
            <div class="relative flex items-center justify-center -my-3">
                <div id="capacityGaugeChart" class="w-full"></div>
            </div>
            <!-- Capacity quarter fill, projection, headroom (official avg stays in the gauge). -->
            <div class="pt-2 space-y-2 border-t border-slate-100">
                <div>
                    <div class="flex justify-between text-[11px] text-slate-500 mb-1">
                        <span>Quarter <span id="capQuarterPct">0</span>%</span>
                        <span id="capQuarterLeft">15:00 left</span>
                    </div>
                    <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden" title="Clock-aligned Fluvius 15-minute quarter">
                        <div id="capQuarterBar" class="h-full bg-amber-500 rounded-full transition-all duration-300" style="width:0%"></div>
                    </div>
                </div>
                <div id="capProjectedRow" class="hidden">
                    <div class="flex justify-between text-[11px] text-slate-500">
                        <span title="If current grid import continues for the rest of this quarter">Projected quarter</span>
                        <span id="capProjectedW" class="font-mono font-semibold text-slate-800">—</span>
                    </div>
                </div>
                <div id="capHeadroomProjRow" class="hidden">
                    <div class="flex justify-between text-[11px] text-slate-500">
                        <span title="Monthly peak minus projected quarter (if instant import continues)">Headroom (projected)</span>
                        <span id="capHeadroomProj" class="font-mono font-semibold text-slate-800">—</span>
                    </div>
                </div>
                <div class="pt-2 border-t border-slate-100 text-[11px] text-slate-400 flex items-center gap-1 flex-wrap">
                    <i data-lucide="calendar" class="w-3.5 h-3.5 shrink-0"></i>
                    <span>Peak set on: <?= formatDsmrTime($p1['montly_power_peak_timestamp']) ?></span>
                </div>
            </div>
        </div>

        <div class="card border-t-4 border-t-indigo-400 justify-between md:col-span-2">
            <div>
                <div class="flex items-center justify-between mb-2">
                    <h2 class="card-title !mb-0"><i data-lucide="sliders" class="w-4 h-4 text-indigo-500"></i> Phase Load Balance</h2>
                    <span class="text-[10px] uppercase font-bold text-slate-400">Export ← | → Import</span>
                </div>
                <div class="space-y-3.5 mt-3">
                    <?php
                    $phases = [
                        ['id' => 'L1', 'w' => $p1['active_power_l1_w'], 'v' => $p1['active_voltage_l1_v'], 'a' => $p1['active_current_l1_a']],
                        ['id' => 'L2', 'w' => $p1['active_power_l2_w'], 'v' => $p1['active_voltage_l2_v'], 'a' => $p1['active_current_l2_a']],
                        ['id' => 'L3', 'w' => $p1['active_power_l3_w'], 'v' => $p1['active_voltage_l3_v'], 'a' => $p1['active_current_l3_a']],
                    ];
                    $maxPhaseW = max(3000, abs($phases[0]['w']), abs($phases[1]['w']), abs($phases[2]['w']));
                    foreach ($phases as $p):
                        $isNeg = $p['w'] < 0;
                        $pct = min(50, (abs($p['w']) / $maxPhaseW) * 50);
                    ?>
                    <div>
                        <div class="flex justify-between text-xs font-semibold mb-1">
                            <span class="text-slate-700"><?= $p['id'] ?> <span class="text-slate-400 font-normal">(<?= num($p['v'], 0) ?>V · <?= num($p['a'], 1) ?>A)</span></span>
                            <span class="<?= $isNeg ? 'text-emerald-600' : 'text-slate-900' ?>"><?= num($p['w'], 0) ?> W</span>
                        </div>
                        <div class="relative w-full h-3 bg-slate-100 rounded-full overflow-hidden flex">
                            <div class="absolute left-1/2 top-0 bottom-0 w-[2px] bg-slate-300 z-10 -ml-[1px]"></div>
                            <div class="w-1/2 h-full flex justify-end">
                                <?php if($isNeg): ?><div class="h-full bg-emerald-500 rounded-l-full transition-all" style="width: <?= $pct * 2 ?>%;"></div><?php endif; ?>
                            </div>
                            <div class="w-1/2 h-full flex justify-start">
                                <?php if(!$isNeg): ?><div class="h-full bg-blue-500 rounded-r-full transition-all" style="width: <?= $pct * 2 ?>%;"></div><?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <!-- Total Current on Left, Total Power aligned under Watts on Right -->
            <div class="pt-3 mt-3 border-t border-slate-100 flex justify-between items-center text-xs">
                <span class="text-slate-500">
                    Total Current: <strong class="text-slate-800 font-mono"><?= num($p1['active_current_a'], 2) ?> A</strong>
                </span>
                <span class="text-slate-500">
                    Total Power:
                    <strong class="font-mono text-sm <?= ($p1['active_power_w'] < 0) ? 'text-emerald-600' : 'text-slate-900' ?>">
                        <?= num($p1['active_power_w'], 0) ?> W
                    </strong>
                </span>
            </div>
        </div>
    </div>

    <?php else: ?>
    <!-- P1-ONLY SITE: Original Top Row -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
        <div class="card border-t-4 border-t-blue-500 justify-between">
            <h2 class="card-title"><i data-lucide="activity" class="w-4 h-4 text-blue-500"></i> Real-Time Load</h2>
            <div class="flex flex-col items-center justify-center py-4">
                <?php $isExporting = $p1['active_power_w'] < 0; ?>
                <div class="text-5xl font-black tracking-tight <?= $isExporting ? 'text-emerald-600' : 'text-blue-600' ?>">
                    <?= num(abs($p1['active_power_w']), 0) ?> <span class="text-2xl font-normal text-slate-400">W</span>
                </div>
                <div class="mt-2 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold <?= $isExporting ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700' ?>">
                    <i data-lucide="<?= $isExporting ? 'arrow-down-left' : 'arrow-up-right' ?>" class="w-3.5 h-3.5"></i>
                    <?= $isExporting ? 'Injecting surplus' : 'Importing from grid' ?>
                </div>
            </div>
            <div class="pt-3 border-t border-slate-100 grid grid-cols-2 gap-4 text-center">
                <div>
                    <span class="text-[11px] text-slate-400 font-bold uppercase">Current Tariff</span>
                    <p class="font-bold text-slate-800 mt-0.5"><?= $p1['active_tariff'] == 1 ? 'Peak' : 'Off-peak' ?></p>
                </div>
                <div>
                    <span class="text-[11px] text-slate-400 font-bold uppercase">Grid Voltage Avg</span>
                    <p class="font-bold text-slate-800 mt-0.5"><?= num(($p1['active_voltage_l1_v'] + $p1['active_voltage_l2_v'] + $p1['active_voltage_l3_v']) / 3, 1) ?> V</p>
                </div>
            </div>
        </div>

        <div class="card border-t-4 border-t-amber-600 justify-between">
            <h2 class="card-title"><i data-lucide="shield-alert" class="w-4 h-4 text-amber-600"></i> Capacity Peak (Flanders)</h2>
            <div class="relative flex items-center justify-center -my-3">
                <div id="capacityGaugeChart" class="w-full"></div>
            </div>
            <!-- Capacity quarter fill, projection, headroom (official avg stays in the gauge). -->
            <div class="pt-2 space-y-2 border-t border-slate-100">
                <div>
                    <div class="flex justify-between text-[11px] text-slate-500 mb-1">
                        <span>Quarter <span id="capQuarterPct">0</span>%</span>
                        <span id="capQuarterLeft">15:00 left</span>
                    </div>
                    <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden" title="Clock-aligned Fluvius 15-minute quarter">
                        <div id="capQuarterBar" class="h-full bg-amber-500 rounded-full transition-all duration-300" style="width:0%"></div>
                    </div>
                </div>
                <div id="capProjectedRow" class="hidden">
                    <div class="flex justify-between text-[11px] text-slate-500">
                        <span title="If current grid import continues for the rest of this quarter">Projected quarter</span>
                        <span id="capProjectedW" class="font-mono font-semibold text-slate-800">—</span>
                    </div>
                </div>
                <div id="capHeadroomProjRow" class="hidden">
                    <div class="flex justify-between text-[11px] text-slate-500">
                        <span title="Monthly peak minus projected quarter (if instant import continues)">Headroom (projected)</span>
                        <span id="capHeadroomProj" class="font-mono font-semibold text-slate-800">—</span>
                    </div>
                </div>
                <div class="pt-2 border-t border-slate-100 text-[11px] text-slate-400 flex items-center gap-1 flex-wrap">
                    <i data-lucide="calendar" class="w-3.5 h-3.5 shrink-0"></i>
                    <span>Peak set on: <?= formatDsmrTime($p1['montly_power_peak_timestamp']) ?></span>
                </div>
            </div>
        </div>

        <div class="card border-t-4 border-t-indigo-400 justify-between md:col-span-2 lg:col-span-1">
            <div>
                <div class="flex items-center justify-between mb-2">
                    <h2 class="card-title !mb-0"><i data-lucide="sliders" class="w-4 h-4 text-indigo-500"></i> Phase Load Balance</h2>
                    <span class="text-[10px] uppercase font-bold text-slate-400">Export ← | → Import</span>
                </div>
                <div class="space-y-3.5 mt-3">
                    <?php
                    $phases = [
                        ['id' => 'L1', 'w' => $p1['active_power_l1_w'], 'v' => $p1['active_voltage_l1_v'], 'a' => $p1['active_current_l1_a']],
                        ['id' => 'L2', 'w' => $p1['active_power_l2_w'], 'v' => $p1['active_voltage_l2_v'], 'a' => $p1['active_current_l2_a']],
                        ['id' => 'L3', 'w' => $p1['active_power_l3_w'], 'v' => $p1['active_voltage_l3_v'], 'a' => $p1['active_current_l3_a']],
                    ];
                    $maxPhaseW = max(3000, abs($phases[0]['w']), abs($phases[1]['w']), abs($phases[2]['w']));
                    foreach ($phases as $p):
                        $isNeg = $p['w'] < 0;
                        $pct = min(50, (abs($p['w']) / $maxPhaseW) * 50);
                    ?>
                    <div>
                        <div class="flex justify-between text-xs font-semibold mb-1">
                            <span class="text-slate-700"><?= $p['id'] ?> <span class="text-slate-400 font-normal">(<?= num($p['v'], 0) ?>V · <?= num($p['a'], 1) ?>A)</span></span>
                            <span class="<?= $isNeg ? 'text-emerald-600' : 'text-slate-900' ?>"><?= num($p['w'], 0) ?> W</span>
                        </div>
                        <div class="relative w-full h-3 bg-slate-100 rounded-full overflow-hidden flex">
                            <div class="absolute left-1/2 top-0 bottom-0 w-[2px] bg-slate-300 z-10 -ml-[1px]"></div>
                            <div class="w-1/2 h-full flex justify-end">
                                <?php if($isNeg): ?><div class="h-full bg-emerald-500 rounded-l-full transition-all" style="width: <?= $pct * 2 ?>%;"></div><?php endif; ?>
                            </div>
                            <div class="w-1/2 h-full flex justify-start">
                                <?php if(!$isNeg): ?><div class="h-full bg-blue-500 rounded-r-full transition-all" style="width: <?= $pct * 2 ?>%;"></div><?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <!-- Total Current on Left, Total Power aligned under Watts on Right -->
            <div class="pt-3 mt-3 border-t border-slate-100 flex justify-between items-center text-xs">
                <span class="text-slate-500">
                    Total Current: <strong class="text-slate-800 font-mono"><?= num($p1['active_current_a'], 2) ?> A</strong>
                </span>
                <span class="text-slate-500">
                    Total Power:
                    <strong class="font-mono text-sm <?= ($p1['active_power_w'] < 0) ? 'text-emerald-600' : 'text-slate-900' ?>">
                        <?= num($p1['active_power_w'], 0) ?> W
                    </strong>
                </span>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Grid Totals & Utility Meters Row -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">

        <!-- Grid Totals Card (Properly separated Import & Export blocks with independent totals) -->
        <div class="card border-t-4 border-t-purple-500 justify-between">
            <div>
                <h2 class="card-title"><i data-lucide="arrow-down-up" class="w-4 h-4 text-purple-500"></i> Grid Totals</h2>

                <!-- Import Block -->
                <div class="mb-4">
                    <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">Import (Consumption)</div>
                    <div class="flex justify-between items-center py-1 border-b border-slate-50 text-xs">
                        <span class="text-slate-600 font-medium">Peak</span>
                        <span class="font-bold text-slate-900"><?= num($p1['total_power_import_t1_kwh']) ?> <span class="text-[10px] text-slate-400 font-normal">kWh</span></span>
                    </div>
                    <div class="flex justify-between items-center py-1 border-b border-slate-50 text-xs">
                        <span class="text-slate-600 font-medium">Off peak</span>
                        <span class="font-bold text-slate-900"><?= num($p1['total_power_import_t2_kwh']) ?> <span class="text-[10px] text-slate-400 font-normal">kWh</span></span>
                    </div>
                    <div class="flex justify-between items-center py-1.5 text-xs bg-slate-50/70 px-2 rounded mt-1">
                        <span class="text-slate-700 font-bold">Total Import</span>
                        <span class="font-bold text-slate-900"><?= num($p1['total_power_import_kwh']) ?> <span class="text-[10px] text-slate-400 font-normal">kWh</span></span>
                    </div>
                </div>

                <!-- Export Block -->
                <div>
                    <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1.5">Export (Injection)</div>
                    <div class="flex justify-between items-center py-1 border-b border-slate-50 text-xs">
                        <span class="text-slate-600 font-medium">Peak</span>
                        <span class="font-bold text-emerald-600"><?= num($p1['total_power_export_t1_kwh']) ?> <span class="text-[10px] text-slate-400 font-normal">kWh</span></span>
                    </div>
                    <div class="flex justify-between items-center py-1 border-b border-slate-50 text-xs">
                        <span class="text-slate-600 font-medium">Off peak</span>
                        <span class="font-bold text-emerald-600"><?= num($p1['total_power_export_t2_kwh']) ?> <span class="text-[10px] text-slate-400 font-normal">kWh</span></span>
                    </div>
                    <div class="flex justify-between items-center py-1.5 text-xs bg-emerald-50/40 px-2 rounded mt-1">
                        <span class="text-emerald-700 font-bold">Total Export</span>
                        <span class="font-bold text-emerald-600"><?= num($p1['total_power_export_kwh']) ?> <span class="text-[10px] text-slate-400 font-normal">kWh</span></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-t-4 border-t-blue-400">
            <h2 class="card-title"><i data-lucide="pie-chart" class="w-4 h-4 text-blue-500"></i> Import Split</h2>
            <div id="importDonutChart" class="flex-grow flex items-center justify-center"></div>
            <div class="pt-3 border-t border-slate-100 grid grid-cols-2 text-center text-xs">
                <div class="border-r border-slate-100 pr-1">
                    <span class="text-slate-400">Peak</span>
                    <p class="font-bold text-slate-800 text-[11px]"><?= num($p1['total_power_import_t1_kwh'], 1) ?> kWh</p>
                </div>
                <div class="pl-1">
                    <span class="text-slate-400">Off peak</span>
                    <p class="font-bold text-slate-800 text-[11px]"><?= num($p1['total_power_import_t2_kwh'], 1) ?> kWh</p>
                </div>
            </div>
        </div>

        <div class="card border-t-4 border-t-emerald-400">
            <h2 class="card-title"><i data-lucide="pie-chart" class="w-4 h-4 text-emerald-500"></i> Export Split</h2>
            <div id="exportDonutChart" class="flex-grow flex items-center justify-center"></div>
            <div class="pt-3 border-t border-slate-100 grid grid-cols-2 text-center text-xs">
                <div class="border-r border-slate-100 pr-1">
                    <span class="text-slate-400">Peak</span>
                    <p class="font-bold text-emerald-600 text-[11px]"><?= num($p1['total_power_export_t1_kwh'], 1) ?> kWh</p>
                </div>
                <div class="pl-1">
                    <span class="text-slate-400">Off peak</span>
                    <p class="font-bold text-emerald-600 text-[11px]"><?= num($p1['total_power_export_t2_kwh'], 1) ?> kWh</p>
                </div>
            </div>
        </div>

        <div class="card border-t-4 border-t-cyan-500 justify-between">
            <h2 class="card-title"><i data-lucide="droplets" class="w-4 h-4 text-cyan-500"></i> Utility Meters</h2>
            <div class="space-y-3 flex-grow flex flex-col justify-center">
                <?php if (isset($p1['external']) && is_array($p1['external'])): ?>
                    <?php foreach ($p1['external'] as $ext): ?>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex items-center justify-between">
                            <div class="flex items-center gap-2.5">
                                <?php if($ext['type'] === 'gas_meter'): ?>
                                    <div class="w-8 h-8 rounded-lg bg-amber-100 text-amber-600 flex items-center justify-center"><i data-lucide="flame" class="w-4 h-4"></i></div>
                                    <div><div class="text-xs font-bold text-slate-800">Gas</div><div class="text-[9px] text-slate-400"><?= formatDsmrTime($ext['timestamp']) ?></div></div>
                                <?php elseif($ext['type'] === 'water_meter'): ?>
                                    <div class="w-8 h-8 rounded-lg bg-cyan-100 text-cyan-600 flex items-center justify-center"><i data-lucide="droplet" class="w-4 h-4"></i></div>
                                    <div><div class="text-xs font-bold text-slate-800">Water</div><div class="text-[9px] text-slate-400"><?= formatDsmrTime($ext['timestamp']) ?></div></div>
                                <?php endif; ?>
                            </div>
                            <div class="text-right">
                                <span class="font-extrabold text-sm text-slate-900"><?= num($ext['value'], 3) ?></span>
                                <span class="text-[10px] text-slate-400 font-medium ml-0.5"><?= htmlspecialchars($ext['unit']) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php foreach ($wanosUtilityWaters as $ww): ?>
                        <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex items-center justify-between">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-lg bg-cyan-100 text-cyan-600 flex items-center justify-center"><i data-lucide="droplet" class="w-4 h-4"></i></div>
                                <div>
                                    <div class="text-xs font-bold text-slate-800"><?= htmlspecialchars((string)$ww['display_name']) ?></div>
                                    <div class="text-[9px] text-slate-400"><?= htmlspecialchars(formatUnixLocal($ww['updated_unix'] ?? null)) ?></div>
                                </div>
                            </div>
                            <div class="text-right">
                                <span class="font-extrabold text-sm text-slate-900"><?= num($ww['value'], (($ww['unit'] ?? '') === 'L') ? 1 : 3) ?></span>
                                <span class="text-[10px] text-slate-400 font-medium ml-0.5"><?= htmlspecialchars((string)($ww['unit'] === 'm3' ? 'm³' : $ww['unit'])) ?></span>
                            </div>
                        </div>
                <?php endforeach; ?>
            </div>
            <div class="pt-3 border-t border-slate-100 text-[11px] text-slate-400 text-center"><?= count($wanosUtilityWaters) > 0 ? 'P1 MBus + WanOS' : 'External MBus telemetry' ?></div>
        </div>
    </div>

    <!-- History Chart -->
    <div class="card border-t-4 border-t-slate-800">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-2">
            <div>
                <h2 id="liveChartTitle" class="card-title !mb-0">
                    <i data-lucide="trending-up" class="w-4 h-4 text-slate-700"></i>
                    <span id="liveChartTitleText"><?php
                        if ($chartView === 'exchange') {
                            echo 'Grid exchange';
                        } elseif ($chartView === 'classic') {
                            echo $hasSolar ? 'Solar & Consumption Profile' : 'Power History';
                        } elseif ($chartView === 'phases') {
                            echo 'Phase power';
                        } else {
                            echo 'Energy Balance';
                        }
                    ?></span>
                </h2>
                <p id="liveChartBlurb" class="text-xs text-slate-400 mt-0.5">
                    <?php if ($chartView === 'phases'): ?>
                    Last 2 hours. Signed W per phase (L1/L2/L3). Gaps where phase samples are missing.
                    <?php elseif ($chartView === 'exchange'): ?>
                    Last 2 hours. Above 0 = from grid, below 0 = surplus to grid.
                    <?php else: ?>
                    Last 2 hours. Open Analytics for longer windows, pan, and mixed 1-min / 5-min history.
                    <?php endif; ?>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <div class="metric-switch" role="group" aria-label="Chart view">
                    <button type="button" id="view-exchange" class="<?= $chartView === 'exchange' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'exchange' ? 'true' : 'false' ?>" onclick="setLiveChartView('exchange')">Exchange</button>
                    <button type="button" id="view-balance" class="<?= $chartView === 'balance' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'balance' ? 'true' : 'false' ?>" onclick="setLiveChartView('balance')">Balance</button>
                    <button type="button" id="view-classic" class="<?= $chartView === 'classic' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'classic' ? 'true' : 'false' ?>" onclick="setLiveChartView('classic')">Classic</button>
                    <?php if ($hasPhaseChartData): ?>
                    <button type="button" id="view-phases" class="<?= $chartView === 'phases' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'phases' ? 'true' : 'false' ?>" onclick="setLiveChartView('phases')">Phases</button>
                    <?php endif; ?>
                </div>
                <a href="analytics.php<?= htmlspecialchars(hp_chart_view_query([], $chartView), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">
                    <i data-lucide="line-chart" class="w-3.5 h-3.5 text-indigo-600"></i> Analytics
                </a>
                <div id="liveChartLegendClassic" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'classic' ? '' : 'is-hidden' ?>">
                    <?php if ($hasSolar): ?>
                        <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"></span> Home Load (W)</span>
                        <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"></span> Solar Output (W)</span>
                    <?php else: ?>
                        <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"></span> Grid Import (> 0 W)</span>
                        <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"></span> Solar Export (< 0 W)</span>
                    <?php endif; ?>
                    <?php if ($marstekIntegrationActive): ?>
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></span> Battery</span>
                    <span class="inline-flex items-center gap-1.5 font-medium" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"></span> SOC</span>
                    <?php endif; ?>
                </div>
                <div id="liveChartLegendBalance" class="flex flex-wrap items-center gap-2 text-xs <?= $chartView === 'balance' ? '' : 'is-hidden' ?>">
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?>"></span> Self-sufficient</span>
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"></span> Grid</span>
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"></span> Surplus</span>
                    <span class="inline-flex items-center gap-1.5 text-slate-600 font-medium" title="Self-sufficient + Grid (tooltip)">
                        <span class="w-2.5 h-2.5 rounded-full inline-block" style="background:linear-gradient(90deg,<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?> 50%,<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?> 50%)"></span> Consumption
                    </span>
                    <span class="inline-flex items-center gap-1.5 text-slate-600 font-medium" title="Self-sufficient + Surplus (tooltip)">
                        <span class="w-2.5 h-2.5 rounded-full inline-block" style="background:linear-gradient(90deg,<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?> 50%,<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?> 50%)"></span> Production
                    </span>
                    <?php if ($marstekIntegrationActive): ?>
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></span> Battery</span>
                    <span class="inline-flex items-center gap-1.5 font-medium" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"></span> SOC</span>
                    <?php endif; ?>
                </div>
                <div id="liveChartLegendPhases" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'phases' ? '' : 'is-hidden' ?>">
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_sum'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="sum" checked> Grid total</label>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_l1'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="l1" checked> L1</label>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_l2'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="l2" checked> L2</label>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_l3'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="l3" checked> L3</label>
                    <?php if ($marstekIntegrationActive): ?>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="battery" checked> Battery</label>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="soc" checked> SOC</label>
                    <?php endif; ?>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="home"> Home</label>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="solar"> Solar</label>
                    <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" title="Net injection to grid (export W)" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="surplus"> Surplus</label>
                </div>
                <div id="liveChartLegendExchange" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'exchange' ? '' : 'is-hidden' ?>">
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"></span> Grid</span>
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"></span> Surplus</span>
                    <?php if ($marstekIntegrationActive): ?>
                    <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></span> Battery (+ charge / - discharge)</span>
                    <span class="inline-flex items-center gap-1.5 font-medium" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"></span> SOC</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php if ($marstekIntegrationActive): ?>
        <div class="mt-3 flex flex-wrap items-center gap-4 text-sm border-t border-slate-100 pt-3">
            <a href="marstek/" class="inline-flex items-center gap-1.5 font-semibold hover:underline" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>">
                <i data-lucide="battery-charging" class="w-4 h-4"></i> Marstek status
            </a>
            <span class="text-slate-600" title="State of Charge (%)">SOC
                <strong class="font-mono text-slate-900"><?= $liveBatterySoc !== null ? hp_h(number_format($liveBatterySoc, 1)) . '%' : '—' ?></strong>
            </span>
            <span class="text-slate-600">Battery
                <strong class="font-mono" style="color:<?= htmlspecialchars(($liveBatteryW !== null && $liveBatteryW < 0) ? $hpPalette['grid'] : $hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= $liveBatteryW !== null ? hp_h((string)$liveBatteryW) . ' W' : '—' ?>
                </strong>
                <span class="text-xs text-slate-400">(+ charge / - discharge)</span>
            </span>
        </div>
        <?php endif; ?>
        <div id="historyTimelineChart" class="w-full h-[280px]"></div>
    </div>

    <!-- W2: Sensor readings (SensorBox channels + optional WanOS ambient). WebBox devices table lives on Settings. -->
    <?php if ($showSensorReadings): ?>
    <?php
        $srRad = ($hasWebbox && !empty($sensorbox) && array_key_exists('radiation', $sensorbox));
        $srMod = ($hasWebbox && !empty($sensorbox) && array_key_exists('temp_module', $sensorbox));
        $srWind = ($hasWebbox && !empty($sensorbox) && array_key_exists('wind_speed', $sensorbox));
        $srAmb = ($wanosAmbient !== null);
        $srTileCount = ($srRad ? 1 : 0) + ($srMod ? 1 : 0) + ($srWind ? 1 : 0) + ($srAmb ? 1 : 0) + count($wanosPowerRows);
        $srCols = max(1, min(4, $srTileCount));
    ?>
    <?php if ($srTileCount > 0): ?>
    <div class="card border-t-4 border-t-cyan-500 justify-between">
        <div>
            <h2 class="card-title !mb-0 mb-3">
                <i data-lucide="cloud-sun" class="w-4 h-4 text-cyan-500"></i>
                Sensor readings
            </h2>
            <div class="grid gap-3 my-3" style="grid-template-columns: repeat(<?= (int)$srCols ?>, minmax(0, 1fr));">
                <?php if ($srRad): ?>
                <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex flex-col justify-between">
                    <span class="text-[10px] uppercase font-bold text-slate-400 flex items-center gap-1">
                        <i data-lucide="sun" class="w-3 h-3 text-amber-500"></i> Radiation
                    </span>
                    <div class="mt-2">
                        <span class="text-xl md:text-2xl font-black text-slate-900 font-mono"><?= num($sensorbox['radiation'] ?? 0, 0) ?></span>
                        <span class="text-[10px] text-slate-400 font-normal">W/m²</span>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($srMod): ?>
                <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex flex-col justify-between">
                    <span class="text-[10px] uppercase font-bold text-slate-400 flex items-center gap-1">
                        <i data-lucide="thermometer" class="w-3 h-3 text-rose-500"></i> Module
                    </span>
                    <div class="mt-2">
                        <span class="text-xl md:text-2xl font-black text-slate-900 font-mono"><?= num($sensorbox['temp_module'] ?? 0, 1) ?></span>
                        <span class="text-[10px] text-slate-400 font-normal">°C</span>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($srWind): ?>
                <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex flex-col justify-between">
                    <span class="text-[10px] uppercase font-bold text-slate-400 flex items-center gap-1">
                        <i data-lucide="wind" class="w-3 h-3 text-sky-500"></i> Wind
                    </span>
                    <div class="mt-2">
                        <span class="text-xl md:text-2xl font-black text-slate-900 font-mono"><?= num($sensorbox['wind_speed'] ?? 0, 1) ?></span>
                        <span class="text-[10px] text-slate-400 font-normal">m/s</span>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($srAmb): ?>
                <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex flex-col justify-between">
                    <span class="text-[10px] uppercase font-bold text-slate-400 flex items-center gap-1">
                        <i data-lucide="thermometer" class="w-3 h-3 text-indigo-500"></i> Ambient
                    </span>
                    <div class="mt-2">
                        <span class="text-xl md:text-2xl font-black text-slate-900 font-mono"><?= num($wanosAmbient['value'], 1) ?></span>
                        <span class="text-[10px] text-slate-400 font-normal">°C</span>
                    </div>
                    <div class="mt-1 text-[9px] text-slate-400"><?= htmlspecialchars(formatUnixLocal($wanosAmbient['updated_unix'] ?? null)) ?></div>
                </div>
                <?php endif; ?>
                <?php foreach ($wanosPowerRows as $pw): ?>
                <div class="bg-slate-50 p-3 rounded-xl border border-slate-100 flex flex-col justify-between">
                    <span class="text-[10px] uppercase font-bold text-slate-400"><?= htmlspecialchars((string)$pw['display_name']) ?></span>
                    <div class="mt-2">
                        <span class="text-xl md:text-2xl font-black text-slate-900 font-mono"><?= num($pw['value'], 0) ?></span>
                        <span class="text-[10px] text-slate-400 font-normal">W</span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($showGasPulse || $showWaterPulse): ?>
    <!-- A11: gas / water instant rate - same 2 h span as Grid exchange -->
    <div class="grid grid-cols-1 <?= ($showGasPulse && $showWaterPulse) ? 'lg:grid-cols-2' : '' ?> gap-6">
        <?php if ($showGasPulse): ?>
        <div class="card border-t-4 border-t-amber-500">
            <div class="flex items-center justify-between gap-2 mb-2">
                <div>
                    <h2 class="card-title !mb-0">
                        <i data-lucide="flame" class="w-4 h-4 text-amber-500"></i>
                        Gas rate
                    </h2>
                    <p class="text-xs text-slate-400 mt-0.5">Last 2 hours. Instantaneous m³/h from P1 1-min deltas.</p>
                </div>
                <a href="summary.php?metric=gas" class="text-xs font-semibold text-amber-700 hover:underline">Summary</a>
            </div>
            <div id="gasRateChart" class="w-full h-[220px]"></div>
        </div>
        <?php endif; ?>
        <?php if ($showWaterPulse): ?>
        <div class="card border-t-4 border-t-cyan-500">
            <div class="flex items-center justify-between gap-2 mb-2">
                <div>
                    <h2 class="card-title !mb-0">
                        <i data-lucide="droplet" class="w-4 h-4 text-cyan-500"></i>
                        Water rate
                    </h2>
                    <p class="text-xs text-slate-400 mt-0.5">Last 2 hours. Instantaneous m³/h from P1 1-min deltas.</p>
                </div>
                <a href="summary.php?metric=water" class="text-xs font-semibold text-cyan-700 hover:underline">Summary</a>
            </div>
            <div id="waterRateChart" class="w-full h-[220px]"></div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- System Info Footer -->
    <div class="card bg-slate-50/70 border-0 shadow-none !py-3">
        <div class="flex flex-wrap items-center gap-4 text-xs text-slate-500">
            <div class="flex items-center gap-6 flex-wrap">
                <span class="flex items-center gap-1.5">
                    <i data-lucide="wifi" class="w-3.5 h-3.5 text-slate-400"></i> P1 <strong><?= htmlspecialchars($p1['wifi_ssid']) ?></strong> (<?= htmlspecialchars($p1['wifi_strength']) ?>%)
                </span>

                <span class="flex items-center gap-1.5">
                    <i data-lucide="cpu" class="w-3.5 h-3.5 text-slate-400"></i>
                    P1: <strong><?= htmlspecialchars($p1['meter_model']) ?></strong>
                    <span class="text-[11px] <?= ($p1Status === 'Online') ? 'text-emerald-600 font-semibold' : 'text-rose-600 font-semibold' ?>">(<?= $p1Status ?>)</span>
                </span>

                <?php if ($hasSma): ?>
                <span class="flex items-center gap-1.5">
                    <i data-lucide="sun" class="w-3.5 h-3.5 text-amber-500"></i>
                    SMA: <strong><?= htmlspecialchars($sma['device_id'] ?? 'Inverter') ?></strong>
                    <span class="text-[11px] <?= ($sma['status'] === 'Online') ? 'text-emerald-600 font-semibold' : 'text-slate-400' ?>">(<?= htmlspecialchars($sma['status']) ?>)</span>
                </span>
                <?php endif; ?>

                <?php if ($hasWebbox): ?>
                <span class="flex items-center gap-1.5">
                    <i data-lucide="sun-medium" class="w-3.5 h-3.5 text-amber-500"></i>
                    WebBox: <strong><?= htmlspecialchars($webbox['name'] ?? 'Sunny WebBox') ?></strong>
                    <span class="text-[11px] <?= ($webbox['status'] === 'Online') ? 'text-emerald-600 font-semibold' : 'text-slate-400' ?>">(<?= htmlspecialchars($webbox['status']) ?>)</span>
                </span>
                <?php endif; ?>

                <button type="button" onclick="openLogsModal()" class="flex items-center gap-1.5 hover:text-blue-600 transition-colors cursor-pointer group text-left">
                    <i data-lucide="database" class="w-3.5 h-3.5 text-slate-400 group-hover:text-blue-600"></i>
                    <span>DB:</span>
                    <code class="text-[10px] bg-slate-200/60 group-hover:bg-blue-100 group-hover:text-blue-700 px-1.5 py-0.5 rounded font-mono transition-colors"><?= htmlspecialchars($dbFile) ?></code>
                </button>

                <!-- B99: Settings link moved here from the header nav (plain icon + text, like the DB button). -->
                <a href="settings.php" class="flex items-center gap-1.5 hover:text-blue-600 transition-colors group">
                    <i data-lucide="settings" class="w-3.5 h-3.5 text-slate-400 group-hover:text-blue-600"></i>
                    <span>Settings</span>
                </a>
            </div>
        </div>
    </div>
</div>

<!-- 1. Raw Readings Modal -->
<?php if ($p1): ?>
<div id="rawReadingsModal" class="<?= $openRawModal ? '' : 'hidden' ?> fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-xl w-full p-6 md:p-8 animate-in fade-in zoom-in-95 duration-150 flex flex-col max-h-[92vh]">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-4 border-b border-slate-100 mb-4 flex-shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center flex-shrink-0">
                    <i data-lucide="table-properties" class="w-5 h-5"></i>
                </div>
                <div>
                    <h3 class="text-xl font-bold text-slate-900">Raw Meter Registers</h3>
                    <p class="text-xs text-slate-400">Direct lifetime totals from digital meter & inverters</p>
                </div>
            </div>
            <div class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold bg-slate-50 text-slate-600 border border-slate-200 self-start sm:self-auto flex-shrink-0">
                <i data-lucide="clock" class="w-3.5 h-3.5 text-slate-400"></i>
                <span>Last poll: <?= date('d/m/Y H:i') ?></span>
            </div>
        </div>

        <div class="overflow-y-auto flex-grow table-scroll pr-1">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="text-xs uppercase tracking-wider text-slate-400 border-b border-slate-100">
                        <th class="pb-2 font-semibold">Register / Metric</th>
                        <th class="pb-2 text-right font-semibold">Value</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-sm">
                    <?php
                        $pImpTot = formatRawParts($p1['total_power_import_kwh'] ?? 0, 3);
                        $pPeak   = formatRawParts($p1['total_power_import_t1_kwh'] ?? 0, 3);
                        $pOff    = formatRawParts($p1['total_power_import_t2_kwh'] ?? 0, 3);

                        $pExpTot = formatRawParts($p1['total_power_export_kwh'] ?? 0, 3);
                        $pExpT1  = formatRawParts($p1['total_power_export_t1_kwh'] ?? 0, 3);
                        $pExpT2  = formatRawParts($p1['total_power_export_t2_kwh'] ?? 0, 3);

                        $pCap    = formatRawParts($p1['montly_power_peak_w'] ?? 0, 0);

                        if ($hasSolar) {
                            $pSolDay = formatRawParts($calc['today_solar_kwh'] ?? 0, 2);
                            $pSolTot = formatRawParts($calc['total_solar_kwh'] ?? 0, 1);
                        }
                        $pGas    = formatRawParts($rawGas, 3);
                        $pWater  = formatRawParts($rawWater, 3);
                    ?>

                    <!-- Section: Grid Import -->
                    <tr class="bg-slate-50/60">
                        <td colspan="2" class="py-1.5 px-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Grid Import (Afname)</td>
                    </tr>
                    <tr>
                        <td class="py-2.5 pl-2 text-slate-800 font-semibold">Total Import <span class="text-xs text-slate-400 font-normal">(1.8.0)</span></td>
                        <td class="py-2.5 text-right font-mono flex items-baseline justify-end">
                            <span class="text-2xl md:text-3xl font-bold text-slate-900"><?= $pImpTot['int'] ?></span>
                            <span class="text-2xl md:text-3xl font-bold text-slate-400"><?= $pImpTot['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                        </td>
                    </tr>
                    <?php if ($rawShowImportT1): ?>
                    <tr>
                        <td class="py-2 pl-4 text-slate-600 font-medium">Peak Import T1 <span class="text-xs text-slate-400 font-normal">(1.8.1)</span></td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="text-xl md:text-2xl font-bold text-slate-800"><?= $pPeak['int'] ?></span>
                            <span class="text-xl md:text-2xl font-bold text-slate-400"><?= $pPeak['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php if ($rawShowImportT2): ?>
                    <tr>
                        <td class="py-2 pl-4 text-slate-600 font-medium">Off-peak Import T2 <span class="text-xs text-slate-400 font-normal">(1.8.2)</span></td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="text-xl md:text-2xl font-bold text-slate-800"><?= $pOff['int'] ?></span>
                            <span class="text-xl md:text-2xl font-bold text-slate-400"><?= $pOff['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                        </td>
                    </tr>
                    <?php endif; ?>

                    <!-- Section: Grid Export -->
                    <tr class="bg-emerald-50/40">
                        <td colspan="2" class="py-1.5 px-2 text-[11px] font-bold uppercase tracking-wider text-emerald-800">Grid Export (Injectie)</td>
                    </tr>
                    <tr>
                        <td class="py-2.5 pl-2 text-slate-800 font-semibold">Total Export <span class="text-xs text-slate-400 font-normal">(2.8.0)</span></td>
                        <td class="py-2.5 text-right font-mono flex items-baseline justify-end">
                            <span class="text-2xl md:text-3xl font-bold text-emerald-700"><?= $pExpTot['int'] ?></span>
                            <span class="text-2xl md:text-3xl font-bold text-emerald-400"><?= $pExpTot['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                        </td>
                    </tr>
                    <?php if ($rawShowExportT1): ?>
                    <tr>
                        <td class="py-2 pl-4 text-slate-600 font-medium">Peak Export T1 <span class="text-xs text-slate-400 font-normal">(2.8.1)</span></td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="text-xl md:text-2xl font-bold text-emerald-600"><?= $pExpT1['int'] ?></span>
                            <span class="text-xl md:text-2xl font-bold text-emerald-400"><?= $pExpT1['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php if ($rawShowExportT2): ?>
                    <tr>
                        <td class="py-2 pl-4 text-slate-600 font-medium">Off-peak Export T2 <span class="text-xs text-slate-400 font-normal">(2.8.2)</span></td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="text-xl md:text-2xl font-bold text-emerald-600"><?= $pExpT2['int'] ?></span>
                            <span class="text-xl md:text-2xl font-bold text-emerald-400"><?= $pExpT2['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                        </td>
                    </tr>
                    <?php endif; ?>

                    <!-- Section: Peak Demand -->
                    <tr class="bg-slate-50/60">
                        <td colspan="2" class="py-1.5 px-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Capaciteitstarief</td>
                    </tr>
                    <tr>
                        <td class="py-2.5 pl-2 text-slate-800 font-semibold">Capacity Peak</td>
                        <td class="py-2.5 text-right font-mono flex items-baseline justify-end">
                            <span class="text-2xl md:text-3xl font-bold text-amber-600"><?= $pCap['int'] ?></span>
                            <span class="text-2xl md:text-3xl font-bold text-slate-400 invisible select-none">,000</span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">W</span>
                        </td>
                    </tr>

                    <?php if (count($rawVirtualMeters) > 0): ?>
                    <tr class="bg-indigo-50/40">
                        <td colspan="2" class="py-1.5 px-2 text-[11px] font-bold uppercase tracking-wider text-indigo-800">Virtual kWh meters</td>
                    </tr>
                    <?php foreach ($rawVirtualMeters as $vmRaw): ?>
                        <?php
                        $vmName = (string)($vmRaw['name'] ?? 'Virtual meter');
                        $vmV = $vmRaw['V'] ?? null;
                        $vmParts = ($vmV !== null && is_numeric($vmV))
                            ? formatRawParts((float)$vmV, 3)
                            : null;
                        ?>
                    <tr>
                        <td class="py-2.5 pl-2 text-slate-800 font-semibold"><?= htmlspecialchars($vmName) ?></td>
                        <td class="py-2.5 text-right font-mono flex items-baseline justify-end">
                            <?php if ($vmParts !== null): ?>
                            <span class="text-2xl md:text-3xl font-bold text-indigo-700"><?= $vmParts['int'] ?></span>
                            <span class="text-2xl md:text-3xl font-bold text-indigo-400"><?= $vmParts['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                            <?php else: ?>
                            <span class="text-sm text-slate-400">unavailable</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>

                    <!-- Section: Solar (if active and at least one solar row enabled) -->
                    <?php if ($hasSolar && ($rawShowSolarToday || $rawShowSolarLifetime)): ?>
                    <tr class="bg-amber-50/40">
                        <td colspan="2" class="py-1.5 px-2 text-[11px] font-bold uppercase tracking-wider text-amber-800">Solar Generation</td>
                    </tr>
                    <?php if ($rawShowSolarToday): ?>
                    <tr>
                        <td class="py-3.5 text-slate-700 font-medium text-base">Solar Generated Today</td>
                        <td class="py-3.5 text-right font-mono">
                            <div class="flex items-baseline justify-end">
                                <span class="text-2xl md:text-3xl font-bold text-emerald-600"><?= $pSolDay['int'] ?></span>
                                <span class="text-2xl md:text-3xl font-bold text-emerald-400"><?= $pSolDay['dec'] ?></span>
                                <span class="text-2xl md:text-3xl font-bold text-slate-400 invisible select-none">0</span>
                                <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php if ($rawShowSolarLifetime): ?>
                    <tr>
                        <td class="py-3.5 text-slate-700 font-medium text-base">Solar Lifetime Yield</td>
                        <td class="py-3.5 text-right font-mono">
                            <div class="flex items-baseline justify-end">
                                <span class="text-2xl md:text-3xl font-bold text-emerald-600"><?= $pSolTot['int'] ?></span>
                                <span class="text-2xl md:text-3xl font-bold text-emerald-400"><?= $pSolTot['dec'] ?></span>
                                <span class="text-2xl md:text-3xl font-bold text-slate-400 invisible select-none">00</span>
                                <span class="w-12 text-left pl-2 text-sm text-slate-400">kWh</span>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php endif; ?>

                    <!-- Section: Utilities -->
                    <tr class="bg-slate-50/60">
                        <td colspan="2" class="py-1.5 px-2 text-[11px] font-bold uppercase tracking-wider text-slate-500">Utilities</td>
                    </tr>
                    <tr>
                        <td class="py-2 pl-2 text-slate-700 font-medium">Natural Gas</td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="text-xl md:text-2xl font-bold text-slate-900"><?= $pGas['int'] ?></span>
                            <span class="text-xl md:text-2xl font-bold text-slate-400"><?= $pGas['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">m³</span>
                        </td>
                    </tr>
                    <?php if ($hasWater): ?>
                    <tr>
                        <td class="py-2 pl-2 text-slate-700 font-medium">Tap Water</td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="text-xl md:text-2xl font-bold text-slate-900"><?= $pWater['int'] ?></span>
                            <span class="text-xl md:text-2xl font-bold text-slate-400"><?= $pWater['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">m³</span>
                        </td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($wanosRawWaters as $ww): ?>
                    <?php
                        $wwParts = formatRawParts((float)$ww['value'], (($ww['unit'] ?? '') === 'L') ? 1 : 3);
                        $wwUnit = (($ww['unit'] ?? '') === 'm3') ? 'm³' : (string)($ww['unit'] ?? '');
                    ?>
                    <tr data-wanos-entity="<?= htmlspecialchars((string)$ww['entity_id']) ?>" data-wanos-unit="<?= htmlspecialchars((string)($ww['unit'] ?? '')) ?>">
                        <td class="py-2 pl-2 text-slate-700 font-medium"><?= htmlspecialchars((string)$ww['display_name']) ?></td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="js-wanos-int text-xl md:text-2xl font-bold text-slate-900"><?= $wwParts['int'] ?></span>
                            <span class="js-wanos-dec text-xl md:text-2xl font-bold text-slate-400"><?= $wwParts['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400"><?= htmlspecialchars($wwUnit) ?></span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php foreach ($wanosPowerRows as $pw): ?>
                    <?php $pwParts = formatRawParts((float)$pw['value'], 0); ?>
                    <tr data-wanos-entity="<?= htmlspecialchars((string)$pw['entity_id']) ?>" data-wanos-unit="W">
                        <td class="py-2 pl-2 text-slate-700 font-medium"><?= htmlspecialchars((string)$pw['display_name']) ?></td>
                        <td class="py-2 text-right font-mono flex items-baseline justify-end">
                            <span class="js-wanos-int text-xl md:text-2xl font-bold text-slate-900"><?= $pwParts['int'] ?></span>
                            <span class="js-wanos-dec text-xl md:text-2xl font-bold text-slate-400"><?= $pwParts['dec'] ?></span>
                            <span class="w-12 text-left pl-2 text-sm text-slate-400">W</span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="mt-4 pt-3 border-t border-slate-100 flex justify-end flex-shrink-0">
            <button type="button" onclick="closeRawModal()" class="w-full sm:w-auto px-8 py-2 bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm rounded-xl shadow-md transition-all cursor-pointer">OK</button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- 2. System Logs Modal -->
<div id="systemLogsModal" class="hidden fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-3xl shadow-2xl border border-slate-100 max-w-4xl w-full p-6 md:p-8 animate-in fade-in zoom-in-95 duration-150 flex flex-col max-h-[90vh]">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-slate-100 mb-4 flex-shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-600 flex items-center justify-center">
                    <i data-lucide="database" class="w-5 h-5"></i>
                </div>
                <div>
                    <h3 class="text-xl font-bold text-slate-900">System Logs & Event Streaks</h3>
                    <p class="text-xs text-slate-400">Showing last 50 entries from <code class="bg-slate-100 px-1 py-0.5 rounded text-[11px]"><?= htmlspecialchars(basename($dbFile)) ?></code></p>
                </div>
            </div>
            <a href="?download=logs" class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold bg-slate-800 hover:bg-slate-900 text-white shadow-sm transition-all flex-shrink-0">
                <i data-lucide="download" class="w-3.5 h-3.5"></i> Download Full Log (CSV)
            </a>
        </div>

        <div class="table-scroll overflow-x-auto overflow-y-auto flex-grow rounded-2xl border border-slate-100 bg-white">
            <table class="w-full text-left border-collapse whitespace-nowrap text-xs">
                <thead class="sticky top-0 bg-slate-50 border-b border-slate-200 z-10 uppercase tracking-wider text-[11px] text-slate-500">
                    <tr>
                        <th class="py-2.5 px-3 font-semibold">Status</th>
                        <th class="py-2.5 px-3 font-semibold text-center">Count</th>
                        <th class="py-2.5 px-3 font-semibold">First Seen</th>
                        <th class="py-2.5 px-3 font-semibold">Last Seen</th>
                        <th class="py-2.5 px-3 font-semibold">Message</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 font-mono text-slate-700">
                    <?php if (!empty($logHistory)): ?>
                        <?php foreach ($logHistory as $log): ?>
                            <?php $isSuccess = ($log['status'] === 'SUCCESS'); ?>
                            <tr class="hover:bg-slate-50 transition-colors">
                                <td class="py-2.5 px-3">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold tracking-wide <?= $isSuccess ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200' ?>">
                                        <?= htmlspecialchars($log['status']) ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-3 text-center font-bold text-slate-800">x<?= htmlspecialchars($log['count']) ?></td>
                                <td class="py-2.5 px-3 text-slate-500 font-sans"><?= htmlspecialchars($log['first_seen']) ?></td>
                                <td class="py-2.5 px-3 text-slate-500 font-sans"><?= htmlspecialchars($log['last_seen']) ?></td>
                                <td class="py-2.5 px-3 font-sans text-slate-900 font-medium"><?= htmlspecialchars($log['message']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="5" class="text-center py-8 text-slate-400 font-sans italic">No entries yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="mt-4 pt-4 border-t border-slate-100 flex justify-end flex-shrink-0">
            <button type="button" onclick="closeLogsModal()" class="w-full sm:w-auto px-8 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm rounded-xl shadow-md transition-all cursor-pointer">OK</button>
        </div>
    </div>
</div>

<script>
    lucide.createIcons();

    function openRawModal() {
        const modal = document.getElementById('rawReadingsModal');
        if (modal) modal.classList.remove('hidden');
        // W2: refresh WanOS rows once on open (no poll while open).
        fetch('index.php?action=wanos_live', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.ok || !data.rows) return;
                data.rows.forEach(function (row) {
                    if (!row.on_raw) return;
                    var tr = document.querySelector('tr[data-wanos-entity="' + row.entity_id + '"]');
                    if (!tr) return;
                    var decimals = (row.unit === 'L') ? 1 : ((row.unit === 'W') ? 0 : 3);
                    var n = Number(row.value);
                    if (!isFinite(n)) return;
                    var fixed = n.toFixed(decimals);
                    var parts = fixed.split('.');
                    var intEl = tr.querySelector('.js-wanos-int');
                    var decEl = tr.querySelector('.js-wanos-dec');
                    if (intEl) intEl.textContent = parts[0];
                    if (decEl) decEl.textContent = parts.length > 1 ? ('.' + parts[1]) : '';
                });
            })
            .catch(function () { /* keep page-load values */ });
    }
    function closeRawModal() {
        const modal = document.getElementById('rawReadingsModal');
        if (modal) modal.classList.add('hidden');
        if (window.location.search.includes('rawreadings')) window.location.href = window.location.pathname;
    }
    function openLogsModal() {
        const modal = document.getElementById('systemLogsModal');
        if (modal) modal.classList.remove('hidden');
    }
    function closeLogsModal() {
        const modal = document.getElementById('systemLogsModal');
        if (modal) modal.classList.add('hidden');
    }

    <?php if($p1): ?>
    // Capacity Peak: gauge = meter running avg; extras = quarter fill / projection / headroom.
    const currentAvgW = <?= (int)($p1['active_power_average_w'] ?? 0) ?>;
    const monthlyPeakW = <?= max(1, (int)($p1['montly_power_peak_w'] ?? 0)) ?>;
    const activePowerW = <?= (int)($p1['active_power_w'] ?? 0) ?>;
    const peakPercentage = Math.min(100, Math.round((currentAvgW / monthlyPeakW) * 100));
    const CAP_QUARTER_SEC = 900;
    const CAP_PROJ_MUTE_SEC = 60;

    /**
     * Seconds elapsed in the current clock-aligned 15-minute quarter (local wall clock).
     * @returns {{elapsed: number, remaining: number, pct: number}}
     */
    function capQuarterProgress() {
        const now = new Date();
        const secInDay = (now.getHours() * 3600) + (now.getMinutes() * 60) + now.getSeconds();
        const elapsed = secInDay % CAP_QUARTER_SEC;
        const remaining = CAP_QUARTER_SEC - elapsed;
        const pct = Math.min(100, Math.round((elapsed / CAP_QUARTER_SEC) * 100));
        return { elapsed: elapsed, remaining: remaining, pct: pct };
    }

    /**
     * @param {number} totalSec
     * @returns {string} m:ss
     */
    function capFmtMmSs(totalSec) {
        const s = Math.max(0, Math.floor(totalSec));
        const m = Math.floor(s / 60);
        const r = s % 60;
        return m + ':' + String(r).padStart(2, '0');
    }

    /**
     * @param {number} watts
     * @returns {string}
     */
    function capFmtW(watts) {
        return Math.round(watts) + ' W';
    }

    /**
     * Threat colour for headroom / projected values (>= 90% of monthly peak -> red).
     * @param {number} valueW
     * @returns {string}
     */
    function capThreatClass(valueW) {
        if (valueW >= monthlyPeakW * 0.9) return 'text-rose-600';
        if (valueW >= monthlyPeakW * 0.7) return 'text-amber-600';
        return 'text-slate-800';
    }

    /**
     * Refresh quarter bar, projected quarter (hidden first 60 s), and projected headroom.
     * Projection: (avg * elapsed + max(0, instant import) * remaining) / 900.
     */
    function updateCapacityExtras() {
        const q = capQuarterProgress();
        const pctEl = document.getElementById('capQuarterPct');
        const leftEl = document.getElementById('capQuarterLeft');
        const barEl = document.getElementById('capQuarterBar');
        const projRow = document.getElementById('capProjectedRow');
        const projWEl = document.getElementById('capProjectedW');
        const headProjRow = document.getElementById('capHeadroomProjRow');
        const headProjEl = document.getElementById('capHeadroomProj');
        if (!pctEl || !leftEl || !barEl) return;

        pctEl.textContent = String(q.pct);
        leftEl.textContent = capFmtMmSs(q.remaining) + ' left';
        barEl.style.width = q.pct + '%';

        const showProj = q.elapsed >= CAP_PROJ_MUTE_SEC;
        if (projRow) projRow.classList.toggle('hidden', !showProj);
        if (headProjRow) headProjRow.classList.toggle('hidden', !showProj);

        if (showProj && projWEl && headProjEl) {
            const importNow = Math.max(0, activePowerW);
            const projected = ((currentAvgW * q.elapsed) + (importNow * q.remaining)) / CAP_QUARTER_SEC;
            const headProj = monthlyPeakW - projected;
            projWEl.textContent = capFmtW(projected);
            projWEl.className = 'font-mono font-semibold ' + capThreatClass(projected);
            headProjEl.textContent = capFmtW(headProj);
            headProjEl.className = 'font-mono font-semibold ' + (headProj < 0 ? 'text-rose-600' : capThreatClass(projected));
        }
    }

    new ApexCharts(document.querySelector("#capacityGaugeChart"), {
        series: [peakPercentage],
        labels: ['Running 15-min Avg'],
        chart: { type: 'radialBar', height: 210, offsetTop: -10 },
        plotOptions: {
            radialBar: {
                startAngle: -120, endAngle: 120, hollow: { size: '65%' }, track: { background: '#f1f5f9', strokeWidth: '100%' },
                dataLabels: {
                    name: { show: true, color: '#64748b', fontSize: '11px', offsetY: -10 },
                    value: {
                        show: true, formatter: () => `${currentAvgW} W`, color: currentAvgW > (monthlyPeakW * 0.9) ? '#ef4444' : '#0f172a',
                        fontSize: '22px', fontWeight: 800, offsetY: -2
                    }
                }
            }
        },
        fill: { colors: [currentAvgW > (monthlyPeakW * 0.9) ? '#ef4444' : (currentAvgW > (monthlyPeakW * 0.7) ? '#f59e0b' : '#3b82f6')] },
        stroke: { lineCap: 'round' },
        subtitle: { text: `Monthly Peak: ${monthlyPeakW} W`, align: 'center', style: { fontSize: '12px', fontWeight: 'bold', color: '#94a3b8' } }
    }).render();

    updateCapacityExtras();
    setInterval(updateCapacityExtras, 1000);

    // Timeline chart. Straight segments so a null gap is not curved across.
    const hasSolar = <?= json_encode($hasSolar) ?>;
    const chartStartMs = <?= (int)$chartWindow['start'] * 1000 ?>;
    // A30: Y snap + arrows. Pulse window is fixed 2 h; mode switch must not refit.
    const liveYScale = typeof hpCreateYScaleState === 'function' ? hpCreateYScaleState() : { windowKey: null, fitted: null, offset: 0, beginPaint: function () { return true; }, setFitted: function (f) { this.fitted = f; }, nudge: function () { return false; } };
    const indexUtilYScales = {};
    const chartEndMs = <?= (int)$chartWindow['end'] * 1000 ?>;
    const minZoomMs = 15 * 60 * 1000;
    const maxZoomMs = 7 * 24 * 60 * 60 * 1000;
    let liveChartView = <?= json_encode($chartView) ?>;

    const classicHome = <?= json_encode($chartHome) ?>;
    const classicSolar = <?= json_encode($chartSolar) ?>;
    const classicGrid = <?= json_encode($chartGrid) ?>;
    const batteryPowerSeries = <?= json_encode($chartBattery) ?>;
    const batterySocSeries = <?= json_encode($chartSoc) ?>;
    const hasBatteryChart = <?= $marstekIntegrationActive ? 'true' : 'false' ?>;
    const HP = <?= json_encode($hpPalette, JSON_UNESCAPED_SLASHES) ?>;
    const balanceData = {
        production: <?= json_encode($chartBalance['production']) ?>,
        consumption: <?= json_encode($chartBalance['consumption']) ?>,
        self_sufficient: <?= json_encode($chartBalance['self_sufficient']) ?>,
        grid: <?= json_encode($chartBalance['grid']) ?>,
        surplus: <?= json_encode($chartBalance['surplus']) ?>
    };
    const phasesData = {
        l1: <?= json_encode($chartPhases['l1']) ?>,
        l2: <?= json_encode($chartPhases['l2']) ?>,
        l3: <?= json_encode($chartPhases['l3']) ?>
    };
    const hasPhaseChartData = <?= $hasPhaseChartData ? 'true' : 'false' ?>;
    // A31: Phases series visibility (localStorage + checkbox legend).
    const phasesSeriesStorageKey = 'hp.phases.series.index';
    let phasesSeriesPrefs = typeof hpLoadPhasesSeriesPrefs === 'function'
        ? hpLoadPhasesSeriesPrefs(phasesSeriesStorageKey)
        : { sum: true, l1: true, l2: true, l3: true, battery: true, soc: true, home: false, solar: false, surplus: false };

    function classicChartConfig() {
        // Area + gradient: line + opacity 0 stayed blank after Balance stacked area.
        if (hasSolar) {
            return {
                series: [
                    { name: 'Home Consumption', data: classicHome },
                    { name: 'Solar Output', data: classicSolar }
                ],
                colors: [HP.home, HP.solar],
                stroke: { curve: 'straight', width: 2 },
                fill: {
                    type: 'gradient',
                    gradient: { shadeIntensity: 1, opacityFrom: 0.45, opacityTo: 0.05, stops: [0, 90, 100] }
                },
                annotations: {},
                stacked: false,
                chartType: 'area',
                yMin: 0
            };
        }
        return {
            series: [
                { name: 'Net Grid Power', data: classicGrid }
            ],
            colors: [HP.grid],
            stroke: { curve: 'straight', width: 2 },
            fill: {
                type: 'gradient',
                gradient: { shadeIntensity: 1, opacityFrom: 0.45, opacityTo: 0.05, stops: [0, 90, 100] }
            },
            annotations: {
                yaxis: [{
                    y: 0,
                    borderColor: HP.surplus,
                    borderWidth: 1.5,
                    label: {
                        borderColor: HP.surplus,
                        style: { color: '#fff', background: HP.surplus, fontSize: '10px' },
                        text: '0 W (Grid Neutral)'
                    }
                }]
            },
            stacked: false,
            chartType: 'area',
            yMin: undefined
        };
    }

    /** Apex stacked areas go blank on null y - coerce to 0. */
    function stackSafeXy(points) {
        if (!Array.isArray(points)) return [];
        const out = [];
        for (let i = 0; i < points.length; i++) {
            const p = points[i];
            if (!p || p.x === null || p.x === undefined) continue;
            const y = (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y)))
                ? 0
                : Number(p.y);
            out.push({ x: p.x, y: y });
        }
        return out;
    }

    function balanceChartConfig() {
        // Three band thicknesses with Apex stacked:true (no fake cumulative tops).
        const self = stackSafeXy(balanceData.self_sufficient);
        const grid = stackSafeXy(balanceData.grid);
        const surplus = stackSafeXy(balanceData.surplus);
        return {
            series: [
                { name: 'Self-sufficient', data: self },
                { name: 'Grid', data: grid },
                { name: 'Surplus', data: surplus }
            ],
            colors: [HP.self, HP.grid, HP.surplus],
            // HW-like silk edges on stacked bands (Classic stays straight).
            stroke: { curve: 'smooth', width: 0 },
            fill: { type: 'solid', opacity: 0.75 },
            annotations: {},
            stacked: true,
            chartType: 'area',
            yMin: 0,
            tipBands: { self: self, grid: grid, surplus: surplus }
        };
    }

    /**
     * Split signed net into Grid (>=0) and Surplus (<=0) for bipolar area fill.
     * Omit nulls: Apex area often blanks when bipolar series contain gap markers.
     */
    function splitSignedNet(points) {
        const grid = [];
        const surplus = [];
        if (!Array.isArray(points)) {
            return { grid: grid, surplus: surplus };
        }
        for (let i = 0; i < points.length; i++) {
            const p = points[i];
            if (!p || p.x === null || p.x === undefined) {
                continue;
            }
            if (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y))) {
                continue;
            }
            const y = Number(p.y);
            grid.push({ x: p.x, y: y > 0 ? y : 0 });
            surplus.push({ x: p.x, y: y < 0 ? y : 0 });
        }
        return { grid: grid, surplus: surplus };
    }

    function chartQueryTime(ms) {
        const d = new Date(ms);
        const p = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
            + 'T' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
    }

    function syncLiveViewUrl() {
        const url = new URL(window.location.href);
        url.searchParams.delete('range');
        url.searchParams.delete('from');
        url.searchParams.delete('to');
        if (liveChartView === 'classic' || liveChartView === 'balance' || liveChartView === 'phases') {
            url.searchParams.set('view', liveChartView);
        } else {
            url.searchParams.delete('view');
        }
        window.history.replaceState({}, '', url.pathname + url.search);
    }

    function exchangeChartConfig() {
        const split = splitSignedNet(classicGrid);
        return {
            series: [
                { name: 'Grid', data: split.grid },
                { name: 'Surplus', data: split.surplus }
            ],
            colors: [HP.grid, HP.surplus],
            stroke: { curve: 'smooth', width: 0 },
            fill: { type: 'solid', opacity: 0.55 },
            annotations: {
                yaxis: [{ y: 0, borderColor: '#94a3b8', borderWidth: 1 }]
            },
            stacked: false,
            chartType: 'area',
            yMin: undefined,
            autoScaleYaxis: true
        };
    }

    /**
     * B1d: append Battery (L6) + SOC (% opposite) to every live pulse view.
     * Mixed charts need chart.type 'line' + per-series types (same as analytics).
     *
     * @param {object} options
     * @returns {object}
     */
    /**
     * @param {object} options
     * @param {{battery?: boolean, soc?: boolean}|null|undefined} flags When set, gate Battery/SOC (A31 Phases).
     * @returns {object}
     */
    function appendLiveBatterySoc(options, flags) {
        if (!options || !hasBatteryChart) {
            return options;
        }
        const wantBatt = !flags || flags.battery !== false;
        const wantSoc = !flags || flags.soc !== false;
        if (!wantBatt && !wantSoc) {
            return options;
        }
        const battPts = wantBatt ? finiteXy(batteryPowerSeries) : [];
        const socPts = wantSoc ? finiteXy(batterySocSeries) : [];
        if (!battPts.length && !socPts.length) {
            return options;
        }
        if (!Array.isArray(options.series)) {
            options.series = [];
        }
        if (!Array.isArray(options.colors)) {
            options.colors = [];
        }
        const n0 = options.series.length;
        const strokeW = [];
        const fillOp = [];
        const wasArea = !!(options.chart && options.chart.type === 'area')
            || options.chartType === 'area';
        const wasStacked = !!(options.chart && options.chart.stacked) || !!options.stacked;
        if (!options.chart) {
            options.chart = {};
        }
        // Apex mixed: base type must be line; bands keep type area.
        options.chart.type = 'line';
        options.chartType = 'line';
        const prevStroke = (options.stroke && options.stroke.width);
        const prevFill = (options.fill && options.fill.opacity);
        for (let i = 0; i < n0; i++) {
            const s = options.series[i];
            if (s) {
                delete s.yaxisIndex;
                if (!s.type) {
                    if (wasArea || s.name === 'Sum' || s.name === 'Grid total' || s.name === 'Self-sufficient'
                        || s.name === 'Grid' || s.name === 'Surplus') {
                        s.type = 'area';
                    } else {
                        s.type = 'line';
                    }
                }
            }
            const band = !!(s && s.type === 'area');
            if (Array.isArray(prevStroke)) {
                strokeW.push(prevStroke[i] !== undefined ? prevStroke[i] : (band ? 0 : 2));
            } else if (typeof prevStroke === 'number') {
                strokeW.push(band ? prevStroke : (prevStroke > 0 ? prevStroke : 2));
            } else {
                strokeW.push(band ? 0 : 2);
            }
            if (Array.isArray(prevFill)) {
                fillOp.push(prevFill[i] !== undefined ? prevFill[i] : (band ? (wasStacked ? 0.75 : 0.55) : 1));
            } else if (typeof prevFill === 'number') {
                fillOp.push(band ? prevFill : 0);
            } else {
                fillOp.push(band ? (wasStacked ? 0.75 : 0.55) : 1);
            }
        }
        // Stroke-only area (fill 0) draws a continuous line; type:line often marker-only
        // beside area bands in Apex mixed charts. Separate stack group for Balance.
        if (wasStacked) {
            for (let i = 0; i < n0; i++) {
                const s = options.series[i];
                if (s && !s.group) {
                    s.group = 'hp_balance';
                }
            }
        }
        if (battPts.length) {
            options.series.push({
                name: 'Battery',
                type: 'area',
                group: 'hp_overlay',
                data: battPts
            });
            options.colors.push(HP.battery);
            strokeW.push(2);
            // Tiny fill: opacity 0 can make Apex drop the whole area path (no stroke).
            fillOp.push(0.06);
        }
        if (socPts.length) {
            options.series.push({
                name: 'SOC',
                type: 'area',
                group: 'hp_overlay',
                data: socPts
            });
            options.colors.push(HP.soc);
            strokeW.push(2);
            fillOp.push(0.06);
        }
        options.stroke = Object.assign({}, options.stroke || {}, {
            show: true,
            curve: (options.stroke && options.stroke.curve) ? options.stroke.curve : 'smooth',
            width: strokeW
        });
        options.fill = Object.assign({}, options.fill || {}, {
            type: (options.fill && options.fill.type) ? options.fill.type : 'solid',
            opacity: fillOp
        });
        options.markers = { size: 0, hover: { sizeOffset: 2 } };
        if (!options.plotOptions) {
            options.plotOptions = {};
        }
        options.plotOptions.area = Object.assign({}, options.plotOptions.area || {}, {
            fillTo: 'origin'
        });
        if (socPts.length) {
            const yLeft = Array.isArray(options.yaxis) ? options.yaxis[0] : options.yaxis;
            options.yaxis = [
                yLeft || {},
                {
                    opposite: true,
                    min: 0,
                    max: 100,
                    tickAmount: 5,
                    labels: {
                        formatter: function (val) {
                            if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                                return '';
                            }
                            return Number(val).toFixed(0) + '%';
                        },
                        style: { fontSize: '10px', colors: HP.soc }
                    },
                    title: {
                        text: 'SOC %',
                        style: { color: HP.soc, fontSize: '11px' }
                    }
                }
            ];
            if (!options.tooltip) {
                options.tooltip = {};
            }
            if (typeof options.tooltip.custom !== 'function') {
                const prevY = options.tooltip.y;
                const prevFmt = (prevY && typeof prevY.formatter === 'function') ? prevY.formatter : null;
                options.tooltip.y = Object.assign({}, (prevY && typeof prevY === 'object') ? prevY : {}, {
                    formatter: function (val, opts) {
                        const name = opts && opts.w && opts.w.globals && opts.seriesIndex != null
                            ? opts.w.globals.seriesNames[opts.seriesIndex]
                            : '';
                        if (name === 'SOC') {
                            if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                                return '';
                            }
                            return Number(val).toFixed(1) + '%';
                        }
                        if (prevFmt) {
                            return prevFmt(val, opts);
                        }
                        if (val === null || val === undefined) {
                            return '';
                        }
                        return Math.round(Number(val)) + ' W';
                    }
                });
                options.tooltip.y.title = {
                    formatter: function (seriesName) {
                        return seriesName === 'SOC' ? 'State of Charge (%)' : seriesName;
                    }
                };
            }
        }
        return options;
    }

    /**
     * Drop null / non-finite y. Apex line charts on the live pulse blank when
     * series are peppered with null gap markers (same pitfall as Exchange areas).
     * Missing samples become x-axis gaps instead of zero-fill.
     */
    function finiteXy(points) {
        const out = [];
        if (!Array.isArray(points)) {
            return out;
        }
        for (let i = 0; i < points.length; i++) {
            const p = points[i];
            if (!p || p.x === null || p.x === undefined) {
                continue;
            }
            if (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y))) {
                continue;
            }
            out.push({ x: p.x, y: Number(p.y) });
        }
        return out;
    }

    /** L1+L2+L3 at each shared timestamp (only when all three are present). */
    function phaseSumXy(l1, l2, l3) {
        const map = {};
        function add(arr, key) {
            if (!Array.isArray(arr)) {
                return;
            }
            for (let i = 0; i < arr.length; i++) {
                const p = arr[i];
                if (!p || p.x === null || p.x === undefined) {
                    continue;
                }
                const x = String(p.x);
                if (!map[x]) {
                    map[x] = {};
                }
                map[x][key] = p.y;
            }
        }
        add(l1, 'l1');
        add(l2, 'l2');
        add(l3, 'l3');
        const xs = Object.keys(map).map(Number).sort(function (a, b) { return a - b; });
        const out = [];
        for (let i = 0; i < xs.length; i++) {
            const m = map[String(xs[i])];
            if (
                m.l1 !== null && m.l1 !== undefined && Number.isFinite(Number(m.l1))
                && m.l2 !== null && m.l2 !== undefined && Number.isFinite(Number(m.l2))
                && m.l3 !== null && m.l3 !== undefined && Number.isFinite(Number(m.l3))
            ) {
                out.push({ x: xs[i], y: Number(m.l1) + Number(m.l2) + Number(m.l3) });
            }
        }
        return out;
    }

    function phasesChartConfig() {
        const prefs = phasesSeriesPrefs;
        const l1 = finiteXy(phasesData.l1);
        const l2 = finiteXy(phasesData.l2);
        const l3 = finiteXy(phasesData.l3);
        const sum = phaseSumXy(l1, l2, l3);
        const series = [];
        const colors = [];
        const strokeW = [];
        const fillOp = [];
        // Sum area first so phase lines paint on top.
        if (prefs.sum) {
            // L1+L2+L3 = signed net grid (label Grid total; checkbox key stays sum).
            series.push({ name: 'Grid total', type: 'area', data: sum });
            colors.push(HP.phase_sum);
            strokeW.push(1);
            fillOp.push(0.18);
        }
        if (prefs.l1) {
            series.push({ name: 'L1', type: 'line', data: l1 });
            colors.push(HP.phase_l1);
            strokeW.push(2);
            fillOp.push(1);
        }
        if (prefs.l2) {
            series.push({ name: 'L2', type: 'line', data: l2 });
            colors.push(HP.phase_l2);
            strokeW.push(2);
            fillOp.push(1);
        }
        if (prefs.l3) {
            series.push({ name: 'L3', type: 'line', data: l3 });
            colors.push(HP.phase_l3);
            strokeW.push(2);
            fillOp.push(1);
        }
        // Optional Classic overlays (default off).
        if (prefs.home) {
            series.push({ name: 'Home', type: 'line', data: finiteXy(classicHome) });
            colors.push(HP.home);
            strokeW.push(2);
            fillOp.push(1);
        }
        if (prefs.solar) {
            series.push({ name: 'Solar', type: 'line', data: finiteXy(classicSolar) });
            colors.push(HP.solar);
            strokeW.push(2);
            fillOp.push(1);
        }
        if (prefs.surplus) {
            const inj = typeof hpNetInjectionXy === 'function'
                ? hpNetInjectionXy(classicGrid)
                : [];
            series.push({ name: 'Surplus', type: 'line', data: inj });
            colors.push(HP.surplus);
            strokeW.push(2);
            fillOp.push(1);
        }
        return {
            series: series,
            colors: colors,
            stroke: { curve: 'straight', width: strokeW },
            fill: { type: 'solid', opacity: fillOp },
            annotations: {
                yaxis: [{ y: 0, borderColor: '#94a3b8', borderWidth: 1 }]
            },
            stacked: false,
            chartType: 'line',
            yMin: undefined,
            autoScaleYaxis: true,
            tipPhases: true,
            phasesPrefs: prefs
        };
    }

    function liveChartConfigForView() {
        if (liveChartView === 'exchange') {
            return exchangeChartConfig();
        }
        if (liveChartView === 'classic') {
            return classicChartConfig();
        }
        if (liveChartView === 'phases') {
            return phasesChartConfig();
        }
        return balanceChartConfig();
    }

    function updateLiveViewChrome() {
        const balBtn = document.getElementById('view-balance');
        const clsBtn = document.getElementById('view-classic');
        const exBtn = document.getElementById('view-exchange');
        const phBtn = document.getElementById('view-phases');
        if (balBtn && clsBtn && exBtn) {
            balBtn.classList.toggle('metric-on', liveChartView === 'balance');
            clsBtn.classList.toggle('metric-on', liveChartView === 'classic');
            exBtn.classList.toggle('metric-on', liveChartView === 'exchange');
            balBtn.setAttribute('aria-pressed', liveChartView === 'balance' ? 'true' : 'false');
            clsBtn.setAttribute('aria-pressed', liveChartView === 'classic' ? 'true' : 'false');
            exBtn.setAttribute('aria-pressed', liveChartView === 'exchange' ? 'true' : 'false');
        }
        if (phBtn) {
            phBtn.classList.toggle('metric-on', liveChartView === 'phases');
            phBtn.setAttribute('aria-pressed', liveChartView === 'phases' ? 'true' : 'false');
        }
        const legB = document.getElementById('liveChartLegendBalance');
        const legC = document.getElementById('liveChartLegendClassic');
        const legE = document.getElementById('liveChartLegendExchange');
        const legP = document.getElementById('liveChartLegendPhases');
        if (legB) legB.classList.toggle('is-hidden', liveChartView !== 'balance');
        if (legC) legC.classList.toggle('is-hidden', liveChartView !== 'classic');
        if (legE) legE.classList.toggle('is-hidden', liveChartView !== 'exchange');
        if (legP) legP.classList.toggle('is-hidden', liveChartView !== 'phases');
        const title = document.getElementById('liveChartTitleText');
        const blurb = document.getElementById('liveChartBlurb');
        if (title) {
            if (liveChartView === 'exchange') {
                title.textContent = 'Grid exchange';
            } else if (liveChartView === 'classic') {
                title.textContent = hasSolar ? 'Solar & Consumption Profile' : 'Power History';
            } else if (liveChartView === 'phases') {
                title.textContent = 'Phase power';
            } else {
                title.textContent = 'Energy Balance';
            }
        }
        if (blurb) {
            if (liveChartView === 'exchange') {
                blurb.textContent = 'Last 2 hours. Above 0 = from grid, below 0 = surplus to grid.';
            } else if (liveChartView === 'phases') {
                blurb.textContent = 'Last 2 hours. Signed W per phase (L1/L2/L3). Gaps where phase samples are missing.';
            } else {
                blurb.textContent = 'Last 2 hours. Open Analytics for longer windows, pan, and mixed 1-min / 5-min history.';
            }
        }
    }

    let historyChart = null;

    function liveBatterySocTooltipRows(w, dataPointIndex) {
        if (!w || !w.globals || !Array.isArray(w.globals.seriesNames)) {
            return '';
        }
        const names = w.globals.seriesNames;
        let html = '';
        for (let i = 0; i < names.length; i++) {
            const name = names[i];
            if (name !== 'Battery' && name !== 'SOC') {
                continue;
            }
            const arr = w.globals.series[i];
            const raw = arr ? arr[dataPointIndex] : null;
            let label = name;
            let text = '-';
            let color = name === 'SOC' ? HP.soc : HP.battery;
            if (name === 'SOC') {
                label = 'State of Charge (%)';
                if (raw !== null && raw !== undefined && Number.isFinite(Number(raw))) {
                    text = Number(raw).toFixed(1) + '%';
                }
            } else if (raw !== null && raw !== undefined && Number.isFinite(Number(raw))) {
                text = Math.round(Number(raw)) + ' W';
            }
            html += '<div style="display:flex;align-items:center;gap:6px;padding:2px 0">'
                + '<span style="width:8px;height:8px;border-radius:50%;background:' + color + '"></span>'
                + '<span>' + label + ': <strong>' + text + '</strong></span></div>';
        }
        return html;
    }

    function renderLiveHistoryChart() {
        const cfg = liveChartConfigForView();
        const tipBands = cfg.tipBands || null;
        const yaxisOpt = {
            labels: {
                formatter: (val) => (val === null || val === undefined || !Number.isFinite(Number(val))) ? '' : `${Number(val).toFixed(0)} W`,
                style: { fontSize: '10px', colors: '#94a3b8' }
            }
        };
        if (cfg.yMin !== undefined) {
            yaxisOpt.min = cfg.yMin;
        }
        const options = {
            series: cfg.series,
            chart: {
                type: cfg.chartType || 'area',
                height: 280,
                stacked: !!cfg.stacked,
                animations: { enabled: false },
                parentHeightOffset: 8,
                toolbar: {
                    show: true,
                    tools: { download: false, selection: true, zoom: true, zoomin: false, zoomout: false, pan: false, reset: true }
                },
                zoom: { enabled: true, type: 'x', autoScaleYaxis: !!cfg.autoScaleYaxis },
                events: {
                    beforeZoom: function (_ctx, range) {
                        if (!range || !range.xaxis) {
                            return range;
                        }
                        const span = range.xaxis.max - range.xaxis.min;
                        if (span < minZoomMs) {
                            return { xaxis: { min: range.xaxis.max - minZoomMs, max: range.xaxis.max } };
                        }
                        if (span > maxZoomMs) {
                            return { xaxis: { min: range.xaxis.max - maxZoomMs, max: range.xaxis.max } };
                        }
                        return range;
                    },
                    zoomed: function () {
                        // Visual zoom only; pulse stays last 2 hours on reload.
                    }
                }
            },
            stroke: cfg.stroke,
            colors: cfg.colors,
            fill: cfg.fill,
            annotations: cfg.annotations,
            dataLabels: { enabled: false },
            markers: { size: 0 },
            xaxis: {
                type: 'datetime',
                min: chartStartMs,
                max: chartEndMs,
                labels: {
                    datetimeUTC: false,
                    format: 'HH:mm',
                    style: { fontSize: '11px', colors: '#94a3b8' }
                },
                tickAmount: 8
            },
            yaxis: yaxisOpt,
            grid: { borderColor: '#f1f5f9', padding: { left: 8, right: 12, bottom: 8 } },
            tooltip: tipBands ? {
                shared: true,
                intersect: false,
                custom: function ({ dataPointIndex, w }) {
                    const i = dataPointIndex;
                    const fmt = (v) => (v === null || v === undefined) ? '-' : (Math.round(Number(v)) + ' W');
                    const when = w.globals.seriesX[0] && w.globals.seriesX[0][i] != null
                        ? hpFmtDateTime(w.globals.seriesX[0][i])
                        : '';
                    const prod = stackSafeXy(balanceData.production);
                    const cons = stackSafeXy(balanceData.consumption);
                    const rows = [
                        ['Production', prod[i] ? prod[i].y : null, HP.solar],
                        ['Consumption', cons[i] ? cons[i].y : null, HP.home],
                        ['Self-sufficient', tipBands.self[i] ? tipBands.self[i].y : null, HP.self],
                        ['Grid', tipBands.grid[i] ? tipBands.grid[i].y : null, HP.grid],
                        ['Surplus', tipBands.surplus[i] ? tipBands.surplus[i].y : null, HP.surplus]
                    ];
                    let body = '';
                    for (let r = 0; r < rows.length; r++) {
                        body += '<div style="display:flex;align-items:center;gap:6px;padding:2px 0">'
                            + '<span style="width:8px;height:8px;border-radius:50%;background:' + rows[r][2] + '"></span>'
                            + '<span>' + rows[r][0] + ': <strong>' + fmt(rows[r][1]) + '</strong></span></div>';
                    }
                    body += liveBatterySocTooltipRows(w, i);
                    return '<div style="padding:8px 10px;font-size:12px">'
                        + '<div style="margin-bottom:4px;font-weight:600">' + when + '</div>'
                        + body + '</div>';
                }
            } : (cfg.tipPhases ? {
                shared: true,
                intersect: false,
                custom: function ({ dataPointIndex, w }) {
                    const i = dataPointIndex;
                    const fmt = (v) => (v === null || v === undefined || !Number.isFinite(Number(v)))
                        ? '-'
                        : (Math.round(Number(v)) + ' W');
                    const when = w.globals.seriesX[0] && w.globals.seriesX[0][i] != null
                        ? hpFmtDateTime(w.globals.seriesX[0][i])
                        : '';
                    const colorByName = {
                        'Grid total': HP.phase_sum,
                        L1: HP.phase_l1,
                        L2: HP.phase_l2,
                        L3: HP.phase_l3,
                        Home: HP.home,
                        Solar: HP.solar,
                        Surplus: HP.surplus
                    };
                    const names = (w.globals && w.globals.seriesNames) ? w.globals.seriesNames : [];
                    let body = '';
                    for (let si = 0; si < names.length; si++) {
                        const name = names[si];
                        if (name === 'Battery' || name === 'SOC') {
                            continue;
                        }
                        const arr = w.globals.series[si];
                        const raw = arr ? arr[i] : null;
                        const color = colorByName[name] || '#64748b';
                        body += '<div style="display:flex;align-items:center;gap:6px;padding:2px 0">'
                            + '<span style="width:8px;height:8px;border-radius:50%;background:' + color + '"></span>'
                            + '<span>' + name + ': <strong>' + fmt(raw) + '</strong></span></div>';
                    }
                    body += liveBatterySocTooltipRows(w, i);
                    return '<div style="padding:8px 10px;font-size:12px">'
                        + '<div style="margin-bottom:4px;font-weight:600">' + when + '</div>'
                        + body + '</div>';
                }
            } : {
                shared: true,
                intersect: false,
                x: { formatter: (v) => hpFmtDateTime(v) },
                y: { formatter: (val) => (val === null || val === undefined) ? '' : `${val} W` }
            }),
            legend: { show: false }
        };
        // Carry stacked/area flags for appendLiveBatterySoc (cfg, not only chart).
        options.stacked = !!cfg.stacked;
        options.chartType = cfg.chartType || 'area';
        if (liveChartView === 'phases' && cfg.phasesPrefs) {
            appendLiveBatterySoc(options, {
                battery: !!cfg.phasesPrefs.battery,
                soc: !!cfg.phasesPrefs.soc
            });
        } else {
            appendLiveBatterySoc(options);
        }
        // A30: snap W (+ SOC); reuse fitted domain across Exchange/Balance/Classic/Phases.
        // A31: series toggle clears fitted before paint so beginPaint refits.
        if (typeof hpApplyExplorerPowerYAxis === 'function') {
            let hasBattOverlay = false;
            if (Array.isArray(options.series)) {
                for (let si = 0; si < options.series.length; si++) {
                    if (options.series[si] && options.series[si].name === 'Battery') {
                        hasBattOverlay = true;
                        break;
                    }
                }
            }
            liveYScale.beginPaint('pulse-2h');
            const nonNeg = !hasBattOverlay && (
                (cfg.yMin === 0) || (liveChartView === 'balance')
                || (liveChartView === 'classic' && hasSolar)
            );
            const applied = hpApplyExplorerPowerYAxis(options, {
                stacked: !!cfg.stacked,
                nonNegative: nonNeg,
                forceZero: !nonNeg,
                fitted: liveYScale.fitted,
                offset: liveYScale.offset
            });
            if (applied && applied.fitted) {
                liveYScale.setFitted(applied.fitted);
                liveYScale.offset = applied.offset;
            }
        }
        const host = document.querySelector('#historyTimelineChart');
        if (!host) {
            return;
        }
        if (historyChart) {
            if (typeof hpStashChartXZoom === 'function') {
                hpStashChartXZoom(host, historyChart);
            }
            historyChart.destroy();
            historyChart = null;
        }
        host.innerHTML = '';
        // Clear bound flag so Y buttons re-bind zoom stash listeners on the new chart.
        host.removeAttribute('data-hp-yscale-bound');
        if (liveChartView === 'phases' && (!options.series || options.series.length === 0)) {
            host.innerHTML = '<p class="text-sm text-slate-400 p-4">No series selected. Enable at least one checkbox above.</p>';
            return;
        }
        if (typeof hpApplyStashedChartXZoom === 'function') {
            hpApplyStashedChartXZoom(options, host);
        }
        try {
            historyChart = new ApexCharts(host, options);
            historyChart.render().then(function () {
                if (typeof hpMountYScaleButtons === 'function') {
                    hpMountYScaleButtons(host, {
                        onUp: function () {
                            if (liveYScale.nudge(1)) {
                                renderLiveHistoryChart();
                            }
                        },
                        onDown: function () {
                            if (liveYScale.nudge(-1)) {
                                renderLiveHistoryChart();
                            }
                        }
                    }, historyChart);
                }
            });
        } catch (err) {
            console.error('live chart render failed', err);
            host.innerHTML = '<p class="text-sm text-rose-600 p-4">Chart failed to render. See console.</p>';
        }
    }

    function setLiveChartView(view) {
        let next = 'exchange';
        if (view === 'classic') next = 'classic';
        else if (view === 'balance') next = 'balance';
        else if (view === 'exchange') next = 'exchange';
        else if (view === 'phases' && hasPhaseChartData) next = 'phases';
        if (next === liveChartView) {
            return;
        }
        liveChartView = next;
        // A31 lock 10: mode switch clears drag-zoom.
        if (typeof hpClearChartXZoom === 'function') {
            hpClearChartXZoom('historyTimelineChart');
        }
        updateLiveViewChrome();
        syncLiveViewUrl();
        renderLiveHistoryChart();
    }

    /**
     * A31: sync Phases checkboxes from localStorage; on change save + refit Y + re-render.
     *
     * @returns {void}
     */
    function bindPhasesSeriesCheckboxes() {
        const root = document.getElementById('liveChartLegendPhases');
        if (!root) {
            return;
        }
        if (typeof hpApplyPhasesSeriesToDom === 'function') {
            hpApplyPhasesSeriesToDom(root, phasesSeriesPrefs);
        }
        const inputs = root.querySelectorAll('input[data-hp-phase-series]');
        for (let i = 0; i < inputs.length; i++) {
            inputs[i].addEventListener('change', function () {
                if (typeof hpReadPhasesSeriesFromDom === 'function') {
                    phasesSeriesPrefs = hpReadPhasesSeriesFromDom(root);
                }
                if (typeof hpSavePhasesSeriesPrefs === 'function') {
                    hpSavePhasesSeriesPrefs(phasesSeriesStorageKey, phasesSeriesPrefs);
                }
                // Force Y refit to visible series (A30 freeze otherwise keeps old domain).
                liveYScale.fitted = null;
                liveYScale.offset = 0;
                if (liveChartView === 'phases') {
                    renderLiveHistoryChart();
                }
            });
        }
    }

    updateLiveViewChrome();
    bindPhasesSeriesCheckboxes();
    renderLiveHistoryChart();

    /**
     * Instant m3/h filled area for the same 2 h window as Grid exchange (A11).
     *
     * @param {string} hostSel
     * @param {Array<[number, number|null]>} seriesData
     * @param {string} name
     * @param {string} color
     */
    function renderUtilityRateChart(hostSel, seriesData, name, color) {
        const host = document.querySelector(hostSel);
        if (!host || !Array.isArray(seriesData) || seriesData.length === 0) {
            return;
        }
        if (!indexUtilYScales[hostSel] && typeof hpCreateYScaleState === 'function') {
            indexUtilYScales[hostSel] = hpCreateYScaleState();
        }
        const yState = indexUtilYScales[hostSel] || {
            fitted: null,
            offset: 0,
            beginPaint: function () { return true; },
            setFitted: function (f) { this.fitted = f; },
            nudge: function () { return false; }
        };
        yState.beginPaint(hostSel + '-pulse');
        let domain = yState.fitted && yState.fitted.rate ? yState.fitted.rate : null;
        if (!domain && typeof hpSnapDomain === 'function') {
            const ext = typeof hpExtentPoints === 'function' ? hpExtentPoints(seriesData) : null;
            domain = hpSnapDomain(
                ext ? ext.min : 0,
                ext ? ext.max : 1,
                { kind: 'm3h', minZero: true }
            );
            yState.setFitted({ rate: domain });
        }
        if (!domain) {
            domain = { min: 0, max: 1, step: 1, kind: 'm3h' };
            yState.setFitted({ rate: domain });
        }
        let applied = domain;
        if (typeof hpApplyYOffset === 'function') {
            const shifted = hpApplyYOffset(domain, yState.offset);
            if (shifted) {
                applied = shifted;
            } else {
                yState.offset = 0;
            }
        }
        host.innerHTML = '';
        const options = {
            series: [{ name: name, data: seriesData }],
            chart: {
                type: 'area',
                height: 220,
                toolbar: { show: false },
                animations: { enabled: false },
                zoom: { enabled: false }
            },
            colors: [color],
            dataLabels: { enabled: false },
            stroke: { curve: 'stepline', width: 2 },
            fill: { type: 'solid', opacity: 0.25 },
            xaxis: {
                type: 'datetime',
                min: chartStartMs,
                max: chartEndMs,
                labels: { datetimeUTC: false, format: 'HH:mm', style: { fontSize: '11px', colors: '#94a3b8' } }
            },
            yaxis: {
                title: { text: 'm3/h', style: { color: '#94a3b8', fontSize: '10px' } }
            },
            grid: { borderColor: '#f1f5f9' },
            tooltip: {
                x: { formatter: (v) => hpFmtDateTime(v) },
                y: { formatter: (v) => (v == null || Number.isNaN(Number(v)) ? '-' : (Number(v).toFixed(3) + ' m3/h')) }
            },
            legend: { show: false }
        };
        if (typeof hpApplySingleYAxis === 'function') {
            hpApplySingleYAxis(options, applied, {
                suffix: '',
                decimals: 2,
                title: { text: 'm3/h', style: { color: '#94a3b8', fontSize: '10px' } }
            });
        } else {
            options.yaxis.min = applied.min;
            options.yaxis.max = applied.max;
        }
        const utilChart = new ApexCharts(host, options);
        utilChart.render().then(function () {
            if (typeof hpMountYScaleButtons === 'function') {
                hpMountYScaleButtons(host, {
                    onUp: function () {
                        if (yState.nudge(1)) {
                            renderUtilityRateChart(hostSel, seriesData, name, color);
                        }
                    },
                    onDown: function () {
                        if (yState.nudge(-1)) {
                            renderUtilityRateChart(hostSel, seriesData, name, color);
                        }
                    }
                }, utilChart);
            }
        });
    }

    <?php if ($showGasPulse): ?>
    renderUtilityRateChart('#gasRateChart', <?= json_encode($chartGasRate) ?>, 'Gas (m3/h)', '#d97706');
    <?php endif; ?>
    <?php if ($showWaterPulse): ?>
    renderUtilityRateChart('#waterRateChart', <?= json_encode($chartWaterRate) ?>, 'Water (m3/h)', '#06b6d4');
    <?php endif; ?>
    <?php endif; ?>

    // Auto-refresh logic
    const REFRESH_INTERVAL = <?= (int)$refreshRate ?>;
    let countdown = REFRESH_INTERVAL;
    const toggle = document.getElementById('autoRefreshToggle');
    const badge = document.getElementById('countdownBadge');

    if (toggle && badge) {
        const savedState = localStorage.getItem('autoRefreshEnabled');
        toggle.checked = savedState !== null ? savedState === 'true' : true;

        function updateBadge() {
            badge.textContent = `${countdown}s`;
            badge.className = toggle.checked
                ? "inline-flex items-center justify-center min-w-[28px] px-1.5 py-0.5 rounded text-xs font-mono font-bold bg-blue-50 text-blue-600 border border-blue-200"
                : "inline-flex items-center justify-center min-w-[28px] px-1.5 py-0.5 rounded text-xs font-mono font-bold bg-slate-100 text-slate-400 border border-slate-200";
            if (!toggle.checked) badge.textContent = "off";
        }
        updateBadge();

        toggle.addEventListener('change', () => {
            localStorage.setItem('autoRefreshEnabled', toggle.checked);
            countdown = REFRESH_INTERVAL;
            updateBadge();
        });

        setInterval(() => {
            if (!toggle.checked) return;
            const rawM = document.getElementById('rawReadingsModal');
            const logM = document.getElementById('systemLogsModal');
            if ((rawM && !rawM.classList.contains('hidden')) || (logM && !logM.classList.contains('hidden'))) return;

            countdown--;
            if (countdown <= 0) window.location.reload();
            else updateBadge();
        }, 1000);
    }
</script>

</body>
</html>