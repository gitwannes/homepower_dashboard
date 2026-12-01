<?php
# --- file: marstek/index.php ---
/**
 * B1 Marstek status page (/marstek): live SOC/W, link, faults, heartbeat.
 * Same admin unlock as Settings. No history charts; no policy controls.
 */
date_default_timezone_set('Europe/Brussels');
require_once dirname(__DIR__) . '/site_settings.php';

$hp = hp_boot();
hp_require_ready($hp);
$settings = $hp['settings'];
$stored = $hp['stored'];
$pageTitle = trim((string)($settings['site_page_title'] ?? '')) ?: 'Energy Dashboard';

$configured = hp_integration_filled($settings, 'marstek');
$active = hp_integration_active($settings, 'marstek', $stored);

$hbRaw = trim((string)($settings['marstek_poller_heartbeat_ts'] ?? ''));
$hbTs = is_numeric($hbRaw) ? (int)$hbRaw : 0;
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
    'fault_code' => null,
    'fault_label' => '',
    'p1_grid_w' => null,
    'ts' => null,
];
$liveRaw = trim((string)($settings['marstek_live_json'] ?? ''));
if ($liveRaw !== '') {
    $decoded = json_decode($liveRaw, true);
    if (is_array($decoded)) {
        $live = array_merge($live, $decoded);
    }
}

$ip = trim((string)($settings['marstek_ip'] ?? ''));
$unit = trim((string)($settings['marstek_unit_id'] ?? '1'));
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
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Battery observe (B1)</p>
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
                    <p class="text-xs text-slate-500">SOC</p>
                    <p class="text-xl font-mono font-semibold">
                        <?= $live['soc_pct'] !== null && $live['soc_pct'] !== ''
                            ? htmlspecialchars(number_format((float)$live['soc_pct'], 1), ENT_QUOTES, 'UTF-8') . '%'
                            : '—' ?>
                    </p>
                </div>
                <div>
                    <p class="text-xs text-slate-500">Battery W (L6)</p>
                    <p class="text-xl font-mono font-semibold">
                        <?= $live['ac_power_w'] !== null && $live['ac_power_w'] !== ''
                            ? htmlspecialchars((string)(int)$live['ac_power_w'], ENT_QUOTES, 'UTF-8') . ' W'
                            : '—' ?>
                    </p>
                    <p class="text-[10px] text-slate-400">+ charge / - discharge</p>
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

        <section class="bg-white border border-slate-200 rounded-2xl p-6 space-y-2 shadow-sm text-sm">
            <h2 class="text-sm font-bold uppercase tracking-wider text-slate-500">Config</h2>
            <p>IP: <span class="font-mono"><?= htmlspecialchars($ip, ENT_QUOTES, 'UTF-8') ?></span></p>
            <p>Unit ID: <span class="font-mono"><?= htmlspecialchars($unit, ENT_QUOTES, 'UTF-8') ?></span></p>
            <p class="text-xs text-slate-500">Register map: <code>marstek/registers.py</code> (update when the unit arrives). No control writes in B1. Change IP / unit ID under Settings (same admin unlock).</p>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
