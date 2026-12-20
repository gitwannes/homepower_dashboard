<?php
# --- file: standby.php ---
/**
 * A34/W4 Standby consumption: house baseline S plus WanOS circuit residual.
 * Persisted standby_nightly and W4 derived tables; no page-load WanOS pull.
 */
date_default_timezone_set('Europe/Brussels');
require_once __DIR__ . '/site_settings.php';
require_once __DIR__ . '/standby_lib.php';

$hp = hp_boot();
hp_require_ready($hp);
$pdo = hp_pdo();

// A34: no page-load ensure. Writers = rollup.py -daily / standby_nightly.py --ensure (CLI).
// Newest closed night appears after the next 00:05 -daily (one night behind accepted).
hp_standby_ensure_schema($pdo);
$nights = hp_standby_fetch_nights($pdo, 40);
$base = hp_standby_baseline($nights);

$trusted = (bool)$base['trusted'];
$keptN = (int)$base['kept_n'];
$needK = (int)$base['need_k'];
$sW = $base['s_w'];
$sRaw = $base['s_w_raw'];

$today = (new DateTime('now'))->format('Y-m-d');
$tonightClosed = hp_standby_night_closed($today);
$windowOpen = !$tonightClosed
    && (int)(new DateTime('now'))->format('G') >= HP_STANDBY_WINDOW_START_H
    && (int)(new DateTime('now'))->format('G') < HP_STANDBY_WINDOW_END_H;

$lastClosed = $base['last_closed'];
$lastKept = $base['last_kept'];
$outlierFocus = is_array($lastKept) ? (string)$lastKept['night_date'] : '';
$outlierRef = $outlierFocus !== '' ? hp_standby_outlier_ref_w($nights, $outlierFocus) : null;

// W4: circuit / residual derived store (no WanOS pull on page load).
hp_standby_ensure_circuit_schema($pdo);
$circuitMeta = hp_standby_circuit_meta($pdo);
$residualNights = hp_standby_fetch_residual_nights($pdo, 40);
$residualByDate = [];
foreach ($residualNights as $rr) {
    $residualByDate[(string)$rr['night_date']] = $rr;
}
$rBase = hp_standby_residual_baseline($residualNights);
$standbyMeters = [];
$unknownStandbyPhase = false;
foreach (hp_wanos_list_power_mappings($pdo) as $pm) {
    if ((int)($pm['use_standby'] ?? 0) === 1) {
        $standbyMeters[] = $pm;
        $pmPhase = strtolower((string)($pm['phase'] ?? 'unknown'));
        if ($pmPhase === '' || $pmPhase === 'unknown') {
            $unknownStandbyPhase = true;
        }
    }
}
$focusNight = is_array($lastKept) ? (string)$lastKept['night_date'] : (is_array($lastClosed) ? (string)$lastClosed['night_date'] : '');
$circuitRows = $focusNight !== '' ? hp_standby_circuit_rows_for_night($pdo, $focusNight) : [];
$focusResidual = ($focusNight !== '' && isset($residualByDate[$focusNight])) ? $residualByDate[$focusNight] : null;
$circuitNever = true;
try {
    $cn = $pdo->query('SELECT COUNT(*) FROM standby_circuit_nightly')->fetchColumn();
    $circuitNever = ((int)$cn) === 0;
} catch (Throwable $e) {
    $circuitNever = true;
}
$pullOk = (int)($circuitMeta['last_pull_ok'] ?? 0) === 1;
$pullErr = trim((string)($circuitMeta['last_error'] ?? ''));
$hasPhaseP1 = false;
try {
    $hasPhaseP1 = (bool)$pdo->query(
        'SELECT 1 FROM readings WHERE power_l1_w IS NOT NULL AND power_l2_w IS NOT NULL AND power_l3_w IS NOT NULL LIMIT 1'
    )->fetchColumn();
} catch (Throwable $e) {
    $hasPhaseP1 = false;
}
$phaseHouse = [];
$phaseResidual = [];
if ($hasPhaseP1) {
    foreach (['l1', 'l2', 'l3'] as $pk) {
        $keptPhase = [];
        foreach ($nights as $nrow) {
            if ((int)($nrow['qualified_' . $pk] ?? 0) === 1
                && (int)($nrow['outlier_dropped_' . $pk] ?? 0) === 0
                && $nrow['median_' . $pk . '_w'] !== null
                && $nrow['median_' . $pk . '_w'] !== ''
            ) {
                $keptPhase[] = (float)$nrow['median_' . $pk . '_w'];
            }
        }
        $usedPhase = array_slice($keptPhase, 0, HP_STANDBY_ROLLING_N);
        $phaseHouse[$pk] = [
            'kept_n' => count($keptPhase),
            's_w' => count($usedPhase) > 0 ? round(array_sum($usedPhase) / (float)count($usedPhase)) : null,
        ];
        $keptRes = [];
        foreach ($residualNights as $rrow) {
            if ((int)($rrow['qualified_' . $pk] ?? 0) === 1 && $rrow['residual_' . $pk . '_w'] !== null) {
                $keptRes[] = (float)$rrow['residual_' . $pk . '_w'];
            }
        }
        $usedRes = array_slice($keptRes, 0, HP_STANDBY_ROLLING_N);
        $phaseResidual[$pk] = [
            'kept_n' => count($keptRes),
            's_w' => count($usedRes) > 0 ? round(array_sum($usedRes) / (float)count($usedRes)) : null,
        ];
    }
}

