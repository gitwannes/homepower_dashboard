<?php
# --- file: analytics.php ---
/**
 * Historical exploration: intraday power explorer + two-day overlay.
 * Period rollups live on summary.php. Virtual 'best-day' lives on topn.php (A22).
 */
date_default_timezone_set('Europe/Brussels');
require_once __DIR__ . '/site_settings.php';
require_once __DIR__ . '/pac_quality.php';
require_once __DIR__ . '/balance_chart.php';
require_once __DIR__ . '/explorer_chart.php';
require_once __DIR__ . '/gas_water.php';

$hp = hp_boot();
hp_require_ready($hp);
hp_publish_pac($hp['settings']);
$dbFile = $hp['db'];
$chartView = hp_chart_view();
$explorerWindow = hp_explorer_window();
// A33: snap the power explorer only. Weather and ajax=utility keep rolling windows.
if (empty($explorerWindow['custom']) && ($explorerWindow['preset'] ?? '') !== '' && ($explorerWindow['preset'] ?? '') !== 'today') {
    $a33Snap = hp_explorer_snap_preset_bounds(time(), (string)$explorerWindow['preset']);
    if ($a33Snap !== null) {
        $explorerWindow['start'] = $a33Snap['start'];
        $explorerWindow['end'] = $a33Snap['end'];
        $explorerWindow['day_mode'] = false;
    }
}
$hpSettings = $hp['settings'];
$hpStored = $hp['stored'] ?? null;
$marstekConfigured = hp_integration_filled($hpSettings, 'marstek');
$marstekActive = hp_integration_active($hpSettings, 'marstek', is_array($hpStored) ? $hpStored : null);
$hpPalette = hp_chart_palette();

if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    if (!file_exists($dbFile)) {
        echo json_encode(['error' => 'Database not found']);
        exit;
    }

    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        function getEmptyDayTemplate() {
            $slots = [];
            for ($h = 0; $h < 24; $h++) {
                for ($m = 0; $m < 60; $m += 5) {
                    $slots[sprintf('%02d:%02d', $h, $m)] = 0.0;
                }
            }
            return $slots;
        }

        /** @return array<string, null> */
        function getEmptyDayNullTemplate(): array
        {
            $slots = [];
            for ($h = 0; $h < 24; $h++) {
                for ($m = 0; $m < 60; $m += 5) {
                    $slots[sprintf('%02d:%02d', $h, $m)] = null;
                }
            }
            return $slots;
        }

        $action = $_GET['ajax'];

        if ($action === 'range') {
            // A29 P0: index-friendly LIMIT 1 + cached min (not MIN/MAX aggregates).
            $bounds = hp_explorer_day_range($pdo);
            echo json_encode(['min' => $bounds['min'], 'max' => $bounds['max']]);
            exit;
        }

        if ($action === 'utility') {
            // A33: gas/water card has its own window (independent of the power explorer).
            $win = hp_explorer_window();
            // A33: back/forward arrows; same pan rules as the power explorer (ajax=explorer).
            if (isset($_GET['pan']) && ($_GET['pan'] === '-1' || $_GET['pan'] === '1')) {
                $panned = hp_explorer_pan($win, (int)$_GET['pan']);
                $win['start'] = $panned['start'];
                $win['end'] = $panned['end'];
                $win['day_mode'] = !empty($panned['day_mode']);
                $todayYmd = date('Y-m-d');
                $panYmd = date('Y-m-d', (int)$win['start']);
                if (!empty($win['day_mode']) && $panYmd === $todayYmd) {
                    $win['custom'] = false;
                    $win['preset'] = 'today';
                } else {
                    $win['custom'] = true;
                    $win['preset'] = '';
                }
            }
            $fiveMinOnly = hp_explorer_five_min_only((int)$win['start'], (int)$win['end']);
            $waterOk = gw_water_available($pdo);
            echo json_encode([
                'start' => $win['start'],
                'end' => $win['end'],
                'day_mode' => !empty($win['day_mode']),
                'preset' => $win['preset'],
                'custom' => $win['custom'],
                'utility' => [
                    'water_available' => $waterOk,
                    'gas' => gw_utility_window_curve(
                        $pdo,
                        'gas',
                        (int)$win['start'],
                        (int)$win['end'],
                        $fiveMinOnly
                    ),
                    'water' => $waterOk
                        ? gw_utility_window_curve(
                            $pdo,
                            'water',
                            (int)$win['start'],
                            (int)$win['end'],
                            $fiveMinOnly
                        )
                        : ['source' => 'none', 'points' => [], 'unit' => 'm3/h'],
                ],
            ]);
            exit;
        }

        if ($action === 'explorer') {
            $win = hp_explorer_window();
            if (isset($_GET['pan']) && ($_GET['pan'] === '-1' || $_GET['pan'] === '1')) {
                $panned = hp_explorer_pan($win, (int)$_GET['pan']);
                $win['start'] = $panned['start'];
                $win['end'] = $panned['end'];
                $win['day_mode'] = !empty($panned['day_mode']);
                $todayYmd = date('Y-m-d');
                $panYmd = date('Y-m-d', (int)$win['start']);
                if (!empty($win['day_mode']) && $panYmd === $todayYmd) {
                    $win['custom'] = false;
                    $win['preset'] = 'today';
                } else {
                    $win['custom'] = true;
                    $win['preset'] = '';
                }
            }
            // A29 P3: only ship series for the active view (default exchange).
            $viewRaw = isset($_GET['view']) ? strtolower(trim((string)$_GET['view'])) : 'exchange';
            $view = 'exchange';
            if ($viewRaw === 'classic' || $viewRaw === 'balance' || $viewRaw === 'phases') {
                $view = $viewRaw;
            }
            // A33: a 7-day midnight window ends on the exclusive midnight. SQL is <= end.
            $seriesEnd = (int)$win['end'];
            if (hp_explorer_is_seven_day_midnight_span((int)$win['start'], $seriesEnd) && $seriesEnd > (int)$win['start']) {
                $seriesEnd -= 1;
            }
            $payload = hp_explorer_mixed_series(
                $pdo,
                $win['start'],
                $seriesEnd,
                'sanitize_pac_w'
            );
            $fiveMinOnly = !empty($payload['five_min_only'])
                || hp_explorer_five_min_only((int)$win['start'], (int)$win['end']);
            $phases = $payload['phases'] ?? ['l1' => [], 'l2' => [], 'l3' => []];
            $hasPhases = hp_phases_series_has_data($phases);
            $hasBattery = !empty($payload['has_battery']);
            $batterySeries = $hasBattery ? ($payload['battery'] ?? []) : [];
            $socSeries = $hasBattery ? ($payload['soc'] ?? []) : [];
            $marstekActiveNow = hp_integration_active(
                $hp['settings'],
                'marstek',
                is_array($hp['stored'] ?? null) ? $hp['stored'] : null
            );
            // B1b Q8a/b: show history when range has battery data; chip when inactive.
            $batteryInactive = $hasBattery && !$marstekActiveNow;
            $emptyBal = [
                'self_sufficient' => [],
                'grid' => [],
                'surplus' => [],
                'production' => [],
                'consumption' => [],
            ];
            $emptyClassic = ['solar' => [], 'home' => [], 'grid' => []];
            $emptyPhases = ['l1' => [], 'l2' => [], 'l3' => []];
            $out = [
                'ok' => true,
                'start' => $win['start'],
                'end' => $win['end'],
                'preset' => $win['preset'],
                'custom' => $win['custom'],
                'day_mode' => !empty($win['day_mode']),
                'view' => $view,
                'five_min_only' => $fiveMinOnly,
                'has_phases' => $hasPhases,
                'has_battery' => $hasBattery,
                'battery_inactive' => $batteryInactive,
                'balance' => $emptyBal,
                'tip_bands' => $emptyBal,
                'classic' => $emptyClassic,
                'phases' => $emptyPhases,
                'battery' => $batterySeries,
                'soc' => $socSeries,
                'sources' => [],
            ];
            if ($view === 'balance') {
                $out['balance'] = $payload['balance'];
                $out['tip_bands'] = $payload['tip_bands'];
                $out['sources'] = $payload['sources'];
            } elseif ($view === 'classic') {
                $out['classic'] = $payload['classic'];
            } elseif ($view === 'phases') {
                $out['phases'] = $phases;
                // A31: Home/Solar/Surplus overlays reuse Classic series.
                $out['classic'] = $payload['classic'] ?? $emptyClassic;
            } else {
                // Exchange: signed net from classic.grid (Balance fallback kept empty).
                $out['classic'] = [
                    'solar' => [],
                    'home' => [],
                    'grid' => $payload['classic']['grid'] ?? [],
                ];
            }
            echo json_encode($out);
            exit;
        }

        if ($action === 'day' && isset($_GET['date'])) {
            $date = $_GET['date'];
            $view = isset($_GET['view']) && strtolower(trim((string)$_GET['view'])) === 'classic'
                ? 'classic'
                : 'balance';

            if ($view === 'classic') {
                $slots = getEmptyDayTemplate();
                $stmt = $pdo->prepare(
                    "SELECT strftime('%H:%M', timestamp) as time_slot,
                            CAST(strftime('%H', timestamp) AS INTEGER) as hh,
                            solar_power_w, solar_radiation
                     FROM history_5min
                     WHERE timestamp LIKE ?
                     ORDER BY timestamp ASC"
                );
                $stmt->execute([$date . '%']);
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    if (isset($slots[$row['time_slot']])) {
                        $pac = sanitize_pac_w($row['solar_power_w'], (int)$row['hh'], $row['solar_radiation']);
                        $slots[$row['time_slot']] = $pac !== null ? $pac : 0.0;
                    }
                }
                echo json_encode([
                    'view' => 'classic',
                    'categories' => array_keys($slots),
                    'series' => array_values($slots),
                ]);
                exit;
            }

            $production = getEmptyDayNullTemplate();
            $consumption = getEmptyDayNullTemplate();
            $selfSufficient = getEmptyDayNullTemplate();
            $gridBand = getEmptyDayNullTemplate();
            $surplus = getEmptyDayNullTemplate();
            $stmt = $pdo->prepare(
                "SELECT strftime('%H:%M', timestamp) as time_slot,
                        CAST(strftime('%H', timestamp) AS INTEGER) as hh,
                        solar_power_w, solar_radiation, grid_power_w,
                        grid_import_kwh, grid_export_kwh,
                        battery_power_w
                 FROM history_5min
                 WHERE timestamp LIKE ?
                 ORDER BY timestamp ASC"
            );
            try {
                $stmt->execute([$date . '%']);
            } catch (Throwable $e) {
                $stmt = $pdo->prepare(
                    "SELECT strftime('%H:%M', timestamp) as time_slot,
                            CAST(strftime('%H', timestamp) AS INTEGER) as hh,
                            solar_power_w, solar_radiation, grid_power_w,
                            grid_import_kwh, grid_export_kwh
                     FROM history_5min
                     WHERE timestamp LIKE ?
                     ORDER BY timestamp ASC"
                );
                $stmt->execute([$date . '%']);
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $slot = $row['time_slot'];
                if (!array_key_exists($slot, $production)) {
                    continue;
                }
                $pac = sanitize_pac_w($row['solar_power_w'], (int)$row['hh'], $row['solar_radiation']);
                if ($row['solar_power_w'] === null || $row['solar_power_w'] === '') {
                    $solarW = null;
                } elseif ($pac !== null) {
                    $solarW = $pac;
                } else {
                    // Spike / night / shoulder gate: no solar contribution.
                    $solarW = 0.0;
                }
                $gridNet = hp_grid_net_w(
                    $row['grid_power_w'],
                    $row['grid_import_kwh'],
                    $row['grid_export_kwh']
                );
                $battRaw = $row['battery_power_w'] ?? null;
                $battW = ($battRaw === null || $battRaw === '') ? null : (float)$battRaw;
                $parts = hp_balance_parts($solarW, $gridNet, $battW);
                if ($parts === null || $parts['consumption'] === null) {
                    continue;
                }
                $production[$slot] = $parts['production'];
                $consumption[$slot] = $parts['consumption'];
                $selfSufficient[$slot] = $parts['self_sufficient'];
                $gridBand[$slot] = $parts['grid'];
                $surplus[$slot] = $parts['surplus'];
            }
            $categories = array_keys($production);
            // Bridge short Fluvius gaps, then zero-fill leftovers for stacked Apex.
            $zeroFill = static function (array $vals): array {
                $bridged = hp_bridge_short_nulls($vals, 2);
                $out = [];
                foreach ($bridged as $v) {
                    $out[] = hp_chart_watt0($v === null ? null : (float)$v);
                }
                return $out;
            };
            echo json_encode([
                'view' => 'balance',
                'categories' => $categories,
                'production' => $zeroFill(array_values($production)),
                'consumption' => $zeroFill(array_values($consumption)),
                'self_sufficient' => $zeroFill(array_values($selfSufficient)),
                'grid' => $zeroFill(array_values($gridBand)),
                'surplus' => $zeroFill(array_values($surplus)),
            ]);
            exit;
        }

        if ($action === 'compare' && isset($_GET['date1']) && isset($_GET['date2'])) {
            $d1 = $_GET['date1'];
            $d2 = $_GET['date2'];
            $slots1 = getEmptyDayTemplate();
            $slots2 = getEmptyDayTemplate();
            $stmt1 = $pdo->prepare(
                "SELECT strftime('%H:%M', timestamp) as time_slot,
                        CAST(strftime('%H', timestamp) AS INTEGER) as hh,
                        solar_power_w, solar_radiation
                 FROM history_5min WHERE timestamp LIKE ?"
            );
            $stmt1->execute([$d1 . '%']);
            while ($row = $stmt1->fetch(PDO::FETCH_ASSOC)) {
                if (isset($slots1[$row['time_slot']])) {
                    $pac = sanitize_pac_w($row['solar_power_w'], (int)$row['hh'], $row['solar_radiation']);
                    $slots1[$row['time_slot']] = $pac !== null ? $pac : 0.0;
                }
            }
            $stmt2 = $pdo->prepare(
                "SELECT strftime('%H:%M', timestamp) as time_slot,
                        CAST(strftime('%H', timestamp) AS INTEGER) as hh,
                        solar_power_w, solar_radiation
                 FROM history_5min WHERE timestamp LIKE ?"
            );
            $stmt2->execute([$d2 . '%']);
            while ($row = $stmt2->fetch(PDO::FETCH_ASSOC)) {
                if (isset($slots2[$row['time_slot']])) {
                    $pac = sanitize_pac_w($row['solar_power_w'], (int)$row['hh'], $row['solar_radiation']);
                    $slots2[$row['time_slot']] = $pac !== null ? $pac : 0.0;
                }
            }
            echo json_encode([
                'categories' => array_keys($slots1),
                'series1' => array_values($slots1),
                'series2' => array_values($slots2),
            ]);
            exit;
        }

        echo json_encode(['error' => 'Unknown action']);
    } catch (Exception $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$twoDaysAgo = date('Y-m-d', strtotime('-2 day'));
$defaultDay = $yesterday;
// Deep link from topn.php: ?date=YYYY-MM-DD
if (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['date'])) {
    $defaultDay = (string)$_GET['date'];
}
// Overlay defaults to two finished days (today still incomplete).
$defaultCompare1 = $yesterday;
$defaultCompare2 = $twoDaysAgo;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historical Analytics | Energy Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://cdn.jsdelivr.net/npm/apexcharts@3.54.1"></script>
    <script src="chart_yaxis.js?v=a31b"></script>
    <script src="chart_phases_series.js?v=a33b"></script>
    <script src="chart_csv.js?v=a32a"></script>
    <script src="chart_datetime.js?v=a33a"></script>
    <style>
        body { background-color: #f8fafc; font-family: system-ui, -apple-system, sans-serif; }
        .card { @apply bg-white p-6 rounded-3xl shadow-sm border border-slate-100 flex flex-col; }
        .jump-btn {
            @apply text-xs font-semibold px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white
                   text-slate-600 hover:bg-slate-50 hover:text-indigo-600 transition-colors cursor-pointer;
        }
        .nav-arrow {
            @apply w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-700
                   flex items-center justify-center hover:bg-slate-50 shadow-sm transition-colors cursor-pointer;
        }
        .nav-arrow:disabled {
            opacity: 0.4;
            cursor: not-allowed;
            pointer-events: none;
        }
        .date-wrap {
            @apply inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-50 pl-2 pr-1 py-0.5;
        }
        .date-wrap input[type="text"] {
            @apply text-sm px-1 py-1 bg-transparent border-0 outline-none text-slate-700 font-mono w-[9.5rem];
        }
        .date-icon-btn {
            @apply w-8 h-8 rounded-md text-slate-500 hover:text-indigo-600 hover:bg-white
                   flex items-center justify-center transition-colors cursor-pointer;
        }
        .date-native {
            position: absolute;
            opacity: 0;
            width: 0;
            height: 0;
            pointer-events: none;
        }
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

<div class="max-w-6xl mx-auto space-y-6">

    <header class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-3">
                <a href="index.php" class="w-10 h-10 rounded-2xl bg-white border border-slate-200 text-slate-600 flex items-center justify-center hover:bg-slate-50 transition-colors shadow-sm">
                    <i data-lucide="arrow-left" class="w-5 h-5"></i>
                </a>
                <div>
                    <h1 class="text-2xl font-black text-slate-900 tracking-tight">Historical Analytics</h1>
                    <p class="text-xs text-slate-400 mt-0.5">Balance explorer and day compare</p>
                </div>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="index.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">
                <i data-lucide="activity" class="w-3.5 h-3.5 text-emerald-600"></i> Live Dashboard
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
        </div>
    </header>

    <div class="card border-t-4 border-t-amber-500">
        <div class="flex flex-col gap-3 mb-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 id="dayChartHeading" class="text-lg font-bold text-slate-900 flex items-center gap-2">
                        <i data-lucide="activity" class="w-5 h-5 text-amber-500"></i>
                        <span id="dayChartTitleText"><?php
                            if ($chartView === 'exchange') {
                                echo 'Grid exchange';
                            } elseif ($chartView === 'classic') {
                                echo 'Power History';
                            } elseif ($chartView === 'phases') {
                                echo 'Phase power';
                            } else {
                                echo 'Energy Balance';
                            }
                        ?></span>
                    </h2>
                    <p id="dayChartBlurb" class="text-xs text-slate-400">
                        <?php
                        if ($chartView === 'exchange') {
                            echo 'Mixed 1-min / 5-min signed net. Above 0 = from grid, below 0 = surplus to grid.';
                        } elseif ($chartView === 'classic') {
                            echo 'Mixed 1-min / 5-min solar / home profile for the selected window.';
                        } elseif ($chartView === 'phases') {
                            echo 'Mixed 1-min / 5-min signed W per phase (L1/L2/L3). Gaps where phase samples are missing.';
                        } else {
                            echo 'Mixed 1-min / 5-min. Bands: self-sufficient / grid / surplus. Production and consumption in the tooltip.';
                        }
                        ?>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="metric-switch" role="group" aria-label="Chart view">
                        <button type="button" id="day-view-exchange" class="<?= $chartView === 'exchange' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'exchange' ? 'true' : 'false' ?>" onclick="setDayChartView('exchange')">Exchange</button>
                        <button type="button" id="day-view-balance" class="<?= $chartView === 'balance' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'balance' ? 'true' : 'false' ?>" onclick="setDayChartView('balance')">Balance</button>
                        <button type="button" id="day-view-classic" class="<?= $chartView === 'classic' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'classic' ? 'true' : 'false' ?>" onclick="setDayChartView('classic')">Classic</button>
                        <button type="button" id="day-view-phases" class="is-hidden <?= $chartView === 'phases' ? 'metric-on' : '' ?>" aria-pressed="<?= $chartView === 'phases' ? 'true' : 'false' ?>" onclick="setDayChartView('phases')">Phases</button>
                    </div>
                    <span id="explorerBatteryInactive" class="is-hidden inline-flex items-center rounded-lg border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">Battery inactive</span>
                    <!-- A32: day CSV of the visible series (built in the browser; ApexCharts toolbar CSV kept). -->
                    <button type="button" id="dayChartCsvBtn" class="inline-flex items-center justify-center w-7 h-7 rounded-lg border border-slate-200 text-slate-500 hover:text-slate-800 hover:bg-slate-50" title="Download CSV (full day, visible series)" aria-label="Download CSV" data-plant-slug="<?= hp_h(hp_export_plant_slug($hpSettings)) ?>" onclick="downloadDayChartCsv()">
                        <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                    </button>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Chart range">
                <?php foreach (hp_explorer_chart_presets() as $presetId => $preset): ?>
                    <?php $presetOn = !$explorerWindow['custom'] && $explorerWindow['preset'] === $presetId; ?>
                    <button type="button"
                            class="px-2.5 py-1 rounded-full text-[11px] font-semibold border explorer-preset <?= $presetOn ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200' ?>"
                            data-range="<?= htmlspecialchars($presetId, ENT_QUOTES, 'UTF-8') ?>"
                            onclick="setExplorerPreset('<?= htmlspecialchars($presetId, ENT_QUOTES, 'UTF-8') ?>')"><?= htmlspecialchars($preset['label'], ENT_QUOTES, 'UTF-8') ?></button>
                <?php endforeach; ?>
                <button type="button" id="explorerPanBack" class="nav-arrow" onclick="panExplorer(-1)" title="Previous day / pan back" aria-label="Pan back">
                    <i data-lucide="chevron-left" class="w-5 h-5"></i>
                </button>
                <button type="button" id="explorerPanFwd" class="nav-arrow" onclick="panExplorer(1)" title="Next day / pan forward" aria-label="Pan forward">
                    <i data-lucide="chevron-right" class="w-5 h-5"></i>
                </button>
                <button type="button" class="jump-btn" onclick="resetExplorerView()" title="1 day 00:00-23:59">Reset view</button>
                <span id="explorerWindowLabel" class="text-[11px] text-slate-500 font-mono ml-1"></span>
            </div>
            <div id="explorerBalanceLegend" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'balance' ? '' : 'is-hidden' ?>">
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?>"></span> Self-sufficient</span>
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"></span> Grid</span>
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"></span> Surplus</span>
                <span class="inline-flex items-center gap-1.5 text-slate-600 font-medium" title="Self-sufficient + Grid (tooltip)">
                    <span class="w-2.5 h-2.5 rounded-full inline-block" style="background:linear-gradient(90deg,<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?> 50%,<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?> 50%)"></span> Consumption
                </span>
                <span class="inline-flex items-center gap-1.5 text-slate-600 font-medium" title="Self-sufficient + Surplus (tooltip)">
                    <span class="w-2.5 h-2.5 rounded-full inline-block" style="background:linear-gradient(90deg,<?= htmlspecialchars($hpPalette['self'], ENT_QUOTES, 'UTF-8') ?> 50%,<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?> 50%)"></span> Production
                </span>
                <span class="js-batt-legend is-hidden inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></span> Battery</span>
                <span class="js-soc-legend is-hidden inline-flex items-center gap-1.5 font-medium" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"></span> SOC</span>
            </div>
            <div id="explorerExchangeLegend" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'exchange' ? '' : 'is-hidden' ?>">
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['grid'], ENT_QUOTES, 'UTF-8') ?>"></span> Grid</span>
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"></span> Surplus</span>
                <span class="js-batt-legend is-hidden inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></span> Battery (+ charge / - discharge)</span>
                <span class="js-soc-legend is-hidden inline-flex items-center gap-1.5 font-medium" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"></span> SOC</span>
            </div>
            <div id="explorerPhasesLegend" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'phases' ? '' : 'is-hidden' ?>">
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_sum'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="sum" checked> Grid total</label>
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_l1'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="l1" checked> L1</label>
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_l2'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="l2" checked> L2</label>
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['phase_l3'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="l3" checked> L3</label>
                <label class="js-batt-legend is-hidden inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="battery" checked> Battery</label>
                <label class="js-soc-legend is-hidden inline-flex items-center gap-1.5 font-medium cursor-pointer" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="soc" checked> SOC</label>
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="home"> Home</label>
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" style="color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="solar"> Solar</label>
                <label class="inline-flex items-center gap-1.5 font-medium cursor-pointer" title="Net injection to grid (export W)" style="color:<?= htmlspecialchars($hpPalette['surplus'], ENT_QUOTES, 'UTF-8') ?>"><input type="checkbox" class="rounded border-slate-300" data-hp-phase-series="surplus"> Surplus</label>
            </div>
            <div id="explorerPhasesEnergy" class="mt-1 flex flex-col gap-0.5 text-[11px] leading-snug text-slate-600 <?= $chartView === 'phases' ? '' : 'is-hidden' ?>"></div>
            <div id="explorerClassicLegend" class="flex flex-wrap items-center gap-3 text-xs <?= $chartView === 'classic' ? '' : 'is-hidden' ?>">
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['home'], ENT_QUOTES, 'UTF-8') ?>"></span> Home</span>
                <span class="inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['solar'], ENT_QUOTES, 'UTF-8') ?>"></span> Solar</span>
                <span class="js-batt-legend is-hidden inline-flex items-center gap-1.5 font-medium" style="color:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['battery'], ENT_QUOTES, 'UTF-8') ?>"></span> Battery</span>
                <span class="js-soc-legend is-hidden inline-flex items-center gap-1.5 font-medium" title="State of Charge (%)" style="color:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"><span class="w-2.5 h-2.5 rounded-full inline-block" style="background:<?= htmlspecialchars($hpPalette['soc'], ENT_QUOTES, 'UTF-8') ?>"></span> SOC</span>
            </div>
        </div>
        <div id="chart-intraday" class="w-full h-[400px]"></div>
    </div>

    <!-- A11: gas / water rate under the power explorer; same from/to window -->
    <div id="utility-explorer-card" class="card border-t-4 border-t-amber-500">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-2">
            <div>
                <h2 class="text-lg font-bold text-slate-900 flex items-center gap-2">
                    <i data-lucide="flame" class="w-5 h-5 text-amber-500" id="utilityExplorerIcon"></i>
                    <span id="utilityExplorerTitle">Gas rate</span>
                </h2>
                <p class="text-xs text-slate-400 mt-0.5">
                    Same window as the chart above. Instantaneous m³/h (P1), or Fluvius hour volumes for gas when P1 is missing.
                </p>
            </div>
            <div class="flex items-center gap-2">
                <div class="metric-switch" role="group" aria-label="Utility meter">
                    <button type="button" id="utility-metric-gas" class="metric-on" aria-pressed="true" onclick="setUtilityMetric('gas')">Gas</button>
                    <button type="button" id="utility-metric-water" class="is-hidden" aria-pressed="false" onclick="setUtilityMetric('water')">Water</button>
                </div>
                <!-- A32: day CSV of the gas/water series shown (built in the browser). -->
                <button type="button" id="utilityCsvBtn" class="inline-flex items-center justify-center w-7 h-7 rounded-lg border border-slate-200 text-slate-500 hover:text-slate-800 hover:bg-slate-50" title="Download CSV (full day, shown meter)" aria-label="Download CSV" data-plant-slug="<?= hp_h(hp_export_plant_slug($hpSettings)) ?>" onclick="downloadUtilityCsv()">
                    <i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i>
                </button>
            </div>
        </div>
        <!-- A33: own range chips; setUtilityPreset only refetches this card (Grid chart untouched). -->
        <div class="flex flex-wrap items-center gap-1.5 mb-2" role="group" aria-label="Gas and water range">
            <?php foreach (hp_explorer_chart_presets() as $presetId => $preset): ?>
                <?php $presetOn = !$explorerWindow['custom'] && $explorerWindow['preset'] === $presetId; ?>
                <button type="button"
                        class="px-2.5 py-1 rounded-full text-[11px] font-semibold border utility-preset <?= $presetOn ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-600 border-slate-200' ?>"
                        data-range="<?= htmlspecialchars($presetId, ENT_QUOTES, 'UTF-8') ?>"
                        onclick="setUtilityPreset('<?= htmlspecialchars($presetId, ENT_QUOTES, 'UTF-8') ?>')"><?= htmlspecialchars($preset['label'], ENT_QUOTES, 'UTF-8') ?></button>
            <?php endforeach; ?>
            <button type="button" id="utilityPanBack" class="nav-arrow" onclick="panUtility(-1)" title="Previous calendar day / pan back" aria-label="Pan back">
                <i data-lucide="chevron-left" class="w-5 h-5"></i>
            </button>
            <button type="button" id="utilityPanFwd" class="nav-arrow" onclick="panUtility(1)" title="Next calendar day / pan forward" aria-label="Pan forward">
                <i data-lucide="chevron-right" class="w-5 h-5"></i>
            </button>
            <button type="button" class="jump-btn" onclick="resetUtilityView()" title="1 day 00:00-23:59">Reset view</button>
            <!-- A33: window timestamps (same format as the Grid label); data source is in the tooltip. -->
            <span id="utilityWindowLabel" class="text-[11px] text-slate-500 font-mono ml-1"></span>
        </div>
        <div id="chart-utility" class="w-full h-[220px]"></div>
    </div>

    <div class="card border-t-4 border-t-indigo-500">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-4">
            <div>
                <h2 class="text-lg font-bold text-slate-900 flex items-center gap-2">
                    <i data-lucide="layers" class="w-5 h-5 text-indigo-500"></i> Two-Day Overlay
                </h2>
                <p class="text-xs text-slate-400">Defaults: yesterday vs 2 days ago - type or use the calendar icon</p>
            </div>
            <div class="flex flex-wrap items-center gap-3 bg-slate-50 p-2 rounded-xl border border-slate-100">
                <div class="flex items-center gap-1.5">
                    <span class="w-2.5 h-2.5 rounded-full bg-indigo-500"></span>
                    <div class="date-wrap relative">
                        <input type="text" id="compareText1" inputmode="numeric" placeholder="YYYY-MM-DD" maxlength="10"
                               value="<?= htmlspecialchars($defaultCompare1) ?>" autocomplete="off" spellcheck="false">
                        <input type="date" id="comparePicker1" class="date-native" value="<?= htmlspecialchars($defaultCompare1) ?>" tabindex="-1" aria-hidden="true">
                        <button type="button" class="date-icon-btn" title="Open calendar" aria-label="Open calendar"
                                onclick="openDatePicker('comparePicker1')">
                            <i data-lucide="calendar" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>
                <span class="text-slate-400 text-xs font-bold uppercase">VS</span>
                <div class="flex items-center gap-1.5">
                    <span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span>
                    <div class="date-wrap relative">
                        <input type="text" id="compareText2" inputmode="numeric" placeholder="YYYY-MM-DD" maxlength="10"
                               value="<?= htmlspecialchars($defaultCompare2) ?>" autocomplete="off" spellcheck="false">
                        <input type="date" id="comparePicker2" class="date-native" value="<?= htmlspecialchars($defaultCompare2) ?>" tabindex="-1" aria-hidden="true">
                        <button type="button" class="date-icon-btn" title="Open calendar" aria-label="Open calendar"
                                onclick="openDatePicker('comparePicker2')">
                            <i data-lucide="calendar" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div id="chart-compare" class="w-full h-[400px]"></div>
    </div>