$rowCount = 0;
$oldest = null;
$newest = null;
try {
    $meta = $pdo->query(
        'SELECT COUNT(*), MIN(night_date), MAX(night_date) FROM standby_nightly'
    )->fetch(PDO::FETCH_NUM);
    if (is_array($meta)) {
        $rowCount = (int)$meta[0];
        $oldest = $meta[1];
        $newest = $meta[2];
    }
} catch (Throwable $e) {
    // leave zeros
}

/**
 * @param mixed $v
 */
function hp_standby_fmt_w($v, int $decimals = 0): string
{
    if ($v === null || $v === '') {
        return '—';
    }
    return number_format((float)$v, $decimals, ',', '.') . ' W';
}

/**
 * Flag label for a nightly row.
 *
 * @param array<string, mixed> $row
 */
function hp_standby_row_flag(array $row): string
{
    if ((int)($row['generation_skip'] ?? 0) === 1) {
        return 'generation';
    }
    if ((int)($row['qualified'] ?? 0) !== 1) {
        return 'skipped';
    }
    if ((int)($row['outlier_dropped'] ?? 0) === 1) {
        return 'outlier';
    }
    return 'kept';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Standby consumption | Energy Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link rel="stylesheet" href="style.css">
</head>
<body class="p-4 md:p-8 bg-slate-50">

<div class="max-w-6xl mx-auto space-y-6">

    <header class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div class="flex items-center gap-3">
            <a href="index.php" class="w-10 h-10 rounded-2xl bg-white border border-slate-200 text-slate-600 flex items-center justify-center hover:bg-slate-50 transition-colors shadow-sm">
                <i data-lucide="arrow-left" class="w-5 h-5"></i>
            </a>
            <div>
                <h1 class="text-2xl font-black text-slate-900 tracking-tight">Standby consumption</h1>
                <p class="text-xs text-slate-400 mt-0.5">Night idle house load baseline</p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="index.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">
                <i data-lucide="activity" class="w-3.5 h-3.5 text-emerald-600"></i> Live Dashboard
            </a>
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
            <?= hp_nav_standby(true) ?>
            <?= hp_nav_battery() ?>
        </div>
    </header>

    <div class="card border-t-4 border-t-violet-600 space-y-4">
        <div class="flex flex-wrap items-center gap-2">
            <?php if ($trusted): ?>
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200">
                    <?= (int)HP_STANDBY_ROLLING_N ?>-night baseline
                </span>
            <?php else: ?>
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-amber-50 text-amber-900 border border-amber-200">
                    Warming up — not a reliable baseline yet
                </span>
                <span class="text-xs text-slate-500">
                    <?= (int)$keptN ?>/<?= (int)HP_STANDBY_ROLLING_N ?> kept nights
                    <?php if ($needK > 0): ?>
                        — need <?= (int)$needK ?> more
                    <?php endif; ?>
                </span>
            <?php endif; ?>
            <?php if ($windowOpen): ?>
                <span class="text-xs text-slate-400">Tonight's window is still open (not closed yet).</span>
            <?php endif; ?>
        </div>

        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-1">
                <?= $trusted ? 'Baseline standby' : 'Provisional standby' ?>
            </p>
            <p class="text-5xl font-black text-slate-900 tabular-nums tracking-tight">
                <?php if ($sW === null): ?>
                    —
                <?php else: ?>
                    <?= (int)$sW ?> <span class="text-2xl font-semibold text-slate-400">W</span>
                <?php endif; ?>
            </p>
            <p class="text-xs text-slate-500 mt-1">Mean of the last kept house nights, not last night’s median.</p>
        </div>

        <p class="text-sm text-slate-600 max-w-2xl">
            Idle window <span class="font-mono text-xs">01:00–05:00</span> local.
            House load <span class="font-mono text-xs">H = solar + P1 − battery</span> (charge positive).
            Each night: median of 1-min H; baseline: mean of the last <?= (int)HP_STANDBY_ROLLING_N ?> kept nights
            (coverage ≥ 80%, outliers dropped).
            A night with any generation in the window is not used.
        </p>
        <?php if ($hasPhaseP1): ?>
            <div class="grid grid-cols-3 gap-3">
                <?php foreach (['l1' => 'L1', 'l2' => 'L2', 'l3' => 'L3'] as $pk => $plab): ?>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= $plab ?> standby</p>
                        <p class="text-2xl font-black text-slate-900 tabular-nums">
                            <?= $phaseHouse[$pk]['s_w'] === null ? '—' : ((int)$phaseHouse[$pk]['s_w'] . ' W') ?>
                        </p>
                        <p class="text-xs text-slate-500"><?= (int)$phaseHouse[$pk]['kept_n'] ?>/<?= (int)HP_STANDBY_ROLLING_N ?> kept</p>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="text-xs text-slate-500">L1/L2/L3 standby is that phase’s house load, not residual.</p>
        <?php endif; ?>
    </div>

    <details class="card group">
        <summary class="cursor-pointer list-none flex items-center justify-between gap-3">
            <span class="text-lg font-bold text-slate-900 flex items-center gap-2">
                <i data-lucide="list" class="w-5 h-5 text-violet-600"></i>
                Nightly medians
            </span>
            <i data-lucide="chevron-down" class="w-4 h-4 text-slate-400 group-open:rotate-180 transition-transform"></i>
        </summary>
        <div class="mt-3">
        <?php if ($nights === []): ?>
            <p class="text-sm text-slate-500">
                No closed nights yet. Rows appear after
                <code class="text-xs bg-slate-100 px-1 rounded">rollup.py -daily</code>
                (typically 00:05; newest idle night is one night behind).
            </p>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase tracking-wider text-slate-400 border-b border-slate-100">
                            <th class="py-2 pr-4 font-semibold">Night</th>
                            <th class="py-2 pr-4 font-semibold">Median</th>
                            <?php if ($hasPhaseP1): ?>
                                <th class="py-2 pr-4 font-semibold">L1</th>
                                <th class="py-2 pr-4 font-semibold">L2</th>
                                <th class="py-2 pr-4 font-semibold">L3</th>
                            <?php endif; ?>
                            <th class="py-2 pr-4 font-semibold">Samples</th>
                            <th class="py-2 pr-4 font-semibold">Coverage</th>
                            <th class="py-2 pr-4 font-semibold">Flag</th>
                            <th class="py-2 pr-4 font-semibold">Residual</th>
                            <?php if ($hasPhaseP1): ?>
                                <th class="py-2 pr-4 font-semibold">R L1</th>
                                <th class="py-2 pr-4 font-semibold">R L2</th>
                                <th class="py-2 pr-4 font-semibold">R L3</th>
                            <?php endif; ?>
                            <th class="py-2 font-semibold">Circuit</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach ($nights as $row): ?>
                            <?php
                            $flag = hp_standby_row_flag($row);
                            $flagClass = 'text-slate-600';
                            if ($flag === 'kept') {
                                $flagClass = 'text-emerald-700';
                            } elseif ($flag === 'outlier') {
                                $flagClass = 'text-rose-700';
                            } elseif ($flag === 'skipped' || $flag === 'generation') {
                                $flagClass = 'text-amber-700';
                            }
                            ?>
                            <tr>
                                <td class="py-2 pr-4 font-mono text-xs text-slate-700"><?= htmlspecialchars((string)$row['night_date'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2 pr-4 font-mono tabular-nums"><?= hp_standby_fmt_w($row['median_w'], 0) ?></td>
                                <?php if ($hasPhaseP1): ?>
                                    <td class="py-2 pr-4 font-mono tabular-nums"><?= hp_standby_fmt_w($row['median_l1_w'] ?? null, 0) ?></td>
                                    <td class="py-2 pr-4 font-mono tabular-nums"><?= hp_standby_fmt_w($row['median_l2_w'] ?? null, 0) ?></td>
                                    <td class="py-2 pr-4 font-mono tabular-nums"><?= hp_standby_fmt_w($row['median_l3_w'] ?? null, 0) ?></td>
                                <?php endif; ?>
                                <td class="py-2 pr-4 font-mono text-xs text-slate-500"><?= (int)$row['sample_count'] ?>/<?= (int)$row['expected_count'] ?></td>
                                <td class="py-2 pr-4 font-mono text-xs text-slate-500"><?= htmlspecialchars(number_format((float)$row['coverage_pct'], 0), ENT_QUOTES, 'UTF-8') ?>%</td>
                                <td class="py-2 text-xs font-semibold <?= $flagClass ?>"><?= htmlspecialchars($flag, ENT_QUOTES, 'UTF-8') ?></td>
                                <?php
                                $resRow = $residualByDate[(string)$row['night_date']] ?? null;
                                $rTxt = '—';
                                $rFlag = '';
                                if (is_array($resRow) && (int)($resRow['qualified'] ?? 0) === 1 && $resRow['residual_w'] !== null) {
                                    $rTxt = hp_standby_fmt_w($resRow['residual_w'], 0);
                                    $bits = [];
                                    if ((int)($resRow['incomplete'] ?? 0) === 1) {
                                        $bits[] = 'incomplete';
                                    }
                                    if ((int)($resRow['over_accounted'] ?? 0) === 1) {
                                        $bits[] = 'over-accounted';
                                    }
                                    $rFlag = implode(', ', $bits);
                                } elseif (is_array($resRow) && !empty($resRow['skip_reason'])) {
                                    $rFlag = (string)$resRow['skip_reason'];
                                }
                                ?>
                                <td class="py-2 pr-4 font-mono tabular-nums"><?= htmlspecialchars($rTxt, ENT_QUOTES, 'UTF-8') ?></td>
                                <?php if ($hasPhaseP1): ?>
                                    <td class="py-2 pr-4 font-mono tabular-nums"><?= (is_array($resRow) && (int)($resRow['qualified_l1'] ?? 0) === 1) ? hp_standby_fmt_w($resRow['residual_l1_w'], 0) : '—' ?></td>
                                    <td class="py-2 pr-4 font-mono tabular-nums"><?= (is_array($resRow) && (int)($resRow['qualified_l2'] ?? 0) === 1) ? hp_standby_fmt_w($resRow['residual_l2_w'], 0) : '—' ?></td>
                                    <td class="py-2 pr-4 font-mono tabular-nums"><?= (is_array($resRow) && (int)($resRow['qualified_l3'] ?? 0) === 1) ? hp_standby_fmt_w($resRow['residual_l3_w'], 0) : '—' ?></td>
                                <?php endif; ?>
                                <td class="py-2 text-xs text-slate-500" title="incomplete = thin meter left out of the sum; night still counted"><?= htmlspecialchars($rFlag, ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-slate-500 mt-2">Circuit incomplete means that night left a thin meter out of Σ Cᵢ; the night still counts.</p>
        <?php endif; ?>
        </div>
    </details>

    <div class="card border-t-4 border-t-amber-500 space-y-4">
        <h2 class="text-lg font-bold text-slate-900">Unknown residual</h2>
        <?php if ($standbyMeters === []): ?>
            <p class="text-sm text-slate-600">No power meters are marked <strong>use for standby consumption</strong>. Map them in Settings → WanOS bridge.</p>
        <?php elseif ($circuitNever): ?>
            <p class="text-sm text-rose-700">Circuit nights have not been computed yet. Residual is unknown (not 0). Run <code class="text-xs bg-slate-100 px-1 rounded">rollup.py -daily</code> after WanOS G28 is live.</p>
        <?php else: ?>
            <?php if (!$pullOk): ?>
                <p class="text-sm text-amber-800 bg-amber-50 border border-amber-100 rounded-xl px-3 py-2">
                    WanOS circuit pull is stale<?= $pullErr !== '' ? ': ' . htmlspecialchars($pullErr, ENT_QUOTES, 'UTF-8') : '' ?>.
                    Showing last derived circuit nights.
                </p>
            <?php endif; ?>
            <div class="flex flex-wrap items-center gap-2">
                <?php if (!empty($rBase['trusted'])): ?>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200">21-night residual</span>
                <?php else: ?>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-amber-50 text-amber-900 border border-amber-200">Warming up residual</span>
                    <span class="text-xs text-slate-500"><?= (int)$rBase['kept_n'] ?>/<?= (int)HP_STANDBY_ROLLING_N ?> residual nights</span>
                <?php endif; ?>
                <?php if (!empty($rBase['over'])): ?>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-rose-50 text-rose-800 border border-rose-200">over-accounted</span>
                <?php endif; ?>
                <?php if (!empty($rBase['incomplete'])): ?>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-amber-50 text-amber-900 border border-amber-200">incomplete</span>
                <?php endif; ?>
            </div>
            <?php if (!empty($rBase['incomplete'])): ?>
                <p class="text-xs text-amber-800">Incomplete: a counted residual night left a thin standby meter out of the meter sum. The night still counts.</p>
            <?php endif; ?>
            <p class="text-5xl font-black text-slate-900 tabular-nums tracking-tight">
                <?php if ($rBase['s_w'] === null): ?>
                    —
                <?php else: ?>
                    <?= (int)$rBase['s_w'] ?> <span class="text-2xl font-semibold text-slate-400">W</span>
                <?php endif; ?>
            </p>
            <p class="text-xs text-slate-500">Mean of the last qualified residual nights. This night set can differ from the house headline.</p>
            <p class="text-sm text-slate-600">R = H − Σ Cᵢ on the same 01:00–05:00 window. Negative residual is shown, not clamped. Incomplete means a thin meter was left out of Σ Cᵢ; the night still counts.</p>
            <?php if ($hasPhaseP1): ?>
                <div class="grid grid-cols-3 gap-3">
                    <?php foreach (['l1' => 'L1', 'l2' => 'L2', 'l3' => 'L3'] as $pk => $plab): ?>
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-slate-400"><?= $plab ?> residual</p>
                            <p class="text-2xl font-black text-slate-900 tabular-nums">
                                <?= $phaseResidual[$pk]['s_w'] === null ? '—' : ((int)$phaseResidual[$pk]['s_w'] . ' W') ?>
                            </p>
                            <p class="text-xs text-slate-500"><?= (int)$phaseResidual[$pk]['kept_n'] ?>/<?= (int)HP_STANDBY_ROLLING_N ?> nights</p>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="text-xs text-slate-500">If a phase residual equals that phase’s standby, no meter assigned to that phase was subtracted.</p>
                <?php if ($unknownStandbyPhase): ?>
                    <p class="text-xs text-amber-800">A standby meter still has phase unknown. Unknown meters count in the total residual only, so L1/L2/L3 residual can match L1/L2/L3 standby. Set the phase in Settings.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($focusNight !== ''): ?>
                <details class="group">
                <summary class="cursor-pointer list-none flex items-center justify-between gap-3">
                    <span class="text-sm font-semibold text-slate-800">Circuits on <?= htmlspecialchars($focusNight, ENT_QUOTES, 'UTF-8') ?></span>
                    <i data-lucide="chevron-down" class="w-4 h-4 text-slate-400 group-open:rotate-180 transition-transform"></i>
                </summary>
                <div class="overflow-x-auto mt-2">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs uppercase tracking-wider text-slate-400 border-b border-slate-100">
                                <th class="py-2 pr-4 font-semibold">Meter</th>
                                <th class="py-2 pr-4 font-semibold">Phase</th>
                                <th class="py-2 pr-4 font-semibold">Median</th>
                                <th class="py-2 pr-4 font-semibold">Coverage</th>
                                <th class="py-2 font-semibold">Qualify</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($circuitRows as $cr): ?>
                                <tr>
                                    <td class="py-2 pr-4"><?= htmlspecialchars((string)$cr['display_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="py-2 pr-4 font-mono text-xs"><?= htmlspecialchars((string)($cr['phase'] ?? 'unknown'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="py-2 pr-4 font-mono"><?= $cr['median_w'] === null ? '—' : hp_standby_fmt_w($cr['median_w'], 0) ?></td>
                                    <td class="py-2 pr-4 font-mono text-xs"><?= $cr['coverage_pct'] === null ? '—' : htmlspecialchars(number_format((float)$cr['coverage_pct'], 0), ENT_QUOTES, 'UTF-8') . '%' ?></td>
                                    <td class="py-2 text-xs"><?= ((int)($cr['qualified'] ?? 0) === 1) ? 'ok' : 'thin' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (is_array($focusResidual) && (int)($focusResidual['qualified'] ?? 0) === 1): ?>
                    <p class="text-sm text-slate-600">Night sum Σ Cᵢ = <?= hp_standby_fmt_w($focusResidual['sum_c_w'], 0) ?>;
                        R = <?= hp_standby_fmt_w($focusResidual['residual_w'], 0) ?>
                        <?php if ((int)($focusResidual['incomplete'] ?? 0) === 1): ?>
                            <span class="text-amber-800 font-semibold">incomplete</span>
                            <span class="text-xs text-amber-800">Thin meter left out of Σ Cᵢ; this night still counts.</span>
                        <?php endif; ?>
                        <?php if ((int)($focusResidual['over_accounted'] ?? 0) === 1): ?>
                            <span class="text-rose-700 font-semibold">over-accounted</span>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <details class="card group">
        <summary class="cursor-pointer list-none flex items-center justify-between gap-3">
            <span class="text-sm font-bold uppercase tracking-wider text-slate-500">Technical</span>
            <i data-lucide="chevron-down" class="w-4 h-4 text-slate-400 group-open:rotate-180 transition-transform"></i>
        </summary>
        <div class="mt-4 grid gap-4 md:grid-cols-2 text-sm text-slate-700">
            <div class="space-y-1">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Definition</h3>
                <p>Idle window 01:00–05:00 local (240 one-minute slots).</p>
                <p class="font-mono text-xs">H = max(0, solar + P1 − battery)</p>
                <p>Headline S = mean of last <?= (int)HP_STANDBY_ROLLING_N ?> kept nightly medians.</p>
            </div>
            <div class="space-y-1">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Tonight / last close</h3>
                <p>Window now: <?= $windowOpen ? 'open' : ($tonightClosed ? 'today closed' : 'outside idle hours') ?>.</p>
                <?php if (is_array($lastClosed)): ?>
                    <p>Last row: <span class="font-mono text-xs"><?= htmlspecialchars((string)$lastClosed['night_date'], ENT_QUOTES, 'UTF-8') ?></span>
                        — <?= (int)$lastClosed['sample_count'] ?>/<?= (int)$lastClosed['expected_count'] ?>
                        (<?= htmlspecialchars(number_format((float)$lastClosed['coverage_pct'], 1), ENT_QUOTES, 'UTF-8') ?>%)</p>
                    <p>computed_at: <span class="font-mono text-xs"><?= htmlspecialchars((string)$lastClosed['computed_at'], ENT_QUOTES, 'UTF-8') ?></span></p>
                <?php else: ?>
                    <p>No closed night rows yet.</p>
                <?php endif; ?>
            </div>
            <div class="space-y-1">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Set math</h3>
                <p>Kept n = <?= (int)$keptN ?>; skipped = <?= (int)$base['skipped_n'] ?>; outliers = <?= (int)$base['outlier_n'] ?>.</p>
                <p>Need K for baseline = <?= (int)$needK ?>.</p>
                <p>S raw = <?= $sRaw === null ? '—' : htmlspecialchars(number_format((float)$sRaw, 3, '.', ''), ENT_QUOTES, 'UTF-8') . ' W' ?>
                    (<?= $trusted ? 'trusted' : 'provisional' ?>).</p>
            </div>
            <div class="space-y-1">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Outlier rule</h3>
                <p>Drop if median &gt; <?= htmlspecialchars((string)HP_STANDBY_OUTLIER_MULT, ENT_QUOTES, 'UTF-8') ?>× median of other qualified nights in the recent pool (<?= (int)HP_STANDBY_OUTLIER_POOL ?>).</p>
                <?php if ($outlierRef !== null && is_array($lastKept)): ?>
                    <p>Ref vs last kept (<?= htmlspecialchars((string)$lastKept['night_date'], ENT_QUOTES, 'UTF-8') ?>):
                        <?= hp_standby_fmt_w($outlierRef, 1) ?> → threshold
                        <?= hp_standby_fmt_w($outlierRef * HP_STANDBY_OUTLIER_MULT, 1) ?></p>
                <?php endif; ?>
            </div>
            <div class="space-y-1">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Series inputs (last kept night)</h3>
                <?php if (is_array($lastKept)): ?>
                    <p class="font-mono text-xs">
                        min <?= hp_standby_fmt_w($lastKept['h_min_w'], 0) ?>
                        · P25 <?= hp_standby_fmt_w($lastKept['h_p25_w'], 0) ?>
                        · median <?= hp_standby_fmt_w($lastKept['median_w'], 0) ?>
                        · P75 <?= hp_standby_fmt_w($lastKept['h_p75_w'], 0) ?>
                        · max <?= hp_standby_fmt_w($lastKept['h_max_w'], 0) ?>
                    </p>
                <?php else: ?>
                    <p>—</p>
                <?php endif; ?>
            </div>
            <div class="space-y-1">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Warehouse</h3>
                <p>Table <code class="text-xs bg-slate-100 px-1 rounded">standby_nightly</code> — <?= (int)$rowCount ?> row(s).</p>
                <p>Span: <?= $oldest ? htmlspecialchars((string)$oldest, ENT_QUOTES, 'UTF-8') : '—' ?>
                    → <?= $newest ? htmlspecialchars((string)$newest, ENT_QUOTES, 'UTF-8') : '—' ?></p>
                <p class="text-xs text-slate-500">Refresh: <code class="bg-slate-100 px-1 rounded">rollup.py -daily</code>
                    (step standby) or CLI <code class="bg-slate-100 px-1 rounded">standby_nightly.py --ensure</code>.
                    No page-load recompute (newest closed night lags until next -daily).</p>
            </div>
            <div class="space-y-1 md:col-span-2">
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Exclusions</h3>
                <p>A night with any <span class="font-mono text-xs">solar_power &gt; 0</span> in 01:00–05:00 is not used for standby.</p>
                <p>Per-phase house uses <span class="font-mono text-xs">H_Lx = max(0, P1_Lx − battery_Lx)</span> on kept nights.</p>
                <p>Incomplete: a counted residual night omitted a thin standby meter from Σ Cᵢ. The night still counts. Unknown meter phase marks per-phase residual incomplete; the total residual badge uses the thin-meter flag only.</p>
            </div>
        </div>
    </details>

</div>

<script>lucide.createIcons();</script>
</body>
</html>