</div>

<script>
    lucide.createIcons();

    const TODAY_ISO = <?= json_encode($today) ?>;
    const HP = <?= json_encode($hpPalette, JSON_UNESCAPED_SLASHES) ?>;

    let chartIntraday = null;
    let chartCompare = null;
    /** @type {{min: string|null, max: string|null}} */
    let dayRange = { min: null, max: null };

    /**
     * Dense 288-point time axes: label whole hours only.
     * Resolve numeric index -> category (Apex sometimes passes the index).
     */
    function hourOnlyLabel(val, opts) {
        let s = val;
        if (typeof val === 'number') {
            const cats = (opts && opts.w && opts.w.config && opts.w.config.xaxis && opts.w.config.xaxis.categories) || [];
            s = cats[val] != null ? cats[val] : '';
        }
        if (typeof s !== 'string') return '';
        return s.endsWith(':00') ? s : '';
    }

    const timeAxisLabels = {
        rotate: 0,
        rotateAlways: false,
        hideOverlappingLabels: true,
        showDuplicates: false,
        trim: false,
        style: { colors: '#94a3b8', fontSize: '10px' },
        formatter: hourOnlyLabel
    };

    /**
     * Custom tooltip: Apex reuses blanked axis labels for the title when hourOnlyLabel
     * returns '' for non-:00 ticks. Always read HH:MM from config.categories.
     */
    function pacTooltip(opts) {
        const cats = (opts.w && opts.w.config && opts.w.config.xaxis && opts.w.config.xaxis.categories) || [];
        const i = opts.dataPointIndex;
        const time = (i != null && cats[i] != null) ? String(cats[i]) : '';
        const series = opts.w.config.series || [];
        const colors = opts.w.globals.colors || [];
        let rows = '';
        for (let s = 0; s < series.length; s++) {
            const raw = opts.series[s][i];
            if (raw == null) continue;
            const name = series[s].name || '';
            const color = colors[s] || '#64748b';
            rows += '<div class="apexcharts-tooltip-series-group" style="display:flex;align-items:center;gap:6px;padding:2px 0">'
                + '<span style="width:8px;height:8px;border-radius:50%;background:' + color + ';flex-shrink:0"></span>'
                + '<span style="font-size:12px;color:#0f172a"><strong>' + name + ':</strong> '
                + Math.round(Number(raw)) + ' W</span></div>';
        }
        return '<div class="apexcharts-tooltip-title" style="font-family:inherit;font-size:12px;margin-bottom:4px">'
            + (time ? ('Time: ' + time) : '')
            + '</div>' + rows;
    }

    const baseChartOptions = {
        chart: { toolbar: { show: true }, zoom: { enabled: true }, animations: { enabled: false } },
        dataLabels: { enabled: false },
        stroke: { curve: 'smooth', width: 2 },
        xaxis: { type: 'category', labels: timeAxisLabels },
        yaxis: { labels: { style: { colors: '#94a3b8', fontSize: '10px' } } },
        grid: { borderColor: '#f1f5f9', strokeDashArray: 4 }
    };

    function isValidIsoDate(s) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return false;
        return !Number.isNaN(Date.parse(s + 'T12:00:00'));
    }

    function openDatePicker(pickerId) {
        const el = document.getElementById(pickerId);
        if (!el) return;
        try {
            if (typeof el.showPicker === 'function') {
                el.showPicker();
                return;
            }
        } catch (e) {
        }
        el.focus();
        el.click();
    }

    function bindDateField(textId, pickerId, onValid) {
        const text = document.getElementById(textId);
        const picker = document.getElementById(pickerId);
        picker.addEventListener('change', () => {
            text.value = picker.value;
            if (isValidIsoDate(picker.value)) onValid(picker.value);
        });
        ['input', 'change', 'blur'].forEach((ev) => {
            text.addEventListener(ev, () => {
                const v = text.value.trim();
                if (isValidIsoDate(v)) {
                    picker.value = v;
                    onValid(v);
                }
            });
        });
    }

    function addDaysIso(iso, delta) {
        const t = new Date(iso + 'T12:00:00');
        t.setDate(t.getDate() + delta);
        const y = t.getFullYear();
        const m = String(t.getMonth() + 1).padStart(2, '0');
        const d = String(t.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    }

    let dayChartView = <?= json_encode($chartView) ?>;
    let explorerStart = <?= (int)$explorerWindow['start'] ?>;
    let explorerEnd = <?= (int)$explorerWindow['end'] ?>;
    let explorerPreset = <?= json_encode($explorerWindow['preset']) ?>;
    /** Rolling preset lengths in seconds (shared by the power explorer and the gas/water card). */
    const EXPLORER_PRESET_SECONDS = {
        '15m': 15 * 60,
        '1h': 3600,
        '2h': 2 * 3600,
        '6h': 6 * 3600,
        '24h': 24 * 3600,
        '7d': 7 * 24 * 3600
    };
    let explorerCustom = <?= $explorerWindow['custom'] ? 'true' : 'false' ?>;
    /** Visible drag-zoom in ms, or null when the chart shows the loaded window. */
    let explorerZoomMs = null;
    let explorerDayMode = <?= !empty($explorerWindow['day_mode']) ? 'true' : 'false' ?>;
    let explorerPayload = null;
    /** @type {'gas'|'water'} */
    let utilityMetric = 'gas';
    /** @type {{start: number, end: number, preset: string, utility: object}|null} gas/water card payload (A33) */
    let utilityPayload = null;
    /** Gas/water card window (seconds). Independent of the power explorer window. */
    let utilityStart = 0;
    let utilityEnd = 0;
    let utilityChart = null;
    /** @type {{min: string|null, max: string|null}} */
    let explorerDayBounds = { min: null, max: null };
    // A30: Y snap + arrows. Refit only when the time window changes (not on mode switch).
    const explorerYScale = typeof hpCreateYScaleState === 'function' ? hpCreateYScaleState() : { windowKey: null, fitted: null, offset: 0, beginPaint: function () { return true; }, setFitted: function (f) { this.fitted = f; }, nudge: function () { return false; } };
    const utilityYScale = typeof hpCreateYScaleState === 'function' ? hpCreateYScaleState() : { windowKey: null, fitted: null, offset: 0, beginPaint: function () { return true; }, setFitted: function (f) { this.fitted = f; }, nudge: function () { return false; } };
    const compareYScale = typeof hpCreateYScaleState === 'function' ? hpCreateYScaleState() : { windowKey: null, fitted: null, offset: 0, beginPaint: function () { return true; }, setFitted: function (f) { this.fitted = f; }, nudge: function () { return false; } };
    // A31: Phases series visibility (localStorage + checkbox legend).
    const phasesSeriesStorageKey = 'hp.phases.series.analytics';
    let phasesSeriesPrefs = typeof hpLoadPhasesSeriesPrefs === 'function'
        ? hpLoadPhasesSeriesPrefs(phasesSeriesStorageKey)
        : { sum: true, l1: true, l2: true, l3: true, battery: true, soc: true, home: false, solar: false, surplus: false };
    let phasesSeriesBound = false;

    function chartQueryTime(sec) {
        const d = new Date(sec * 1000);
        const p = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
            + 'T' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
    }

    /** Local YYYY-MM-DD for a unix second. */
    function localYmdFromSec(sec) {
        const d = new Date(sec * 1000);
        const p = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    }

    /**
     * Local calendar-day bounds (DST-aware via Date): midnight .. next midnight - 1s.
     * @returns {{start: number, end: number, ymd: string}}
     */
    function localCalendarDayBounds(ymd) {
        const parts = String(ymd).split('-');
        const y = Number(parts[0]);
        const m = Number(parts[1]);
        const day = Number(parts[2]);
        const startMs = new Date(y, m - 1, day, 0, 0, 0, 0).getTime();
        const endMs = new Date(y, m - 1, day + 1, 0, 0, 0, 0).getTime() - 1000;
        return {
            start: Math.floor(startMs / 1000),
            end: Math.floor(endMs / 1000),
            ymd: ymd
        };
    }

    function shiftLocalYmd(ymd, direction) {
        const parts = String(ymd).split('-');
        const y = Number(parts[0]);
        const m = Number(parts[1]);
        const day = Number(parts[2]);
        const d = new Date(y, m - 1, day + (direction >= 0 ? 1 : -1), 12, 0, 0, 0);
        return localYmdFromSec(Math.floor(d.getTime() / 1000));
    }

    function updateExplorerPanButtons() {
        const back = document.getElementById('explorerPanBack');
        const fwd = document.getElementById('explorerPanFwd');
        if (!back || !fwd) return;
        if (!explorerDayMode) {
            back.disabled = false;
            fwd.disabled = false;
            back.title = 'Pan back one window';
            fwd.title = 'Pan forward one window';
            return;
        }
        const ymd = localYmdFromSec(explorerStart);
        const atFirst = !!(explorerDayBounds.min && ymd <= explorerDayBounds.min);
        const atToday = ymd >= TODAY_ISO;
        back.disabled = atFirst;
        fwd.disabled = atToday;
        back.title = atFirst ? 'First day in database' : 'Previous calendar day';
        fwd.title = atToday ? 'Already on today' : 'Next calendar day';
    }

    /**
     * Remember a drag-zoom that is narrower than the loaded window.
     * A zoom that matches the loaded window clears the memory.
     *
     * @returns {void}
     */
    function noteExplorerZoomFromChart() {
        if (!chartIntraday || !chartIntraday.w || !chartIntraday.w.globals) {
            return;
        }
        const min = Number(chartIntraday.w.globals.minX);
        const max = Number(chartIntraday.w.globals.maxX);
        const full0 = explorerStart * 1000;
        const full1 = explorerEnd * 1000;
        if (!Number.isFinite(min) || !Number.isFinite(max) || max <= min) {
            explorerZoomMs = null;
            return;
        }
        if (Math.abs(min - full0) < 2000 && Math.abs(max - full1) < 2000) {
            explorerZoomMs = null;
            return;
        }
        explorerZoomMs = { start: min, end: max };
    }

    /**
     * @returns {{start: number, end: number}} milliseconds
     */
    function explorerVisibleMs() {
        noteExplorerZoomFromChart();
        if (explorerZoomMs) {
            return explorerZoomMs;
        }
        return { start: explorerStart * 1000, end: explorerEnd * 1000 };
    }

    /**
     * Raw series for one Phases checkbox, nulls kept so a gap adds no energy.
     *
     * @param {string} key
     * @returns {Array<{x: number, y: number|null}>}
     */
    function phaseSeriesForEnergy(key) {
        const data = explorerPayload || {};
        const ph = data.phases || {};
        const classic = data.classic || {};
        if (key === 'sum' && typeof hpPhaseSumWithGaps === 'function') {
            return hpPhaseSumWithGaps(ph.l1, ph.l2, ph.l3);
        }
        if (key === 'l1' || key === 'l2' || key === 'l3') {
            return ph[key] || [];
        }
        if (key === 'battery') {
            return data.battery || [];
        }
        if (key === 'soc') {
            return data.soc || [];
        }
        if (key === 'home') {
            return classic.home || [];
        }
        if (key === 'solar') {
            return classic.solar || [];
        }
        if (key === 'surplus' && typeof hpSurplusWithGaps === 'function') {
            return hpSurplusWithGaps(classic.grid);
        }
        return [];
    }

    /**
     * One sentence per checked Phases series, under the checkbox row.
     *
     * @param {number} startMs
     * @param {number} endMs
     * @returns {void}
     */
    function paintPhasesEnergy(startMs, endMs) {
        const host = document.getElementById('explorerPhasesEnergy');
        if (!host) {
            return;
        }
        host.textContent = '';
        if (dayChartView !== 'phases' || typeof hpFormatSplitBody !== 'function') {
            return;
        }
        const root = document.getElementById('explorerPhasesLegend');
        const chip = (!explorerCustom && explorerPreset && typeof hpPhasesChipLabel === 'function')
            ? hpPhasesChipLabel(explorerPreset)
            : '';
        const range = typeof hpFmtExplorerRange === 'function'
            ? hpFmtExplorerRange(startMs, endMs)
            : '';
        const specs = [
            { key: 'sum', name: 'Grid total', kind: 'split', pos: 'withdrawn', neg: 'injected' },
            { key: 'l1', name: 'L1', kind: 'split', pos: 'withdrawn', neg: 'injected' },
            { key: 'l2', name: 'L2', kind: 'split', pos: 'withdrawn', neg: 'injected' },
            { key: 'l3', name: 'L3', kind: 'split', pos: 'withdrawn', neg: 'injected' },
            { key: 'battery', name: 'Battery', kind: 'split', pos: 'charged', neg: 'discharged' },
            { key: 'soc', name: 'SOC', kind: 'soc' },
            { key: 'home', name: 'Home', kind: 'positive', word: 'used' },
            { key: 'solar', name: 'Solar', kind: 'positive', word: 'generated' },
            { key: 'surplus', name: 'Surplus', kind: 'positive', word: 'injected' }
        ];
        for (let i = 0; i < specs.length; i++) {
            const spec = specs[i];
            const input = root
                ? root.querySelector('input[data-hp-phase-series="' + spec.key + '"]')
                : null;
            if (!input || !input.checked) {
                continue;
            }
            const label = input.closest('label');
            if (label && label.classList.contains('is-hidden')) {
                continue;
            }
            const points = phaseSeriesForEnergy(spec.key);
            let body = '';
            if (spec.kind === 'soc' && typeof hpSocRunTotals === 'function') {
                const runs = hpSocRunTotals(points, startMs, endMs);
                body = hpFormatSplitBody(runs.charge, runs.discharge, 'charged', 'discharged', 'pct');
            } else if (spec.kind === 'positive' && typeof hpTrapezoidKwh === 'function') {
                const energy = hpTrapezoidKwh(points, startMs, endMs, 'positive');
                body = hpFormatSplitBody(energy.pos, 0, spec.word, spec.word, 'kwh');
            } else if (typeof hpTrapezoidKwh === 'function') {
                const energy = hpTrapezoidKwh(points, startMs, endMs, 'split');
                body = hpFormatSplitBody(energy.pos, energy.neg, spec.pos, spec.neg, 'kwh');
            }
            const parts = [spec.name, range];
            if (chip) {
                parts.push(chip);
            }
            parts.push(body);
            const row = document.createElement('div');
            row.textContent = parts.join(', ');
            host.appendChild(row);
        }
    }

    /**
     * Toolbar range text for all four views, plus Phases energy lines.
     *
     * @returns {void}
     */
    function refreshExplorerRangeAndEnergy() {
        const vis = explorerVisibleMs();
        const label = document.getElementById('explorerWindowLabel');
        if (label) {
            label.textContent = typeof hpFmtExplorerRange === 'function'
                ? hpFmtExplorerRange(vis.start, vis.end)
                : (hpFmtDateTime(vis.start) + ' -> ' + hpFmtDateTime(vis.end));
        }
        paintPhasesEnergy(vis.start, vis.end);
    }

    function syncExplorerUrl() {
        const url = new URL(window.location.href);
        url.searchParams.delete('date');
        if (dayChartView === 'classic' || dayChartView === 'balance' || dayChartView === 'phases') {
            url.searchParams.set('view', dayChartView);
        } else {
            url.searchParams.delete('view');
        }
        if (explorerDayMode) {
            url.searchParams.delete('from');
            url.searchParams.delete('to');
            url.searchParams.delete('range');
            const ymd = localYmdFromSec(explorerStart);
            if (!explorerCustom && explorerPreset === 'today') {
                // Default Today: omit range/date.
            } else {
                url.searchParams.set('date', ymd);
            }
        } else if (explorerCustom) {
            url.searchParams.delete('range');
            url.searchParams.set('from', chartQueryTime(explorerStart));
            url.searchParams.set('to', chartQueryTime(explorerEnd));
        } else {
            url.searchParams.delete('from');
            url.searchParams.delete('to');
            if (explorerPreset && explorerPreset !== 'today') {
                url.searchParams.set('range', explorerPreset);
            } else {
                url.searchParams.delete('range');
            }
        }
        window.history.replaceState({}, '', url.pathname + url.search);
        document.querySelectorAll('.explorer-preset').forEach((btn) => {
            const on = !explorerCustom && btn.getAttribute('data-range') === explorerPreset;
            btn.classList.toggle('bg-slate-800', on);
            btn.classList.toggle('text-white', on);
            btn.classList.toggle('border-slate-800', on);
            btn.classList.toggle('bg-white', !on);
            btn.classList.toggle('text-slate-600', !on);
            btn.classList.toggle('border-slate-200', !on);
        });
        refreshExplorerRangeAndEnergy();
        updateExplorerPanButtons();
    }

    /**
     * A32: CSV of the gas or water rate shown in the utility card, for the full local calendar day
     * of the card's window end. Uses ajax=utility (own window, A33).
     * Blank cell = no sample (no zero-fill).
     * @returns {Promise<void>}
     */
    async function downloadUtilityCsv() {
        const btn = document.getElementById('utilityCsvBtn');
        // Day = calendar day of the card's window end (A33: card has its own window).
        const ymd = localYmdFromSec(utilityEnd);
        const bounds = localCalendarDayBounds(ymd);
        const params = new URLSearchParams();
        params.set('ajax', 'utility');
        params.set('from', chartQueryTime(bounds.start));
        params.set('to', chartQueryTime(bounds.end));
        try {
            const res = await fetch('analytics.php?' + params.toString());
            const data = await res.json();
            if (data.error) {
                alert('CSV export failed: ' + String(data.error));
                return;
            }
            const isGas = utilityMetric !== 'water';
            const util = data.utility || null;
            const wrap = util ? (isGas ? util.gas : util.water) : null;
            const pairs = wrap && Array.isArray(wrap.points) ? wrap.points : [];
            if (!wrap || wrap.source === 'none' || !pairs.length) {
                alert('No ' + (isGas ? 'gas' : 'water') + ' samples for this day.');
                return;
            }
            const header = isGas ? 'Gas (m3/h)' : 'Water (m3/h)';
            const slug = btn && btn.dataset.plantSlug ? btn.dataset.plantSlug : '';
            const fileName = (isGas ? 'gas' : 'water') + '_day_' + (slug !== '' ? slug + '_' : '') + ymd.replace(/-/g, '') + '.csv';
            // Server points are [ms, value|null] pairs; map to the {x, y} shape the CSV builder reads.
            hpCsvDownload(fileName, [{
                header: header,
                points: pairs.map(function (p) { return { x: p[0], y: p[1] }; })
            }]);
        } catch (err) {
            console.error('utility CSV export failed', err);
            alert('CSV export failed. See console.');
        }
    }

    function explorerHasPhaseData(payload) {
        if (payload && payload.has_phases === true) {
            return true;
        }
        const ph = payload && payload.phases ? payload.phases : null;
        if (!ph) {
            return false;
        }
        const keys = ['l1', 'l2', 'l3'];
        for (let k = 0; k < keys.length; k++) {
            const arr = ph[keys[k]] || [];
            for (let i = 0; i < arr.length; i++) {
                const p = arr[i];
                if (p && p.y !== null && p.y !== undefined && Number.isFinite(Number(p.y))) {
                    return true;
                }
            }
        }
        return false;
    }

    function updateDayViewChrome() {
        const balBtn = document.getElementById('day-view-balance');
        const clsBtn = document.getElementById('day-view-classic');
        const exBtn = document.getElementById('day-view-exchange');
        const phBtn = document.getElementById('day-view-phases');
        const hasPh = explorerHasPhaseData(explorerPayload);
        if (phBtn) {
            phBtn.classList.toggle('is-hidden', !hasPh);
            phBtn.classList.toggle('metric-on', dayChartView === 'phases');
            phBtn.setAttribute('aria-pressed', dayChartView === 'phases' ? 'true' : 'false');
        }
        if (balBtn && clsBtn && exBtn) {
            balBtn.classList.toggle('metric-on', dayChartView === 'balance');
            clsBtn.classList.toggle('metric-on', dayChartView === 'classic');
            exBtn.classList.toggle('metric-on', dayChartView === 'exchange');
            balBtn.setAttribute('aria-pressed', dayChartView === 'balance' ? 'true' : 'false');
            clsBtn.setAttribute('aria-pressed', dayChartView === 'classic' ? 'true' : 'false');
            exBtn.setAttribute('aria-pressed', dayChartView === 'exchange' ? 'true' : 'false');
        }
        const title = document.getElementById('dayChartTitleText');
        const blurb = document.getElementById('dayChartBlurb');
        if (title) {
            if (dayChartView === 'exchange') title.textContent = 'Grid exchange';
            else if (dayChartView === 'classic') title.textContent = 'Power History';
            else if (dayChartView === 'phases') title.textContent = 'Phase power';
            else title.textContent = 'Energy Balance';
        }
        if (blurb) {
            if (dayChartView === 'exchange') {
                blurb.textContent = 'Mixed 1-min / 5-min signed net. Above 0 = from grid, below 0 = surplus to grid.';
            } else if (dayChartView === 'classic') {
                blurb.textContent = 'Mixed 1-min / 5-min solar / home profile for the selected window.';
            } else if (dayChartView === 'phases') {
                blurb.textContent = 'Mixed 1-min / 5-min signed W per phase (L1/L2/L3). Gaps where phase samples are missing.';
            } else {
                blurb.textContent = 'Mixed 1-min / 5-min. Bands: self-sufficient / grid / surplus. Production and consumption in the tooltip.';
            }
        }
        const balLeg = document.getElementById('explorerBalanceLegend');
        const exLeg = document.getElementById('explorerExchangeLegend');
        const phLeg = document.getElementById('explorerPhasesLegend');
        const clsLeg = document.getElementById('explorerClassicLegend');
        if (balLeg) balLeg.classList.toggle('is-hidden', dayChartView !== 'balance');
        if (exLeg) exLeg.classList.toggle('is-hidden', dayChartView !== 'exchange');
        if (phLeg) phLeg.classList.toggle('is-hidden', dayChartView !== 'phases');
        const phEnergy = document.getElementById('explorerPhasesEnergy');
        if (phEnergy) phEnergy.classList.toggle('is-hidden', dayChartView !== 'phases');
        if (clsLeg) clsLeg.classList.toggle('is-hidden', dayChartView !== 'classic');
        paintExplorerBatteryChrome(explorerPayload);
    }

    /**
     * B1b: show Battery/SOC legend bits and the inactive chip from explorer payload.
     *
     * @param {object|null} payload
     */
    function paintExplorerBatteryChrome(payload) {
        const hasBatt = !!(payload && payload.has_battery);
        const inactive = !!(payload && payload.battery_inactive);
        const chip = document.getElementById('explorerBatteryInactive');
        if (chip) {
            chip.classList.toggle('is-hidden', !(hasBatt && inactive));
        }
        document.querySelectorAll('.js-batt-legend, .js-soc-legend').forEach(function (el) {
            el.classList.toggle('is-hidden', !hasBatt);
        });
        // Keep Phases checkbox checked state after show/hide of Battery/SOC labels.
        const phRoot = document.getElementById('explorerPhasesLegend');
        if (phRoot && typeof hpApplyPhasesSeriesToDom === 'function') {
            hpApplyPhasesSeriesToDom(phRoot, phasesSeriesPrefs);
        }
    }

    /**
     * A31: sync Phases checkboxes from localStorage; on change save + refit Y + re-render.
     *
     * @returns {void}
     */
    function bindPhasesSeriesCheckboxes() {
        const root = document.getElementById('explorerPhasesLegend');
        if (!root || phasesSeriesBound) {
            return;
        }
        phasesSeriesBound = true;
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
                explorerYScale.fitted = null;
                explorerYScale.offset = 0;
                if (dayChartView === 'phases' && explorerPayload) {
                    renderExplorerChart();
                }
            });
        }
    }

    /**
     * Omit null / non-finite y (Apex blanks bipolar lines peppered with nulls).
     *
     * @param {Array<{x:number,y:number|null}>|null|undefined} points
     * @returns {Array<{x:number,y:number}>}
     */
    function finiteXyBattery(points) {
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

    /**
     * Append Battery (W, L6) + SOC (% secondary axis) to explorer Apex options.
     *
     * @param {object} options
     * @param {object} data explorer payload
     * @param {{battery?: boolean, soc?: boolean}|null|undefined} flags When set, gate Battery/SOC (A31 Phases).
     * @returns {object}
     */
    function appendBatterySocSeries(options, data, flags) {
        if (!options || !data || !data.has_battery) {
            return options;
        }
        const wantBatt = !flags || flags.battery !== false;
        const wantSoc = !flags || flags.soc !== false;
        if (!wantBatt && !wantSoc) {
            return options;
        }
        const battPts = wantBatt ? finiteXyBattery(data.battery) : [];
        const socPts = wantSoc ? finiteXyBattery(data.soc) : [];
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
        // Apex mixed: chart.type must be line + per-series type. Battery/SOC use
        // stroke-only area (line type often marker-only here). Axis: chart_yaxis.js.
        const wasArea = !!(options.chart && options.chart.type === 'area');
        const wasStacked = !!(options.chart && options.chart.stacked);
        if (!options.chart) {
            options.chart = {};
        }
        options.chart.type = 'line';
        // Preserve existing stroke widths / fill opacities when present.
        const prevStroke = (options.stroke && options.stroke.width);
        const prevFill = (options.fill && options.fill.opacity);
        for (let i = 0; i < n0; i++) {
            const s = options.series[i];
            if (s) {
                delete s.yaxisIndex;
                if (!s.type) {
                    // Bands stay area; classic/phase lines stay line.
                    if (wasArea || s.name === 'Sum' || s.name === 'Grid total' || s.name === 'Self-sufficient'
                        || s.name === 'Grid' || s.name === 'Surplus') {
                        s.type = 'area';
                    } else {
                        s.type = 'line';
                    }
                } else if (wasArea && s.type !== 'line') {
                    s.type = 'area';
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
        // Apex mixed: type:line often paints markers only (no path) beside area bands.
        // Stroke-only area (fill opacity 0) draws a continuous line. Own stack group so
        // Balance stacked bands are not polluted by Battery W.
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
            type: 'solid',
            opacity: fillOp
        });
        options.markers = { size: 0, hover: { sizeOffset: 2 } };
        if (!options.plotOptions) {
            options.plotOptions = {};
        }
        options.plotOptions.area = Object.assign({}, options.plotOptions.area || {}, {
            fillTo: 'origin'
        });
        const yLeft = Array.isArray(options.yaxis) ? options.yaxis[0] : options.yaxis;
        const ySoc = {
            opposite: true,
            min: 0,
            max: 100,
            tickAmount: 5,
            labels: {
                formatter: function (val) {
                    if (val === null || val === undefined || !Number.isFinite(Number(val))) return '';
                    return Number(val).toFixed(0) + '%';
                },
                style: { fontSize: '10px', colors: HP.soc }
            },
            title: {
                text: 'SOC %',
                style: { color: HP.soc, fontSize: '11px' }
            }
        };
        if (socPts.length) {
            // Placeholder; hpApplyExplorerPowerYAxis expands to one yaxis per series.
            options.yaxis = [yLeft || {}, ySoc];
            decorateSocTooltip(options);
        } else if (yLeft) {
            options.yaxis = yLeft;
        }
        return options;
    }

    /**
     * Apex shared tooltip: SOC uses %, power series keep W.
     *
     * @param {object} options
     * @returns {void}
     */
    function decorateSocTooltip(options) {
        if (!options.tooltip) {
            options.tooltip = {};
        }
        // Custom HTML tooltips (Balance / Phases) already build their own body.
        if (typeof options.tooltip.custom === 'function') {
            return;
        }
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
                if (seriesName === 'SOC') {
                    return 'State of Charge (%)';
                }
                return seriesName;
            }
        };
    }

    /**
     * HTML title= on Apex SOC axis title after paint.
     *
     * @param {Element|null} host
     * @returns {void}
     */
    function tagSocAxisTitle(host) {
        if (!host) {
            return;
        }
        const nodes = host.querySelectorAll('.apexcharts-yaxis-title-text');
        for (let i = 0; i < nodes.length; i++) {
            const el = nodes[i];
            const t = (el.textContent || '').replace(/\s+/g, ' ').trim();
            if (t === 'SOC %' || t.indexOf('SOC') === 0) {
                el.setAttribute('title', 'State of Charge (%)');
            }
        }
    }

    /**
     * Append Battery / SOC rows to a custom Apex tooltip body (by series name).
     *
     * @param {object} w Apex w
     * @param {number} dataPointIndex
     * @returns {string} HTML fragment
     */
    function batterySocTooltipRows(w, dataPointIndex) {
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

    /**
     * A32: CSV of the visible Explorer series for the full local calendar day.
     * Uses the same series builders as the chart (exchangeNetPoints / splitSignedNet / hpNetInjectionXy).
     * Format: UTF-8 BOM, ';' delimiter, ',' decimals, 'YYYY-MM-DD HH:MM:SS' local timestamp, blank = gap.
     */

    /**
     * Column list for the active Explorer view, mirroring the chart's visible series.
     * @param {object} data explorer ajax payload (same shape the chart renders)
     * @param {string} view exchange | balance | classic | phases
     * @returns {Array<{header: string, points: Array<{x: number, y: *}>}>}
     */
    function dayCsvColumns(data, view) {
        const bal = data.balance || {};
        const classic = data.classic || {};
        const cols = [];
        const addBattery = function () {
            if (!data.has_battery) return;
            cols.push({ header: 'Battery (W)', points: data.battery || [] });
            cols.push({ header: 'SOC (%)', points: data.soc || [] });
        };
        if (view === 'exchange') {
            const split = splitSignedNet(exchangeNetPoints(classic.grid, bal));
            cols.push({ header: 'Grid (W)', points: split.grid });
            cols.push({ header: 'Surplus (W)', points: split.surplus });
            addBattery();
        } else if (view === 'balance') {
            cols.push({ header: 'Self-sufficient (W)', points: bal.self_sufficient || [] });
            cols.push({ header: 'Grid (W)', points: bal.grid || [] });
            cols.push({ header: 'Surplus (W)', points: bal.surplus || [] });
            addBattery();
        } else if (view === 'classic') {
            cols.push({ header: 'Home (W)', points: classic.home || [] });
            cols.push({ header: 'Solar (W)', points: classic.solar || [] });
            addBattery();
        } else {
            // Phases: only the series whose checkbox is on, same as the chart.
            const ph = data.phases || {};
            const on = function (key) {
                const el = document.querySelector('input[data-hp-phase-series="' + key + '"]');
                return !!(el && el.checked);
            };
            if (on('sum')) {
                // Grid total = L1+L2+L3 at each x where all three phases are present.
                const byX = new Map();
                ['l1', 'l2', 'l3'].forEach(function (k) {
                    (ph[k] || []).forEach(function (p) {
                        if (!p || p.x === null || p.x === undefined) return;
                        const x = Number(p.x);
                        if (!byX.has(x)) byX.set(x, {});
                        byX.get(x)[k] = p.y;
                    });
                });
                const sumPts = [];
                byX.forEach(function (m, x) {
                    if (Number.isFinite(Number(m.l1)) && Number.isFinite(Number(m.l2)) && Number.isFinite(Number(m.l3))) {
                        sumPts.push({ x: x, y: Number(m.l1) + Number(m.l2) + Number(m.l3) });
                    }
                });
                cols.push({ header: 'Grid total (W)', points: sumPts });
            }
            if (on('l1')) cols.push({ header: 'L1 (W)', points: ph.l1 || [] });
            if (on('l2')) cols.push({ header: 'L2 (W)', points: ph.l2 || [] });
            if (on('l3')) cols.push({ header: 'L3 (W)', points: ph.l3 || [] });
            if (on('home')) cols.push({ header: 'Home (W)', points: classic.home || [] });
            if (on('solar')) cols.push({ header: 'Solar (W)', points: classic.solar || [] });
            if (on('surplus')) {
                const inj = typeof hpNetInjectionXy === 'function' ? hpNetInjectionXy(classic.grid || []) : [];
                cols.push({ header: 'Surplus (W)', points: inj });
            }
            if (data.has_battery) {
                if (on('battery')) cols.push({ header: 'Battery (W)', points: data.battery || [] });
                if (on('soc')) cols.push({ header: 'SOC (%)', points: data.soc || [] });
            }
        }
        return cols;
    }

    /**
     * A32: download the full local calendar day of the current Explorer window, visible series only.
     * Fetches the day from the server (the window may be a shorter preset).
     * @returns {Promise<void>}
     */
    async function downloadDayChartCsv() {
        const btn = document.getElementById('dayChartCsvBtn');
        // Day = calendar day of the window end (same rule as Weather; equals the day for Today / ?date=).
        const ymd = localYmdFromSec(explorerEnd);
        const bounds = localCalendarDayBounds(ymd);
        const view = (dayChartView === 'classic' || dayChartView === 'balance' || dayChartView === 'phases')
            ? dayChartView
            : 'exchange';
        const params = new URLSearchParams();
        params.set('ajax', 'explorer');
        params.set('from', chartQueryTime(bounds.start));
        params.set('to', chartQueryTime(bounds.end));
        params.set('view', view);
        try {
            const res = await fetch('analytics.php?' + params.toString());
            const data = await res.json();
            if (data.error) {
                alert('CSV export failed: ' + String(data.error));
                return;
            }
            const cols = dayCsvColumns(data, view);
            if (!cols.length) {
                alert('No visible series to export.');
                return;
            }
            const slug = btn && btn.dataset.plantSlug ? btn.dataset.plantSlug : '';
            const fileName = 'energy_day_' + (slug !== '' ? slug + '_' : '') + ymd.replace(/-/g, '') + '.csv';
            hpCsvDownload(fileName, cols);
        } catch (err) {
            console.error('day CSV export failed', err);
            alert('CSV export failed. See console.');
        }
    }

    function setDayChartView(view) {
        let next = 'exchange';
        if (view === 'classic') next = 'classic';
        else if (view === 'balance') next = 'balance';
        else if (view === 'exchange') next = 'exchange';
        else if (view === 'phases' && explorerHasPhaseData(explorerPayload)) next = 'phases';
        if (next === dayChartView) {
            return;
        }
        dayChartView = next;
        updateDayViewChrome();
        syncExplorerUrl();
        // A29 P3: payload is view-slimmed - refetch series for the new mode.
        // loadExplorer clears X zoom (mode switch = lock 10).
        loadExplorer();
    }

    /**
     * Split signed net into Grid (>=0) and Surplus (<=0).
     * Null / non-finite points are omitted (not kept as gap markers): Apex area
     * charts often render blank when a bipolar series is peppered with nulls,
     * which happens on solar-filled history days where many 5-min slots have
     * solar but no grid. Balance already skips those slots; Exchange must too.
     */
    function splitSignedNet(points) {
        const grid = [];
        const surplus = [];
        if (!Array.isArray(points)) {
            return { grid: grid, surplus: surplus };
        }
        for (let i = 0; i < points.length; i++) {
            const p = points[i];
            if (!p || p.x === null || p.x === undefined) continue;
            if (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y))) {
                continue;
            }
            const y = Number(p.y);
            grid.push({ x: p.x, y: y > 0 ? y : 0 });
            surplus.push({ x: p.x, y: y < 0 ? y : 0 });
        }
        return { grid: grid, surplus: surplus };
    }

    /**
     * Signed grid net for Exchange. Prefer classic.grid; if every point is null
     * (legacy payloads), derive import - export from Balance band thicknesses.
     */
    function exchangeNetPoints(classicGrid, bal) {
        const raw = Array.isArray(classicGrid) ? classicGrid : [];
        let finite = 0;
        for (let i = 0; i < raw.length; i++) {
            const p = raw[i];
            if (p && p.y !== null && p.y !== undefined && Number.isFinite(Number(p.y))) {
                finite++;
                break;
            }
        }
        if (finite > 0) {
            return raw;
        }
        const gBand = (bal && bal.grid) ? bal.grid : [];
        const sBand = (bal && bal.surplus) ? bal.surplus : [];
        const out = [];
        const n = Math.min(gBand.length, sBand.length);
        for (let i = 0; i < n; i++) {
            const g = gBand[i];
            const s = sBand[i];
            if (!g || !s || g.x !== s.x) continue;
            if (!Number.isFinite(Number(g.y)) || !Number.isFinite(Number(s.y))) continue;
            out.push({ x: g.x, y: Number(g.y) - Number(s.y) });
        }
        return out;
    }

    /**
     * Floor a unix second to the local hour (step >= 3600) or local quarter.
     * Local wall clock, not unix modulo.
     *
     * @param {number} sec
     * @param {number} stepSeconds
     * @returns {number}
     */
    function floorLocalSec(sec, stepSeconds) {
        const d = new Date(sec * 1000);
        d.setSeconds(0, 0);
        if (stepSeconds >= 3600) {
            d.setMinutes(0);
        } else {
            d.setMinutes(Math.floor(d.getMinutes() / 15) * 15);
        }
        return Math.floor(d.getTime() / 1000);
    }

    /**
     * A33 preset snap. 7 d is midnight-to-midnight, end exclusive.
     * Other rolling presets floor both ends. Today is not snapped here.
     *
     * @param {string} rangeId
     * @param {number} nowSec
     * @returns {{start: number, end: number}|null}
     */
    function snapPresetWindow(rangeId, nowSec) {
        if (rangeId === '7d') {
            const rawStart = nowSec - EXPLORER_PRESET_SECONDS['7d'];
            const startD = new Date(rawStart * 1000);
            startD.setHours(0, 0, 0, 0);
            const endD = new Date(nowSec * 1000);
            endD.setHours(0, 0, 0, 0);
            const start = Math.floor(startD.getTime() / 1000);
            const end = Math.floor(endD.getTime() / 1000);
            return end > start ? { start: start, end: end } : null;
        }
        const seconds = EXPLORER_PRESET_SECONDS[rangeId];
        if (!seconds) {
            return null;
        }
        const step = rangeId === '15m' ? 900 : 3600;
        const start = floorLocalSec(nowSec - seconds, step);
        const end = floorLocalSec(nowSec, step);
        return end > start ? { start: start, end: end } : null;
    }

    function setExplorerPreset(rangeId) {
        explorerPreset = rangeId;
        explorerCustom = false;
        explorerZoomMs = null;
        if (rangeId === 'today') {
            const day = localCalendarDayBounds(TODAY_ISO);
            explorerStart = day.start;
            explorerEnd = day.end;
            explorerDayMode = true;
            loadExplorer();
            return;
        }
        explorerDayMode = false;
        const now = Math.floor(Date.now() / 1000);
        const snapped = snapPresetWindow(rangeId, now);
        if (snapped) {
            explorerStart = snapped.start;
            explorerEnd = snapped.end;
        } else {
            const seconds = EXPLORER_PRESET_SECONDS[rangeId] || (6 * 3600);
            explorerEnd = now;
            explorerStart = explorerEnd - seconds;
        }
        loadExplorer();
    }

    /** Default explorer view: Today (local midnight to midnight). */
    function resetExplorerView() {
        // A31: Reset view also restores Phases series checkboxes to defaults.
        phasesSeriesPrefs = typeof hpPhasesSeriesDefaults === 'function'
            ? hpPhasesSeriesDefaults()
            : { sum: true, l1: true, l2: true, l3: true, battery: true, soc: true, home: false, solar: false, surplus: false };
        if (typeof hpSavePhasesSeriesPrefs === 'function') {
            hpSavePhasesSeriesPrefs(phasesSeriesStorageKey, phasesSeriesPrefs);
        }
        const phRoot = document.getElementById('explorerPhasesLegend');
        if (phRoot && typeof hpApplyPhasesSeriesToDom === 'function') {
            hpApplyPhasesSeriesToDom(phRoot, phasesSeriesPrefs);
        }
        explorerYScale.fitted = null;
        explorerYScale.offset = 0;
        setExplorerPreset('today');
    }

    function panExplorer(direction) {
        if (explorerDayMode) {
            const ymd = localYmdFromSec(explorerStart);
            if (direction > 0 && ymd >= TODAY_ISO) {
                return;
            }
            if (direction < 0 && explorerDayBounds.min && ymd <= explorerDayBounds.min) {
                return;
            }
            let nextYmd = shiftLocalYmd(ymd, direction);
            if (nextYmd > TODAY_ISO) {
                nextYmd = TODAY_ISO;
            }
            if (explorerDayBounds.min && nextYmd < explorerDayBounds.min) {
                nextYmd = explorerDayBounds.min;
            }
            const day = localCalendarDayBounds(nextYmd);
            explorerStart = day.start;
            explorerEnd = day.end;
            explorerDayMode = true;
            if (nextYmd === TODAY_ISO) {
                explorerCustom = false;
                explorerPreset = 'today';
            } else {
                explorerCustom = true;
                explorerPreset = '';
            }
            loadExplorer();
            return;
        }
        const span = Math.max(15 * 60, explorerEnd - explorerStart);
        explorerStart += direction * span;
        explorerEnd += direction * span;
        const now = Math.floor(Date.now() / 1000);
        if (explorerEnd > now) {
            explorerEnd = now;
            explorerStart = explorerEnd - span;
        }
        explorerCustom = true;
        explorerPreset = '';
        explorerDayMode = false;
        loadExplorer();
    }

    function yPoint(arr, i) {
        if (!arr || !arr[i]) return null;
        return arr[i].y;
    }

    /**
     * @param {{keepZoom?: boolean}} [opts] keepZoom true (default) for checkbox/Y rebuild;
     *   false after window/mode refetch (lock 10).
     */
    function renderExplorerChart(opts) {
        if (!explorerPayload) return;
        const keepZoom = !(opts && opts.keepZoom === false);
        const data = explorerPayload;
        const bal = data.balance || {};
        const classic = data.classic || {};
        if (
            dayChartView === 'balance'
            && !(bal.self_sufficient && bal.self_sufficient.length)
        ) {
            const hostEmpty = document.querySelector('#chart-intraday');
            if (hostEmpty) {
                hostEmpty.innerHTML = '<p class="text-sm text-slate-400 p-6">No balance samples in this window.</p>';
            }
            syncExplorerUrl();
            return;
        }
        let options;
        const xaxisCommon = {
            type: 'datetime',
            min: explorerStart * 1000,
            max: explorerEnd * 1000,
            labels: {
                datetimeUTC: false,
                format: 'HH:mm',
                style: { fontSize: '11px', colors: '#94a3b8' }
            }
        };
        const yaxisCommon = {
            labels: {
                formatter: function (val) {
                    if (val === null || val === undefined || !Number.isFinite(Number(val))) return '';
                    return Number(val).toFixed(0) + ' W';
                },
                style: { fontSize: '10px', colors: '#94a3b8' }
            }
        };
        const yaxisNonNeg = Object.assign({ min: 0 }, yaxisCommon);
        const gridPad = { borderColor: '#f1f5f9', strokeDashArray: 4, padding: { left: 10, right: 16, bottom: 12 } };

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

        if (dayChartView === 'exchange') {
            const netPts = exchangeNetPoints(classic.grid, bal);
            const split = splitSignedNet(netPts);
            if (!split.grid.length && !split.surplus.length) {
                const hostEmpty = document.querySelector('#chart-intraday');
                if (hostEmpty) {
                    hostEmpty.innerHTML = '<p class="text-sm text-slate-400 p-6">No grid exchange samples in this window.</p>';
                }
                syncExplorerUrl();
                return;
            }
            options = {
                series: [
                    { name: 'Grid', data: split.grid },
                    { name: 'Surplus', data: split.surplus }
                ],
                chart: {
                    type: 'area',
                    height: 400,
                    stacked: false,
                    animations: { enabled: false },
                    toolbar: { show: true },
                    zoom: { enabled: true },
                    parentHeightOffset: 0,
                    redrawOnParentResize: true,
                    redrawOnWindowResize: true
                },
                colors: [HP.grid, HP.surplus],
                dataLabels: { enabled: false },
                stroke: { curve: 'smooth', width: 0 },
                fill: { type: 'solid', opacity: 0.55 },
                xaxis: xaxisCommon,
                yaxis: yaxisCommon,
                annotations: {
                    yaxis: [{ y: 0, borderColor: '#94a3b8', borderWidth: 1 }]
                },
                grid: gridPad,
                legend: { show: false },
                tooltip: {
                    shared: true,
                    intersect: false,
                    x: { format: 'HH:mm' },
                    y: {
                        formatter: function (val) {
                            if (val === null || val === undefined) return '';
                            const n = Number(val);
                            if (!Number.isFinite(n) || n === 0) return '0 W';
                            return Math.round(n) + ' W';
                        }
                    }
                }
            };
        } else if (dayChartView === 'balance') {
            const tip = data.tip_bands || {};
            const src = data.sources || [];
            const selfPts = stackSafeXy(bal.self_sufficient);
            const gridPts = stackSafeXy(bal.grid);
            const surpPts = stackSafeXy(bal.surplus);
            const tipSelf = stackSafeXy(tip.self_sufficient);
            const tipGrid = stackSafeXy(tip.grid);
            const tipSurp = stackSafeXy(tip.surplus);
            const tipCons = stackSafeXy(tip.consumption);
            const tipProd = stackSafeXy(tip.production);
            options = {
                series: [
                    { name: 'Self-sufficient', data: selfPts },
                    { name: 'Grid', data: gridPts },
                    { name: 'Surplus', data: surpPts }
                ],
                chart: {
                    type: 'area',
                    height: 400,
                    stacked: true,
                    animations: { enabled: false },
                    toolbar: { show: true },
                    zoom: { enabled: true },
                    parentHeightOffset: 0,
                    redrawOnParentResize: true,
                    redrawOnWindowResize: true
                },
                colors: [HP.self, HP.grid, HP.surplus],
                dataLabels: { enabled: false },
                // HW-like silk edges on stacked bands (Classic stays straight).
                stroke: { curve: 'smooth', width: 0 },
                fill: { type: 'solid', opacity: 0.75 },
                xaxis: xaxisCommon,
                yaxis: yaxisNonNeg,
                grid: gridPad,
                legend: { show: false },
                tooltip: {
                    shared: true,
                    intersect: false,
                    custom: function ({ dataPointIndex, w }) {
                        const i = dataPointIndex;
                        const fmt = function (v) {
                            if (v === null || v === undefined) return '-';
                            return Math.round(Number(v)) + ' W';
                        };
                        const when = w.globals.seriesX[0] && w.globals.seriesX[0][i] != null
                            ? hpFmtDateTime(w.globals.seriesX[0][i])
                            : '';
                        const source = (src[i] && src[i].source) ? src[i].source : '';
                        const rows = [
                            ['Self-sufficient', yPoint(tipSelf, i), HP.self],
                            ['Grid', yPoint(tipGrid, i), HP.grid],
                            ['Surplus', yPoint(tipSurp, i), HP.surplus],
                            ['Consumption', yPoint(tipCons, i), 'linear-gradient(90deg,' + HP.self + ' 50%,' + HP.grid + ' 50%)'],
                            ['Production', yPoint(tipProd, i), 'linear-gradient(90deg,' + HP.self + ' 50%,' + HP.surplus + ' 50%)']
                        ];
                        let body = '';
                        for (let r = 0; r < rows.length; r++) {
                            body += '<div style="display:flex;align-items:center;gap:6px;padding:2px 0">'
                                + '<span style="width:8px;height:8px;border-radius:50%;background:' + rows[r][2] + '"></span>'
                                + '<span>' + rows[r][0] + ': <strong>' + fmt(rows[r][1]) + '</strong></span></div>';
                        }
                        body += batterySocTooltipRows(w, i);
                        return '<div style="padding:8px 10px;font-size:12px">'
                            + '<div style="margin-bottom:4px;font-weight:600">' + when
                            + (source ? ' <span style="color:#64748b">(' + source + ')</span>' : '')
                            + '</div>' + body + '</div>';
                    }
                }
            };
        } else if (dayChartView === 'phases') {
            const ph = data.phases || {};
            if (!explorerHasPhaseData(data)) {
                const hostEmpty = document.querySelector('#chart-intraday');
                if (hostEmpty) {
                    hostEmpty.innerHTML = '<p class="text-sm text-slate-400 p-6">No per-phase samples in this window.</p>';
                }
                syncExplorerUrl();
                return;
            }
            // Omit null gap markers - same Apex blanking pitfall as Exchange / live Phases.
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
            const prefs = phasesSeriesPrefs;
            const l1 = finiteXy(ph.l1);
            const l2 = finiteXy(ph.l2);
            const l3 = finiteXy(ph.l3);
            const sumMap = {};
            function addSum(arr, key) {
                for (let i = 0; i < arr.length; i++) {
                    const p = arr[i];
                    const x = String(p.x);
                    if (!sumMap[x]) {
                        sumMap[x] = {};
                    }
                    sumMap[x][key] = p.y;
                }
            }
            addSum(l1, 'l1');
            addSum(l2, 'l2');
            addSum(l3, 'l3');
            const sumXs = Object.keys(sumMap).map(Number).sort(function (a, b) { return a - b; });
            const sumPts = [];
            for (let i = 0; i < sumXs.length; i++) {
                const m = sumMap[String(sumXs[i])];
                if (
                    Number.isFinite(Number(m.l1))
                    && Number.isFinite(Number(m.l2))
                    && Number.isFinite(Number(m.l3))
                ) {
                    sumPts.push({
                        x: sumXs[i],
                        y: Number(m.l1) + Number(m.l2) + Number(m.l3)
                    });
                }
            }
            const series = [];
            const colors = [];
            const strokeW = [];
            const fillOp = [];
            if (prefs.sum) {
                // L1+L2+L3 = signed net grid (label Grid total; checkbox key stays sum).
                series.push({ name: 'Grid total', type: 'area', data: sumPts });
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
            if (prefs.home) {
                series.push({ name: 'Home', type: 'line', data: finiteXy(classic.home || []) });
                colors.push(HP.home);
                strokeW.push(2);
                fillOp.push(1);
            }
            if (prefs.solar) {
                series.push({ name: 'Solar', type: 'line', data: finiteXy(classic.solar || []) });
                colors.push(HP.solar);
                strokeW.push(2);
                fillOp.push(1);
            }
            if (prefs.surplus) {
                const inj = typeof hpNetInjectionXy === 'function'
                    ? hpNetInjectionXy(classic.grid || [])
                    : [];
                series.push({ name: 'Surplus', type: 'line', data: inj });
                colors.push(HP.surplus);
                strokeW.push(2);
                fillOp.push(1);
            }
            options = {
                series: series,
                chart: {
                    type: 'line',
                    height: 400,
                    stacked: false,
                    animations: { enabled: false },
                    toolbar: { show: true },
                    zoom: { enabled: true },
                    parentHeightOffset: 0,
                    redrawOnParentResize: true,
                    redrawOnWindowResize: true
                },
                colors: colors,
                dataLabels: { enabled: false },
                stroke: { curve: 'straight', width: strokeW },
                fill: { type: 'solid', opacity: fillOp },
                xaxis: xaxisCommon,
                yaxis: yaxisCommon,
                annotations: {
                    yaxis: [{ y: 0, borderColor: '#94a3b8', borderWidth: 1 }]
                },
                grid: gridPad,
                legend: { show: false },
                phasesPrefs: prefs,
                tooltip: {
                    shared: true,
                    intersect: false,
                    custom: function ({ dataPointIndex, w }) {
                        const i = dataPointIndex;
                        const fmt = function (v) {
                            if (v === null || v === undefined || !Number.isFinite(Number(v))) return '-';
                            return Math.round(Number(v)) + ' W';
                        };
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
                        body += batterySocTooltipRows(w, i);
                        return '<div style="padding:8px 10px;font-size:12px">'
                            + '<div style="margin-bottom:4px;font-weight:600">' + when + '</div>'
                            + body + '</div>';
                    }
                }
            };
        } else {
            options = {
                series: [
                    { name: 'Home Consumption', data: classic.home || [] },
                    { name: 'Solar Output', data: classic.solar || [] }
                ],
                chart: {
                    type: 'line',
                    height: 400,
                    stacked: false,
                    animations: { enabled: false },
                    toolbar: { show: true },
                    zoom: { enabled: true },
                    parentHeightOffset: 0,
                    redrawOnParentResize: true,
                    redrawOnWindowResize: true
                },
                colors: [HP.home, HP.solar],
                dataLabels: { enabled: false },
                stroke: { curve: 'straight', width: 2 },
                xaxis: xaxisCommon,
                yaxis: yaxisNonNeg,
                grid: gridPad,
                legend: { show: true, position: 'top' },
                tooltip: {
                    shared: true,
                    intersect: false,
                    x: { format: 'HH:mm' },
                    y: { formatter: (val) => (val === null || val === undefined) ? '' : `${val} W` }
                }
            };
        }
        if (dayChartView === 'phases' && options.phasesPrefs) {
            appendBatterySocSeries(options, data, {
                battery: !!options.phasesPrefs.battery,
                soc: !!options.phasesPrefs.soc
            });
        } else {
            appendBatterySocSeries(options, data);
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
            const windowKey = String(explorerStart) + '-' + String(explorerEnd);
            explorerYScale.beginPaint(windowKey);
            // Balance/Classic bands stay >=0 as data; open left axis below 0 when Battery L6 is present.
            // forceZero / nonNegative only apply on a fresh fit (mode switch keeps fitted).
            const nonNeg = (dayChartView === 'balance' || dayChartView === 'classic') && !hasBattOverlay;
            const applied = hpApplyExplorerPowerYAxis(options, {
                stacked: dayChartView === 'balance',
                nonNegative: nonNeg,
                forceZero: !nonNeg,
                fitted: explorerYScale.fitted,
                offset: explorerYScale.offset
            });
            if (applied && applied.fitted) {
                explorerYScale.setFitted(applied.fitted);
                explorerYScale.offset = applied.offset;
            }
        }
        const host = document.querySelector('#chart-intraday');
        if (chartIntraday) {
            if (keepZoom && typeof hpStashChartXZoom === 'function') {
                hpStashChartXZoom(host || 'chart-intraday', chartIntraday);
            }
            chartIntraday.destroy();
            chartIntraday = null;
        }
        host.innerHTML = '';
        host.removeAttribute('data-hp-yscale-bound');
        if (!keepZoom && typeof hpClearChartXZoom === 'function') {
            hpClearChartXZoom(host || 'chart-intraday');
        }
        if (dayChartView === 'phases' && (!options.series || options.series.length === 0)) {
            host.innerHTML = '<p class="text-sm text-slate-400 p-6">No series selected. Enable at least one checkbox above.</p>';
            syncExplorerUrl();
            return Promise.resolve();
        }
        if (keepZoom && typeof hpApplyStashedChartXZoom === 'function') {
            hpApplyStashedChartXZoom(options, host);
        }
        try {
            chartIntraday = new ApexCharts(host, options);
            // Await + resize: concurrent Apex mounts on this page often paint blank
            // until a later pan/reload; pan worked because it re-rendered alone.
            return chartIntraday.render().then(function () {
                if (chartIntraday && typeof chartIntraday.windowResize === 'function') {
                    chartIntraday.windowResize();
                }
                tagSocAxisTitle(host);
                if (typeof hpMountYScaleButtons === 'function') {
                    hpMountYScaleButtons(host, {
                        onUp: function () { nudgeExplorerY(1); },
                        onDown: function () { nudgeExplorerY(-1); }
                    }, chartIntraday);
                }
                if (chartIntraday && typeof chartIntraday.addEventListener === 'function') {
                    chartIntraday.addEventListener('zoomed', function () {
                        refreshExplorerRangeAndEnergy();
                    });
                }
                syncExplorerUrl();
            });
        } catch (err) {
            console.error('explorer chart render failed', err);
            host.innerHTML = '<p class="text-sm text-rose-600 p-6">Chart failed to render. See console.</p>';
            syncExplorerUrl();
            return Promise.resolve();
        }
    }

    /**
     * A30 L3: widen / tighten every Y axis on the power explorer by one unit step.
     *
     * @param {number} dir +1 up / -1 down
     * @returns {void}
     */
    function nudgeExplorerY(dir) {
        if (!explorerYScale.nudge(dir)) {
            return;
        }
        renderExplorerChart();
    }

    async function loadExplorer() {
        // A31 lock 10: window window / refetch clears drag-zoom (mode switch too).
        explorerZoomMs = null;
        if (typeof hpClearChartXZoom === 'function') {
            hpClearChartXZoom('chart-intraday');
        }
        const params = new URLSearchParams();
        params.set('ajax', 'explorer');
        params.set('from', chartQueryTime(explorerStart));
        params.set('to', chartQueryTime(explorerEnd));
        // A29 P3: always send view so the server returns only that series set.
        params.set('view', dayChartView === 'classic' || dayChartView === 'balance' || dayChartView === 'phases'
            ? dayChartView
            : 'exchange');
        // A30 L8: a rolling / Today preset click must keep its pill lit. from/to alone
        // make the server return custom:true + preset:"" — preserve the local choice.
        const lockedPreset = (!explorerCustom && explorerPreset) ? explorerPreset : null;
        try {
            const res = await fetch('analytics.php?' + params.toString());
            const data = await res.json();
            if (data.error) {
                console.error('explorer ajax error', data.error);
                showExplorerError('Explorer error: ' + String(data.error));
                return;
            }
            explorerStart = data.start;
            explorerEnd = data.end;
            if (typeof data.day_mode === 'boolean') {
                explorerDayMode = data.day_mode;
            }
            if (lockedPreset) {
                explorerCustom = false;
                explorerPreset = lockedPreset;
            } else {
                if (typeof data.custom === 'boolean') {
                    explorerCustom = data.custom;
                }
                if (typeof data.preset === 'string') {
                    explorerPreset = data.preset;
                }
            }
            explorerPayload = data;
            if (dayChartView === 'phases' && !explorerHasPhaseData(data)) {
                dayChartView = 'exchange';
            }
            updateDayViewChrome();
            // Window / mode refetch: do not restore prior X zoom (lock 10).
            await renderExplorerChart({ keepZoom: false });
        } catch (err) {
            console.error('explorer load failed', err);
            showExplorerError('Failed to load explorer data.');
        }
    }

    /**
     * Soft-fail: replace explorer host with a message; never leave a destroyed blank chart.
     *
     * @param {string} message
     */
    function showExplorerError(message) {
        if (chartIntraday) {
            chartIntraday.destroy();
            chartIntraday = null;
        }
        const host = document.querySelector('#chart-intraday');
        if (host) {
            host.innerHTML = '<p class="text-sm text-rose-600 p-6">' + message + '</p>';
        }
    }

    /**
     * A33: fetch the gas/water card's own window (ajax=utility). Omit win for the server default.
     *
     * @param {{from?: number, to?: number, pan?: number, preset?: string}} [win] epoch seconds; from+to override
     *        the default window, pan (-1 / 1) steps it, preset locks the chip (server cannot tell a rolling window)
     * @returns {Promise<void>}
     */
    async function loadUtilityExplorer(win) {
        const params = new URLSearchParams();
        params.set('ajax', 'utility');
        if (win && win.from != null && win.to != null) {
            params.set('from', chartQueryTime(win.from));
            params.set('to', chartQueryTime(win.to));
        }
        if (win && (win.pan === -1 || win.pan === 1)) {
            params.set('pan', String(win.pan));
        }
        try {
            const res = await fetch('analytics.php?' + params.toString());
            const data = await res.json();
            if (data.error) {
                console.error('utility ajax error', data.error);
                return;
            }
            utilityPayload = data;
            utilityStart = data.start;
            utilityEnd = data.end;
            // A33: every fetch is a window change. Drop the stashed X zoom and the old chart
            // first, otherwise renderUtilityExplorer re-applies the previous window to the X-axis.
            if (typeof hpClearChartXZoom === 'function') {
                hpClearChartXZoom('chart-utility');
            }
            if (utilityChart) {
                utilityChart.destroy();
                utilityChart = null;
            }
            const chip = win && win.preset !== undefined
                ? win.preset
                : (data.custom ? '' : String(data.preset || ''));
            paintUtilityPresets(chip);
            updateUtilityPanButtons();
            updateUtilityWindowLabel();
            renderUtilityExplorer();
        } catch (err) {
            console.error('utility load failed', err);
        }
    }

    /**
     * A33: gas/water card range chip. Refetches only the card; the power explorer is untouched.
     *
     * @param {string} rangeId preset key (today, 15m, 1h, 2h, 6h, 24h, 7d)
     * @returns {void}
     */
    function setUtilityPreset(rangeId) {
        if (rangeId === 'today') {
            const day = localCalendarDayBounds(TODAY_ISO);
            loadUtilityExplorer({ from: day.start, to: day.end, preset: 'today' });
            return;
        }
        const seconds = EXPLORER_PRESET_SECONDS[rangeId] || (6 * 3600);
        const end = Math.floor(Date.now() / 1000);
        loadUtilityExplorer({ from: end - seconds, to: end, preset: rangeId });
    }

    /**
     * A33: gas/water card back/forward arrows. Server applies the same pan rules as the Grid.
     *
     * @param {number} direction -1 back, 1 forward
     * @returns {void}
     */
    function panUtility(direction) {
        loadUtilityExplorer({ from: utilityStart, to: utilityEnd, pan: direction });
    }

    /**
     * A33: Reset view on the gas/water card = 1 day, 00:00-23:59 (same day window as the Grid). The chip label is 1 day. The card window stays rolling.
     *
     * @returns {void}
     */
    function resetUtilityView() {
        setUtilityPreset('today');
    }

    /**
     * A33: enable/disable card arrows like the Grid (day mode: first DB day / today bounds).
     *
     * @returns {void}
     */
    function updateUtilityPanButtons() {
        const back = document.getElementById('utilityPanBack');
        const fwd = document.getElementById('utilityPanFwd');
        if (!back || !fwd) return;
        if (!utilityPayload || !utilityPayload.day_mode) {
            back.disabled = false;
            fwd.disabled = false;
            back.title = 'Pan back one window';
            fwd.title = 'Pan forward one window';
            return;
        }
        const ymd = localYmdFromSec(utilityStart);
        const atFirst = !!(explorerDayBounds.min && ymd <= explorerDayBounds.min);
        const atToday = ymd >= TODAY_ISO;
        back.disabled = atFirst;
        fwd.disabled = atToday;
        back.title = atFirst ? 'First day in database' : 'Previous calendar day';
        fwd.title = atToday ? 'Already on today' : 'Next calendar day';
    }

    /**
     * Gas/water card timestamps stay DD/MM/YYYY HH:MM -> DD/MM/YYYY HH:MM.
     * The power explorer uses hpFmtExplorerRange instead (A33).
     *
     * @returns {void}
     */
    function updateUtilityWindowLabel() {
        const label = document.getElementById('utilityWindowLabel');
        if (!label) return;
        label.textContent = hpFmtDateTime(utilityStart * 1000)
            + ' -> ' + hpFmtDateTime(utilityEnd * 1000);
    }

    /**
     * Light up the card chip that matches the active preset.
     *
     * @param {string} preset active preset key, or '' for a custom window
     * @returns {void}
     */
    function paintUtilityPresets(preset) {
        document.querySelectorAll('.utility-preset').forEach((btn) => {
            const on = preset !== '' && btn.getAttribute('data-range') === preset;
            btn.classList.toggle('bg-slate-800', on);
            btn.classList.toggle('text-white', on);
            btn.classList.toggle('border-slate-800', on);
            btn.classList.toggle('bg-white', !on);
            btn.classList.toggle('text-slate-600', !on);
            btn.classList.toggle('border-slate-200', !on);
        });
    }

    /**
     * Gas/water rate under the power explorer - own window and chips since A33 (A11).
     */
    function setUtilityMetric(next) {
        const chosen = next === 'water' ? 'water' : 'gas';
        const util = utilityPayload && utilityPayload.utility ? utilityPayload.utility : null;
        if (chosen === 'water' && util && util.water_available === false) {
            return;
        }
        if (chosen === utilityMetric) {
            return;
        }
        utilityMetric = chosen;
        renderUtilityExplorer();
    }

    function renderUtilityExplorer() {
        const util = utilityPayload && utilityPayload.utility ? utilityPayload.utility : null;
        const waterBtn = document.getElementById('utility-metric-water');
        const gasBtn = document.getElementById('utility-metric-gas');
        const title = document.getElementById('utilityExplorerTitle');
        const icon = document.getElementById('utilityExplorerIcon');
        // A33: the window label carries the data source in its tooltip.
        const srcLabel = document.getElementById('utilityWindowLabel');
        const host = document.querySelector('#chart-utility');
        const waterOk = !!(util && util.water_available);
        if (waterBtn) {
            waterBtn.classList.toggle('is-hidden', !waterOk);
        }
        if (!waterOk && utilityMetric === 'water') {
            utilityMetric = 'gas';
        }
        if (gasBtn) {
            gasBtn.classList.toggle('metric-on', utilityMetric === 'gas');
            gasBtn.setAttribute('aria-pressed', utilityMetric === 'gas' ? 'true' : 'false');
        }
        if (waterBtn) {
            waterBtn.classList.toggle('metric-on', utilityMetric === 'water');
            waterBtn.setAttribute('aria-pressed', utilityMetric === 'water' ? 'true' : 'false');
        }
        const isGas = utilityMetric === 'gas';
        if (title) {
            title.textContent = isGas ? 'Gas rate' : 'Water rate';
        }
        if (icon) {
            icon.setAttribute('data-lucide', isGas ? 'flame' : 'droplet');
            icon.classList.toggle('text-amber-500', isGas);
            icon.classList.toggle('text-cyan-500', !isGas);
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        }
        const card = document.getElementById('utility-explorer-card');
        if (card) {
            card.classList.toggle('border-t-amber-500', isGas);
            card.classList.toggle('border-t-cyan-500', !isGas);
        }
        const seriesWrap = util ? (isGas ? util.gas : util.water) : null;
        const points = seriesWrap && Array.isArray(seriesWrap.points) ? seriesWrap.points : [];
        const source = seriesWrap && seriesWrap.source ? seriesWrap.source : 'none';
        if (srcLabel) {
            const srcMap = {
                p1_1min: 'Source: P1 1-min',
                p1_5min: 'Source: P1 5-min',
                fluvius_hour: 'Source: Fluvius hour',
                none: 'No data in this window'
            };
            srcLabel.title = srcMap[source] || source;
        }
        if (!host) {
            return;
        }
        if (utilityChart) {
            if (typeof hpStashChartXZoom === 'function') {
                hpStashChartXZoom(host, utilityChart);
            }
            utilityChart.destroy();
            utilityChart = null;
        }
        host.innerHTML = '';
        host.removeAttribute('data-hp-yscale-bound');
        if (!points.length || source === 'none') {
            host.innerHTML = '<p class="text-sm text-slate-400 p-4">No '
                + (isGas ? 'gas' : 'water') + ' samples in this window.</p>';
            return;
        }
        const color = isGas ? '#d97706' : '#06b6d4';
        const name = isGas ? 'Gas (m3/h)' : 'Water (m3/h)';
        // A30: m3/h snap (step 1); refit when window or gas/water metric changes.
        const utilKey = String(utilityStart) + '-' + String(utilityEnd) + '-' + utilityMetric;
        utilityYScale.beginPaint(utilKey);
        let utilDomain = utilityYScale.fitted && utilityYScale.fitted.rate
            ? utilityYScale.fitted.rate
            : null;
        if (!utilDomain && typeof hpSnapDomain === 'function') {
            const ext = typeof hpExtentPoints === 'function' ? hpExtentPoints(points) : null;
            utilDomain = hpSnapDomain(
                ext ? ext.min : 0,
                ext ? ext.max : 1,
                { kind: 'm3h', minZero: true }
            );
            utilityYScale.setFitted({ rate: utilDomain });
        }
        if (!utilDomain) {
            utilDomain = { min: 0, max: 1, step: 1, kind: 'm3h' };
            utilityYScale.setFitted({ rate: utilDomain });
        }
        let utilApplied = utilDomain;
        if (typeof hpApplyYOffset === 'function') {
            const shifted = hpApplyYOffset(utilDomain, utilityYScale.offset);
            if (shifted) {
                utilApplied = shifted;
            } else {
                utilityYScale.offset = 0;
            }
        }
        const options = {
            series: [{ name: name, data: points }],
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
                min: utilityStart * 1000,
                max: utilityEnd * 1000,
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
            hpApplySingleYAxis(options, utilApplied, {
                suffix: '',
                decimals: 2,
                title: { text: 'm3/h', style: { color: '#94a3b8', fontSize: '10px' } }
            });
        } else {
            options.yaxis.min = utilApplied.min;
            options.yaxis.max = utilApplied.max;
        }
        if (typeof hpApplyStashedChartXZoom === 'function') {
            hpApplyStashedChartXZoom(options, host);
        }
        utilityChart = new ApexCharts(host, options);
        utilityChart.render().then(function () {
            if (typeof hpMountYScaleButtons === 'function') {
                hpMountYScaleButtons(host, {
                    onUp: function () {
                        if (utilityYScale.nudge(1)) {
                            renderUtilityExplorer();
                        }
                    },
                    onDown: function () {
                        if (utilityYScale.nudge(-1)) {
                            renderUtilityExplorer();
                        }
                    }
                }, utilityChart);
            }
        });
    }

    let compareLoadTimer = null;

    /**
     * @param {{keepZoom?: boolean}} [opts] true only for Y-arrow rebuild; date change clears zoom.
     */
    async function loadComparison(opts) {
        const keepZoom = !!(opts && opts.keepZoom === true);
        const host = document.querySelector('#chart-compare');
        const d1 = document.getElementById('compareText1').value.trim();
        const d2 = document.getElementById('compareText2').value.trim();
        if (!isValidIsoDate(d1) || !isValidIsoDate(d2)) {
            showCompareMessage('<p class="text-sm text-slate-400 p-6">Pick two valid dates (YYYY-MM-DD).</p>');
            return;
        }
        if (!keepZoom && typeof hpClearChartXZoom === 'function') {
            hpClearChartXZoom(host || 'chart-compare');
        }

        try {
            const res = await fetch(
                `analytics.php?ajax=compare&date1=${encodeURIComponent(d1)}&date2=${encodeURIComponent(d2)}`
            );
            const data = await res.json();
            if (data.error) {
                showCompareMessage('<p class="text-sm text-rose-600 p-6">Compare error: '
                    + String(data.error) + '</p>');
                return;
            }
            if (!Array.isArray(data.categories) || !data.categories.length) {
                showCompareMessage('<p class="text-sm text-slate-400 p-6">No compare slots returned.</p>');
                return;
            }

            const options = {
                ...baseChartOptions,
                series: [
                    { name: d1, data: data.series1 },
                    { name: d2, data: data.series2 }
                ],
                chart: {
                    ...baseChartOptions.chart,
                    type: 'line',
                    height: 400,
                    redrawOnParentResize: true,
                    redrawOnWindowResize: true
                },
                colors: [HP.home, HP.solar],
                xaxis: { type: 'category', categories: data.categories, labels: timeAxisLabels },
                tooltip: {
                    custom: function (opts) {
                        return pacTooltip(opts);
                    }
                }
            };
            // A30: compare is W; refit when either date changes.
            if (typeof hpSnapDomain === 'function' && typeof hpExtentPoints === 'function') {
                const cmpKey = d1 + '|' + d2;
                compareYScale.beginPaint(cmpKey);
                let cmpDomain = compareYScale.fitted && compareYScale.fitted.watt
                    ? compareYScale.fitted.watt
                    : null;
                if (!cmpDomain) {
                    const acc = { min: Infinity, max: -Infinity };
                    const e1 = hpExtentPoints(data.series1);
                    const e2 = hpExtentPoints(data.series2);
                    if (e1) {
                        acc.min = Math.min(acc.min, e1.min);
                        acc.max = Math.max(acc.max, e1.max);
                    }
                    if (e2) {
                        acc.min = Math.min(acc.min, e2.min);
                        acc.max = Math.max(acc.max, e2.max);
                    }
                    cmpDomain = hpSnapDomain(
                        Number.isFinite(acc.min) ? acc.min : 0,
                        Number.isFinite(acc.max) ? acc.max : 1000,
                        { kind: 'W', forceZero: true }
                    );
                    compareYScale.setFitted({ watt: cmpDomain });
                }
                let cmpApplied = cmpDomain;
                if (typeof hpApplyYOffset === 'function') {
                    const shifted = hpApplyYOffset(cmpDomain, compareYScale.offset);
                    if (shifted) {
                        cmpApplied = shifted;
                    } else {
                        compareYScale.offset = 0;
                    }
                }
                if (typeof hpApplySingleYAxis === 'function') {
                    hpApplySingleYAxis(options, cmpApplied, { suffix: ' W', decimals: 0 });
                } else {
                    options.yaxis = Object.assign({}, options.yaxis || {}, {
                        min: cmpApplied.min,
                        max: cmpApplied.max,
                        forceNiceScale: false
                    });
                }
            }
            if (chartCompare) {
                if (keepZoom && typeof hpStashChartXZoom === 'function') {
                    hpStashChartXZoom(host || 'chart-compare', chartCompare);
                }
                chartCompare.destroy();
                chartCompare = null;
            }
            if (host) {
                host.innerHTML = '';
                host.removeAttribute('data-hp-yscale-bound');
            }
            if (keepZoom && typeof hpApplyStashedChartXZoom === 'function') {
                hpApplyStashedChartXZoom(options, host || 'chart-compare');
            }
            chartCompare = new ApexCharts(host, options);
            await chartCompare.render();
            if (chartCompare && typeof chartCompare.windowResize === 'function') {
                chartCompare.windowResize();
            }
            if (host && typeof hpMountYScaleButtons === 'function') {
                hpMountYScaleButtons(host, {
                    onUp: function () {
                        if (compareYScale.nudge(1)) {
                            loadComparison({ keepZoom: true });
                        }
                    },
                    onDown: function () {
                        if (compareYScale.nudge(-1)) {
                            loadComparison({ keepZoom: true });
                        }
                    }
                }, chartCompare);
            }
        } catch (err) {
            console.error('compare load failed', err);
            showCompareMessage('<p class="text-sm text-rose-600 p-6">Failed to load two-day overlay.</p>');
        }
    }

    /**
     * Soft-fail for compare: destroy then show HTML (never leave a blank destroyed chart).
     *
     * @param {string} html
     */
    function showCompareMessage(html) {
        if (chartCompare) {
            chartCompare.destroy();
            chartCompare = null;
        }
        const host = document.querySelector('#chart-compare');
        if (host) {
            host.innerHTML = html;
        }
    }

    function scheduleCompareLoad() {
        if (compareLoadTimer) clearTimeout(compareLoadTimer);
        compareLoadTimer = setTimeout(() => { loadComparison(); }, 200);
    }

    /**
     * Yield two animation frames so Apex finishes layout before the next mount (A22 blank-chart harden).
     *
     * @returns {Promise<void>}
     */
    function yieldForChartPaint() {
        return new Promise((resolve) => {
            requestAnimationFrame(() => {
                requestAnimationFrame(() => resolve());
            });
        });
    }

    /**
     * A29 P0/P2: pan bounds only - never block explorer on this fetch.
     * @returns {Promise<void>}
     */
    async function refreshDayRange() {
        try {
            const rr = await fetch('analytics.php?ajax=range');
            dayRange = await rr.json();
            explorerDayBounds = {
                min: dayRange.min || null,
                max: dayRange.max || null
            };
        } catch (e) {
            dayRange = { min: null, max: null };
            explorerDayBounds = { min: null, max: null };
        }
        updateExplorerPanButtons();
    }

    /**
     * A29 P1: load two-day overlay after first explorer paint (idle / timeout).
     * Keeps A22 serial Apex mounts (compare still after explorer).
     */
    function scheduleDeferredCompare() {
        const run = function () {
            loadComparison();
        };
        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(run, { timeout: 2500 });
        } else {
            setTimeout(run, 250);
        }
    }

    document.addEventListener('DOMContentLoaded', async () => {
        // P2: fire range in parallel; do not await before explorer.
        refreshDayRange();

        bindDateField('compareText1', 'comparePicker1', () => scheduleCompareLoad());
        bindDateField('compareText2', 'comparePicker2', () => scheduleCompareLoad());

        updateDayViewChrome();
        updateExplorerPanButtons();
        bindPhasesSeriesCheckboxes();
        lucide.createIcons();
        // A22: one Apex mount at a time. A29 P1: defer compare off the critical path.
        await loadExplorer();
        // A33: gas/water card loads its own window after the explorer (serial mounts).
        await loadUtilityExplorer();
        await yieldForChartPaint();
        scheduleDeferredCompare();
    });
</script>

</body>
</html>
