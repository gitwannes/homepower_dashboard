<?php
# --- file: site_settings.php ---
/**
 * Site settings in meter_history.db (A6).
 * Key names and the x1.05 spike rule match site_config.py.
 * DB_BACKUP_ENCRYPTION_KEY is never read or stored here.
 */
require_once __DIR__ . '/virtual_meters.php';

/**
 * Database path. Matches index.php. HP_DB_FILE is a local test override only.
 */
function hp_db_path(): string
{
    $override = getenv('HP_DB_FILE');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $isSynology = file_exists('/etc/synoinfo.conf') || file_exists('/etc.defaults/synoinfo.conf');
    if (!$isSynology) {
        if (file_exists('/var/log/p1/meter_history.db') || (is_dir('/var/log/p1') && is_readable('/var/log/p1'))) {
            return '/var/log/p1/meter_history.db';
        }
        if (file_exists('/dev/shm/meter_history.db') || (is_dir('/dev/shm') && is_readable('/dev/shm'))) {
            return '/dev/shm/meter_history.db';
        }
    }
    return __DIR__ . '/meter_history.db';
}

/**
 * A32: slug for CSV export filenames. Uses the stored plant_id; when empty, the site_title.
 * Each run of non-alphanumerics becomes '-' (operator 2026-12-09). Returns '' if nothing usable remains.
 *
 * @param array<string, string> $settings merged settings
 * @return string
 */
function hp_export_plant_slug(array $settings): string
{
    $raw = trim((string)($settings['plant_id'] ?? ''));
    if ($raw === '') {
        $raw = trim((string)($settings['site_title'] ?? ''));
    }
    return trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $raw), '-');
}

/**
 * Display defaults. Stored rows override these.
 *
 * @return array<string, string>
 */
function hp_setting_defaults(): array
{
    return [
        'p1_ip' => '',
        // H5: HomeWizard smart-meter unique_id stamped on Find/pick (auto-refind match key).
        'p1_unique_id' => '',
        'sma_ip' => '',
        'sma_user' => '',
        'sma_password' => '',
        'sunnywebbox_ip' => '',
        'sunnywebbox_password' => '',
        'site_title' => 'Energy Dashboard',
        // A32: plant ID for CSV export filenames (uppercase letters and digits, max 16).
        'plant_id' => '',
        'site_tagline' => 'Home Energy Hub',
        'site_page_title' => 'Energy Dashboard',
        'sunnyportal_user' => '',
        'sunnyportal_password' => '',
        'sunnyportal_plant_id' => '',
        'sunnyportal_timezone' => '',
        'max_inverter_ac_w' => '12000',
        'pac_night_start' => '22',
        'pac_night_end' => '5',
        'pac_shoulder_start' => '20',
        'pac_shoulder_end' => '6',
        'pac_rad_floor' => '5',
        'fluvius_ean_electricity' => '',
        'fluvius_ean_gas' => '',
        'marstek_ip' => '',
        'marstek_unit_id' => '1',
        // W4b: battery phase for per-phase standby (L1 / L2 / L3 or empty).
        'battery_phase' => '',
        'site_lat' => '',
        'site_lon' => '',
        // Raw Meter Registers optional rows (default on). '0' hides the row.
        'raw_show_import_t1' => '1',
        'raw_show_import_t2' => '1',
        'raw_show_export_t1' => '1',
        'raw_show_export_t2' => '1',
        'raw_show_solar_today' => '1',
        'raw_show_solar_lifetime' => '1',
        // W2 WanOS bridge (display only)
        'wanos_ip' => '',
        'wanos_api_key' => '',
    ];
}

/**
 * Optional Raw Meter Registers rows controlled from Settings (default on).
 *
 * @return array<string, string> setting key => label
 */
function hp_raw_optional_meter_labels(): array
{
    return [
        'raw_show_import_t1' => 'Peak Import T1 (1.8.1)',
        'raw_show_import_t2' => 'Off-peak Import T2 (1.8.2)',
        'raw_show_export_t1' => 'Peak Export T1 (2.8.1)',
        'raw_show_export_t2' => 'Off-peak Export T2 (2.8.2)',
        'raw_show_solar_today' => 'Solar Generated Today',
        'raw_show_solar_lifetime' => 'Solar Lifetime Yield',
    ];
}

/**
 * Whether an optional raw-register row should be shown. Missing key => on.
 *
 * @param array<string, string> $settings
 */
function hp_raw_show_optional(array $settings, string $key): bool
{
    if (!array_key_exists($key, hp_raw_optional_meter_labels())) {
        return true;
    }
    $raw = isset($settings[$key]) ? trim((string)$settings[$key]) : '1';
    return $raw !== '0';
}

/**
 * PVGIS seed for inclination 30. kWh is the form default; irr is inserted only
 * when a month row is missing. Saves never overwrite expected_irr.
 *
 * @return array<int, array{kwh: float, irr: float}>
 */
function hp_month_seed(): array
{
    return [
        1 => ['kwh' => 23.1, 'irr' => 27.9],
        2 => ['kwh' => 44.5, 'irr' => 54.5],
        3 => ['kwh' => 63.5, 'irr' => 79.5],
        4 => ['kwh' => 91.4, 'irr' => 118.0],
        5 => ['kwh' => 110.0, 'irr' => 145.0],
        6 => ['kwh' => 102.0, 'irr' => 138.0],
        7 => ['kwh' => 112.0, 'irr' => 152.0],
        8 => ['kwh' => 102.0, 'irr' => 137.0],
        9 => ['kwh' => 73.4, 'irr' => 96.7],
        10 => ['kwh' => 53.5, 'irr' => 68.3],
        11 => ['kwh' => 29.9, 'irr' => 36.7],
        12 => ['kwh' => 18.1, 'irr' => 21.9],
    ];
}

function hp_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function hp_pdo(): PDO
{
    $pdo = new PDO('sqlite:' . hp_db_path());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    return $pdo;
}

/**
 * W4c: partial indexes so existence probes on readings do not scan the table.
 */
function hp_ensure_readings_probe_indexes(PDO $pdo): void
{
    try {
        $stmt = $pdo->query('PRAGMA table_info(readings)');
        if ($stmt === false) {
            return;
        }
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $info) {
            $cols[(string)($info['name'] ?? '')] = true;
        }
    } catch (Throwable $e) {
        // readings may be absent on an empty install.
        return;
    }
    $stmts = [];
    if (isset($cols['power_l1_w'], $cols['power_l2_w'], $cols['power_l3_w'])) {
        $stmts[] = 'CREATE INDEX IF NOT EXISTS idx_readings_p1_phases_nn ON readings(timestamp) WHERE power_l1_w IS NOT NULL AND power_l2_w IS NOT NULL AND power_l3_w IS NOT NULL';
    }
    if (isset($cols['wind_speed'])) {
        $stmts[] = 'CREATE INDEX IF NOT EXISTS idx_readings_wind_nn ON readings(timestamp) WHERE wind_speed IS NOT NULL';
    }
    if (isset($cols['temp_module'])) {
        $stmts[] = 'CREATE INDEX IF NOT EXISTS idx_readings_temp_module_nn ON readings(timestamp) WHERE temp_module IS NOT NULL';
    }
    if (isset($cols['solar_radiation'])) {
        $stmts[] = 'CREATE INDEX IF NOT EXISTS idx_readings_solar_rad_nn ON readings(timestamp) WHERE solar_radiation IS NOT NULL';
    }
    if (isset($cols['gas'])) {
        $stmts[] = 'CREATE INDEX IF NOT EXISTS idx_readings_gas_nn ON readings(timestamp) WHERE gas IS NOT NULL';
    }
    foreach ($stmts as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            // Index create can fail on a missing column or a busy warehouse.
        }
    }
}

function hp_ensure_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS app_settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS app_admin (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            password_hash TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS expected_monthly (
            id INTEGER PRIMARY KEY,
            month INTEGER NOT NULL,
            inclination INTEGER NOT NULL,
            expected_kwh REAL NOT NULL,
            expected_irr REAL NOT NULL,
            UNIQUE(month, inclination)
        )'
    );
    // A14 virtual meters (not a purgeable derived table).
    if (function_exists('hp_vm_ensure_schema')) {
        hp_vm_ensure_schema($pdo);
    }
    hp_ensure_readings_probe_indexes($pdo);
}

/**
 * @return array<string, string>
 */
function hp_read_env(): array
{
    $candidates = [
        __DIR__ . '/.env',
        dirname(__DIR__) . '/.env',
    ];
    $envPath = null;
    foreach ($candidates as $candidate) {
        if (file_exists($candidate) && is_readable($candidate)) {
            $envPath = $candidate;
            break;
        }
    }
    if ($envPath === null) {
        return [];
    }
    $config = [];
    $lines = file($envPath, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return [];
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (strpos($line, '=') === false) {
            continue;
        }
        list($key, $value) = explode('=', $line, 2);
        $config[trim($key)] = trim(trim($value), "'\"");
    }
    return $config;
}

/**
 * @return array<string, string>
 */
function hp_load_stored(PDO $pdo): array
{
    hp_ensure_schema($pdo);
    $stored = [];
    $stmt = $pdo->query('SELECT key, value FROM app_settings');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $stored[(string)$row['key']] = $row['value'] === null ? '' : (string)$row['value'];
    }
    return $stored;
}

/**
 * @param array<string, string> $stored
 * @return array<string, string>
 */
function hp_merge_settings(array $stored): array
{
    $merged = hp_setting_defaults();
    foreach ($stored as $key => $value) {
        $merged[$key] = $value;
    }
    return $merged;
}

function hp_admin_hash(PDO $pdo): ?string
{
    hp_ensure_schema($pdo);
    $stmt = $pdo->query('SELECT password_hash FROM app_admin WHERE id = 1');
    $hash = $stmt->fetchColumn();
    if ($hash === false || $hash === null || $hash === '') {
        return null;
    }
    return (string)$hash;
}

function hp_admin_ok(PDO $pdo, string $password): bool
{
    $hash = hp_admin_hash($pdo);
    if ($hash === null || $password === '') {
        return false;
    }
    return password_verify($password, $hash);
}

/**
 * @param array<string, string> $stored
 */
function hp_is_configured(array $stored): bool
{
    return isset($stored['p1_ip']) && trim($stored['p1_ip']) !== '';
}

/**
 * Open the database and ensure tables. Settings come from app_settings only.
 *
 * mode: need_admin | need_config | ready
 *
 * @return array{mode: string, pdo: PDO, db: string, settings: array<string, string>, stored: array<string, string>}
 */
function hp_boot(): array
{
    $pdo = hp_pdo();
    hp_ensure_schema($pdo);
    $stored = hp_load_stored($pdo);
    $settings = hp_merge_settings($stored);
    if (hp_admin_hash($pdo) === null) {
        $mode = 'need_admin';
    } elseif (!hp_is_configured($stored)) {
        $mode = 'need_config';
    } else {
        $mode = 'ready';
    }
    return [
        'mode' => $mode,
        'pdo' => $pdo,
        'db' => hp_db_path(),
        'settings' => $settings,
        'stored' => $stored,
    ];
}

/**
 * Send every page except the settings screen to settings.php until setup is done.
 *
 * @param array{mode: string} $boot
 */
function hp_require_ready(array $boot): void
{
    if ($boot['mode'] === 'ready') {
        return;
    }
    header('Location: settings.php');
    exit;
}

/**
 * @param array<string, string> $settings
 * @return array{cap: float, rad: float, night_start: int, night_end: int, shoulder_start: int, shoulder_end: int}
 */
function hp_pac_limits(array $settings): array
{
    $nameplate = hp_positive_float(isset($settings['max_inverter_ac_w']) ? $settings['max_inverter_ac_w'] : '', 12000.0);
    $radRaw = isset($settings['pac_rad_floor']) ? $settings['pac_rad_floor'] : '5';
    $rad = is_numeric($radRaw) ? (float)$radRaw : 5.0;
    if ($rad < 0) {
        $rad = 5.0;
    }
    return [
        'cap' => $nameplate * 1.05,
        'rad' => $rad,
        'night_start' => hp_bounded_int(isset($settings['pac_night_start']) ? $settings['pac_night_start'] : '', 22, 0, 23),
        'night_end' => hp_bounded_int(isset($settings['pac_night_end']) ? $settings['pac_night_end'] : '', 5, 0, 23),
        'shoulder_start' => hp_bounded_int(isset($settings['pac_shoulder_start']) ? $settings['pac_shoulder_start'] : '', 20, 0, 23),
        'shoulder_end' => hp_bounded_int(isset($settings['pac_shoulder_end']) ? $settings['pac_shoulder_end'] : '', 6, 0, 23),
    ];
}

function hp_positive_float(string $raw, float $default): float
{
    if (!is_numeric($raw)) {
        return $default;
    }
    $value = (float)$raw;
    if ($value <= 0) {
        return $default;
    }
    return $value;
}

function hp_bounded_int(string $raw, int $default, int $low, int $high): int
{
    if (!is_numeric($raw)) {
        return $default;
    }
    $value = (int)round((float)$raw);
    if ($value < $low || $value > $high) {
        return $default;
    }
    return $value;
}

/**
 * Publish chart gates for analytics.php sanitize_pac_w.
 *
 * @param array<string, string> $settings
 */
function hp_publish_pac(array $settings): void
{
    $pac = hp_pac_limits($settings);
    $GLOBALS['HP_PAC_CAP'] = $pac['cap'];
    $GLOBALS['HP_PAC_RAD'] = $pac['rad'];
    $GLOBALS['HP_PAC_NIGHT_START'] = $pac['night_start'];
    $GLOBALS['HP_PAC_NIGHT_END'] = $pac['night_end'];
    $GLOBALS['HP_PAC_SHOULDER_START'] = $pac['shoulder_start'];
    $GLOBALS['HP_PAC_SHOULDER_END'] = $pac['shoulder_end'];
}

/**
 * @return array<int, float>
 */
function hp_monthly_kwh(PDO $pdo): array
{
    $seed = hp_month_seed();
    $out = [];
    for ($month = 1; $month <= 12; $month++) {
        $out[$month] = $seed[$month]['kwh'];
    }
    $stmt = $pdo->query('SELECT month, expected_kwh FROM expected_monthly WHERE inclination = 30');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $month = (int)$row['month'];
        if ($month >= 1 && $month <= 12) {
            $out[$month] = (float)$row['expected_kwh'];
        }
    }
    return $out;
}

/**
 * Update expected_kwh only. Insert a missing month with the seed irradiance.
 *
 * @param array<int, float> $kwhByMonth
 */
function hp_save_monthly(PDO $pdo, array $kwhByMonth): void
{
    $seed = hp_month_seed();
    $select = $pdo->prepare('SELECT 1 FROM expected_monthly WHERE month = ? AND inclination = 30');
    $update = $pdo->prepare('UPDATE expected_monthly SET expected_kwh = ? WHERE month = ? AND inclination = 30');
    $insert = $pdo->prepare(
        'INSERT INTO expected_monthly (month, inclination, expected_kwh, expected_irr) VALUES (?, 30, ?, ?)'
    );
    for ($month = 1; $month <= 12; $month++) {
        $kwh = $kwhByMonth[$month];
        $select->execute([$month]);
        if ($select->fetchColumn() !== false) {
            $update->execute([$kwh, $month]);
            continue;
        }
        $insert->execute([$month, $kwh, $seed[$month]['irr']]);
    }
}

/**
 * @param array<string, string> $values
 */
function hp_write_settings(PDO $pdo, array $values): void
{
    $stmt = $pdo->prepare('INSERT OR REPLACE INTO app_settings (key, value) VALUES (?, ?)');
    foreach ($values as $key => $value) {
        $stmt->execute([$key, $value]);
    }
}

/**
 * Stored device password, unless the operator unlocked the field and typed a new one.
 * An unlocked empty field does not clear the stored password (use $clear for that).
 */
function hp_resolve_password(
    string $existing,
    string $posted,
    bool $touched,
    bool $wasSet,
    bool $clear = false
): string {
    if ($clear) {
        return '';
    }
    if (!$wasSet) {
        return $posted;
    }
    if (!$touched || $posted === '') {
        return $existing;
    }
    return $posted;
}

/**
 * B99: Battery header nav pill (links to /marstek). Always shown; not gated on Marstek active.
 * Pages live in the app root, so the relative target is marstek/.
 */
function hp_nav_battery(): string
{
    return '<a href="marstek/" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">'
        . '<i data-lucide="battery" class="w-3.5 h-3.5 text-orange-500"></i> Battery</a>';
}

/**
 * B99: run `logger.py -poll -force` once (shared by the dashboard fatal-card GET
 * and the Settings "Poll now" POST).
 *
 * code -1 means logger.py is missing; otherwise code is the process exit code.
 *
 * @return array{ok: bool, code: int, cmd: string, output: string, error: string}
 */
function hp_run_logger_poll(): array
{
    $pyScript = __DIR__ . '/logger.py';
    if (!file_exists($pyScript)) {
        return [
            'ok' => false,
            'code' => -1,
            'cmd' => '',
            'output' => '',
            'error' => 'logger.py not found at ' . $pyScript,
        ];
    }

    // Newest Package Center / versioned Python (hp_python_bin below).
    $pyBin = hp_python_bin();

    $lines = [];
    $returnCode = 0;
    $cmd = "{$pyBin} " . escapeshellarg($pyScript) . " -poll -force 2>&1";
    exec($cmd, $lines, $returnCode);

    return [
        'ok' => $returnCode === 0,
        'code' => (int)$returnCode,
        'cmd' => $cmd,
        'output' => implode("\n", $lines),
        'error' => '',
    ];
}

/**
 * True when top_records has at least one weather single (A11 nav gate).
 * Empty set => hide Weather link; matches weather.php "No weather records yet".
 */
function hp_weather_nav_available(?PDO $pdo = null): bool
{
    try {
        $db = $pdo ?? hp_pdo();
        $stmt = $db->query(
            "SELECT 1 FROM top_records
             WHERE record_id IN (
                 'max_wind_ms', 'max_temp_c', 'min_temp_c', 'max_module_temp_c'
             )
             AND record_value IS NOT NULL
             LIMIT 1"
        );
        return $stmt !== false && $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Weather nav pill, or empty when there are no weather top_records yet.
 */
function hp_nav_weather(bool $current = false): string
{
    if (!hp_weather_nav_available()) {
        return '';
    }
    if ($current) {
        return '<span class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-sky-600 text-white shadow-sm">'
            . '<i data-lucide="cloud-sun" class="w-3.5 h-3.5"></i> Weather</span>';
    }
    return '<a href="weather.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">'
        . '<i data-lucide="cloud-sun" class="w-3.5 h-3.5 text-sky-500"></i> Weather</a>';
}

/**
 * A34: Standby consumption nav pill (always shown on graph pages).
 */
function hp_nav_standby(bool $current = false): string
{
    if ($current) {
        return '<span class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-violet-700 text-white shadow-sm">'
            . '<i data-lucide="moon" class="w-3.5 h-3.5"></i> Standby</span>';
    }
    return '<a href="standby.php" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 shadow-sm transition-all">'
        . '<i data-lucide="moon" class="w-3.5 h-3.5 text-violet-600"></i> Standby</a>';
}

/**
 * B1c2 fixed chart / hero palette (role -> hex). Same tokens on index + analytics.
 *
 * @return array<string, string>
 */
function hp_chart_palette(): array
{
    return [
        'home' => '#0072B2',
        'self' => '#0072B2',
        'grid' => '#D62728',
        'surplus' => '#2CA02C',
        'battery' => '#FF7F0E',
        'solar' => '#9467BD',
        'soc' => '#000000',
        'phase_sum' => '#0072B2',
        'phase_l1' => '#D62728',
        'phase_l2' => '#2CA02C',
        'phase_l3' => '#FF7F0E',
    ];
}

/**
 * Into-home feed shares (W) for the Home hero 100% bar.
 * Solar = min(solar, home); Grid = max(0, grid); Battery = max(0, -battery L6).
 * Null when home W <= 0.
 *
 * @return array{solar: float, grid: float, battery: float}|null
 */
function hp_home_feed_shares_w($solarW, $gridW, $batteryW, $homeW): ?array
{
    if ($homeW === null || $homeW === '' || !is_numeric($homeW) || (float)$homeW <= 0) {
        return null;
    }
    $home = (float)$homeW;
    $solar = ($solarW !== null && $solarW !== '' && is_numeric($solarW)) ? max(0.0, (float)$solarW) : 0.0;
    $grid = ($gridW !== null && $gridW !== '' && is_numeric($gridW)) ? (float)$gridW : 0.0;
    $batt = ($batteryW !== null && $batteryW !== '' && is_numeric($batteryW)) ? (float)$batteryW : 0.0;
    return [
        'solar' => min($solar, $home),
        'grid' => max(0.0, $grid),
        'battery' => max(0.0, -$batt),
    ];
}

/**
 * Solar destination stack (W of current PV). Priority: home, then battery charge, then grid export.
 * Null when solar W <= 0.
 *
 * @return array{home: float, battery: float, grid: float}|null
 */
function hp_solar_dest_shares_w($solarW, $homeW, $gridW, $batteryW): ?array
{
    if ($solarW === null || $solarW === '' || !is_numeric($solarW) || (float)$solarW <= 0) {
        return null;
    }
    $solar = (float)$solarW;
    $home = ($homeW !== null && $homeW !== '' && is_numeric($homeW)) ? max(0.0, (float)$homeW) : 0.0;
    $grid = ($gridW !== null && $gridW !== '' && is_numeric($gridW)) ? (float)$gridW : 0.0;
    $batt = ($batteryW !== null && $batteryW !== '' && is_numeric($batteryW)) ? (float)$batteryW : 0.0;
    $toHome = min($solar, $home);
    $rem = max(0.0, $solar - $toHome);
    $toBatt = min($rem, max(0.0, $batt));
    $rem = max(0.0, $rem - $toBatt);
    $toGrid = min($rem, max(0.0, -$grid));
    return [
        'home' => $toHome,
        'battery' => $toBatt,
        'grid' => $toGrid,
    ];
}

/**
 * HTML for a 100% stacked share bar + legend (omit 0% slices).
 *
 * @param list<array{label: string, color: string, watts: float}> $parts
 * @param float $basisW denominator (home W or solar W)
 */
function hp_hero_share_bar_html(array $parts, float $basisW): string
{
    if ($basisW <= 0) {
        return '';
    }
    $visible = [];
    $sumW = 0.0;
    foreach ($parts as $p) {
        $w = isset($p['watts']) ? (float)$p['watts'] : 0.0;
        if ($w <= 0) {
            continue;
        }
        $sumW += $w;
        $visible[] = $p;
    }
    if ($sumW <= 0 || $visible === []) {
        return '';
    }
    $segs = '';
    $legend = '';
    foreach ($visible as $p) {
        $w = (float)$p['watts'];
        $pct = (int)round(($w / $basisW) * 100);
        if ($pct < 1 && $w > 0) {
            $pct = 1;
        }
        if ($pct <= 0) {
            continue;
        }
        $color = htmlspecialchars((string)$p['color'], ENT_QUOTES, 'UTF-8');
        $label = htmlspecialchars((string)$p['label'], ENT_QUOTES, 'UTF-8');
        // flex by watts so segments stay proportional even when rounded % drift.
        $segs .= '<span class="h-full block min-w-0" style="flex:' . htmlspecialchars((string)$w, ENT_QUOTES, 'UTF-8')
            . ' 0 0;background:' . $color . '" title="' . $label . ' ' . $pct . '%"></span>';
        $legend .= '<span class="inline-flex items-center gap-1 mr-3 mt-1">'
            . '<span class="w-2 h-2 rounded-full inline-block" style="background:' . $color . '"></span>'
            . $label . ' ' . $pct . '%</span>';
    }
    if ($segs === '') {
        return '';
    }
    return '<div class="mt-3 w-full">'
        . '<div class="w-full h-2.5 rounded-full overflow-hidden flex bg-slate-100">' . $segs . '</div>'
        . '<div class="mt-1.5 text-[11px] text-slate-600 leading-snug">' . $legend . '</div>'
        . '</div>';
}

/**
 * Charge / Discharge / Hold from L6 watts (B1c deadband default 50 W).
 */
function hp_battery_power_state($watts, int $deadbandW = 50): string
{
    if ($watts === null || $watts === '') {
        return 'Unknown';
    }
    if (!is_numeric($watts)) {
        return 'Unknown';
    }
    $w = (float)$watts;
    $db = abs($deadbandW);
    if ($w > $db) {
        return 'Charge';
    }
    if ($w < -$db) {
        return 'Discharge';
    }
    return 'Hold';
}

/**
 * A15 live integrations (Fluvius is CSV-only and has no active flag).
 *
 * @return array<string, string> id => active settings key
 */
function hp_integration_active_keys(): array
{
    return [
        'p1' => 'p1_active',
        'sma' => 'sma_active',
        'sunnywebbox' => 'sunnywebbox_active',
        'sunnyportal' => 'sunnyportal_active',
        'wanos' => 'wanos_active',
        'marstek' => 'marstek_active',
    ];
}

/**
 * @return array<string, string> id => label
 */
function hp_integration_labels(): array
{
    return [
        'p1' => 'P1',
        'sma' => 'SMA',
        'sunnywebbox' => 'Sunny WebBox',
        'sunnyportal' => 'Sunny Portal',
        'wanos' => 'WanOS',
        'marstek' => 'Marstek',
    ];
}

/**
 * @param array<string, string> $settings
 */
function hp_integration_filled(array $settings, string $name): bool
{
    if ($name === 'p1') {
        return trim((string)($settings['p1_ip'] ?? '')) !== '';
    }
    if ($name === 'sma') {
        return trim((string)($settings['sma_ip'] ?? '')) !== '';
    }
    if ($name === 'sunnywebbox') {
        return trim((string)($settings['sunnywebbox_ip'] ?? '')) !== '';
    }
    if ($name === 'sunnyportal') {
        return trim((string)($settings['sunnyportal_user'] ?? '')) !== ''
            || trim((string)($settings['sunnyportal_password'] ?? '')) !== ''
            || trim((string)($settings['sunnyportal_plant_id'] ?? '')) !== '';
    }
    if ($name === 'wanos') {
        return trim((string)($settings['wanos_ip'] ?? '')) !== ''
            && trim((string)($settings['wanos_api_key'] ?? '')) !== '';
    }
    if ($name === 'marstek') {
        return trim((string)($settings['marstek_ip'] ?? '')) !== '';
    }
    return false;
}

/**
 * Grandfather: filled + missing/empty active key => active.
 *
 * @param array<string, string> $settings merged or stored
 * @param array<string, string>|null $stored raw rows; when set, missing key uses grandfather
 */
function hp_integration_active(array $settings, string $name, ?array $stored = null): bool
{
    if (!hp_integration_filled($settings, $name)) {
        return false;
    }
    $keys = hp_integration_active_keys();
    if (!isset($keys[$name])) {
        return false;
    }
    $key = $keys[$name];
    if ($stored !== null && !array_key_exists($key, $stored)) {
        return true;
    }
    if (!array_key_exists($key, $settings)) {
        return true;
    }
    $raw = trim((string)$settings[$key]);
    if ($raw === '') {
        return true;
    }
    return $raw === '1';
}

/**
 * Chip state for Settings UI: empty | active | inactive.
 *
 * @param array<string, string> $settings
 * @param array<string, string> $stored
 */
function hp_integration_chip_state(array $settings, array $stored, string $name): string
{
    if (!hp_integration_filled($settings, $name)) {
        return 'empty';
    }
    return hp_integration_active($settings, $name, $stored) ? 'active' : 'inactive';
}

/**
 * True when any endpoint/credential field for an integration changed vs stored state (H1).
 *
 * @param array<string, string> $settings resolved form values
 * @param array<string, string> $storedMerged hp_merge_settings($stored) baseline
 */
function hp_integration_settings_changed(string $name, array $settings, array $storedMerged): bool
{
    if ($name === 'p1') {
        return trim((string)($settings['p1_ip'] ?? '')) !== trim((string)($storedMerged['p1_ip'] ?? ''));
    }
    if ($name === 'sma') {
        return trim((string)($settings['sma_ip'] ?? '')) !== trim((string)($storedMerged['sma_ip'] ?? ''))
            || trim((string)($settings['sma_user'] ?? '')) !== trim((string)($storedMerged['sma_user'] ?? ''))
            || (string)($settings['sma_password'] ?? '') !== (string)($storedMerged['sma_password'] ?? '');
    }
    if ($name === 'sunnywebbox') {
        return trim((string)($settings['sunnywebbox_ip'] ?? '')) !== trim((string)($storedMerged['sunnywebbox_ip'] ?? ''))
            || (string)($settings['sunnywebbox_password'] ?? '') !== (string)($storedMerged['sunnywebbox_password'] ?? '');
    }
    if ($name === 'sunnyportal') {
        return trim((string)($settings['sunnyportal_user'] ?? '')) !== trim((string)($storedMerged['sunnyportal_user'] ?? ''))
            || (string)($settings['sunnyportal_password'] ?? '') !== (string)($storedMerged['sunnyportal_password'] ?? '')
            || trim((string)($settings['sunnyportal_plant_id'] ?? '')) !== trim((string)($storedMerged['sunnyportal_plant_id'] ?? ''))
            || trim((string)($settings['sunnyportal_timezone'] ?? '')) !== trim((string)($storedMerged['sunnyportal_timezone'] ?? ''));
    }
    if ($name === 'wanos') {
        return trim((string)($settings['wanos_ip'] ?? '')) !== trim((string)($storedMerged['wanos_ip'] ?? ''))
            || (string)($settings['wanos_api_key'] ?? '') !== (string)($storedMerged['wanos_api_key'] ?? '');
    }
    if ($name === 'marstek') {
        return trim((string)($settings['marstek_ip'] ?? '')) !== trim((string)($storedMerged['marstek_ip'] ?? ''))
            || trim((string)($settings['marstek_unit_id'] ?? '')) !== trim((string)($storedMerged['marstek_unit_id'] ?? ''));
    }
    return true;
}

/**
 * Partial-fill errors and which integrations to probe, keep active, or force-inactive.
 *
 * H1 (L1): When $stored is passed, filled integrations whose fields did not change
 * and that are currently active (including grandfathered missing *_active rows)
 * skip probing and go into keep_active so untouched cloud logins cannot stall Save.
 *
 * @param array<string, string> $settings resolved form (passwords already resolved)
 * @param array<string, string>|null $stored raw app_settings rows prior to Save
 * @return array{errors: string[], probe: string[], inactive: string[], keep_active: string[]}
 */
function hp_integration_save_plan(array $settings, ?array $stored = null): array
{
    $errors = [];
    $probe = [];
    $inactive = [];
    $keepActive = [];
    $storedMerged = $stored !== null ? hp_merge_settings($stored) : [];

    $queueFilled = function (string $id) use (&$probe, &$keepActive, $settings, $stored, $storedMerged): void {
        if ($stored === null) {
            $probe[] = $id;
            return;
        }
        $wasActive = hp_integration_active($storedMerged, $id, $stored);
        $changed = hp_integration_settings_changed($id, $settings, $storedMerged);
        if ($changed || !$wasActive) {
            $probe[] = $id;
        } else {
            $keepActive[] = $id;
        }
    };

    // P1 is required by the form; probe when changed or inactive.
    if (trim((string)($settings['p1_ip'] ?? '')) !== '') {
        $queueFilled('p1');
    } else {
        $inactive[] = 'p1';
    }

    // SMA "user" is not a form field: WebConnect uses role usr vs istl/installer only.
    $smaIp = trim((string)($settings['sma_ip'] ?? ''));
    $smaPw = (string)($settings['sma_password'] ?? '');
    $smaAny = $smaIp !== '' || $smaPw !== '';
    if ($smaAny) {
        if ($smaIp === '' || $smaPw === '') {
            $errors[] = 'SMA is partial: address and password are both required (or clear both).';
        } else {
            $queueFilled('sma');
        }
    } else {
        $inactive[] = 'sma';
    }

    $wbIp = trim((string)($settings['sunnywebbox_ip'] ?? ''));
    $wbPw = (string)($settings['sunnywebbox_password'] ?? '');
    $wbAny = $wbIp !== '' || $wbPw !== '';
    if ($wbAny) {
        if ($wbIp === '' || $wbPw === '') {
            $errors[] = 'Sunny WebBox is partial: address and password are both required (or clear both).';
        } else {
            $queueFilled('sunnywebbox');
        }
    } else {
        $inactive[] = 'sunnywebbox';
    }

    $portalUser = trim((string)($settings['sunnyportal_user'] ?? ''));
    $portalPw = (string)($settings['sunnyportal_password'] ?? '');
    $portalPlant = trim((string)($settings['sunnyportal_plant_id'] ?? ''));
    $portalAny = $portalUser !== '' || $portalPw !== '' || $portalPlant !== '';
    if ($portalAny) {
        if ($portalUser === '' || $portalPw === '' || $portalPlant === '') {
            $errors[] = 'Sunny Portal is partial: user, password, and plant id are all required (or clear all portal fields).';
        } else {
            $queueFilled('sunnyportal');
        }
    } else {
        $inactive[] = 'sunnyportal';
    }

    $wanosIp = trim((string)($settings['wanos_ip'] ?? ''));
    $wanosKey = (string)($settings['wanos_api_key'] ?? '');
    $wanosAny = $wanosIp !== '' || $wanosKey !== '';
    if ($wanosAny) {
        if ($wanosIp === '' || $wanosKey === '') {
            $errors[] = 'WanOS is partial: address and API key are both required (or clear both).';
        } else {
            $queueFilled('wanos');
        }
    } else {
        $inactive[] = 'wanos';
    }

    $marstekIp = trim((string)($settings['marstek_ip'] ?? ''));
    $marstekUnit = trim((string)($settings['marstek_unit_id'] ?? ''));
    if ($marstekIp !== '') {
        if ($marstekUnit === '') {
            $errors[] = 'Marstek is partial: Modbus unit ID is required when an address is set (default 1).';
        } else {
            $queueFilled('marstek');
        }
    } else {
        $inactive[] = 'marstek';
    }

    return [
        'errors' => $errors,
        'probe' => $probe,
        'inactive' => $inactive,
        'keep_active' => $keepActive,
    ];
}

/**
 * Run integration_probes.py with JSON on stdin. Returns per-id status/message.
 *
 * H1 (L3): Guards proc_open() and enforces a parent wall-clock deadline (default 25s)
 * so a wedged child process is killed cleanly before any 60s HTTP gateway timeout.
 *
 * @param array<string, string> $settings
 * @param string[] $probeIds
 * @return array{ok: bool, results: array<string, array{status: string, message: string}>, error: string}
 */
function hp_run_integration_probes(array $settings, array $probeIds, int $timeoutSec = 25): array
{
    if (count($probeIds) === 0) {
        return ['ok' => true, 'results' => [], 'error' => ''];
    }
    if (!function_exists('proc_open')) {
        return ['ok' => false, 'results' => [], 'error' => 'PHP proc_open() is disabled on this host.'];
    }
    $script = __DIR__ . '/integration_probes.py';
    if (!is_file($script)) {
        return ['ok' => false, 'results' => [], 'error' => 'integration_probes.py is missing.'];
    }
    $py = hp_python_bin();
    $payload = json_encode([
        'probe' => array_values($probeIds),
        'settings' => $settings,
    ]);
    if ($payload === false) {
        return ['ok' => false, 'results' => [], 'error' => 'Could not encode probe payload.'];
    }
    $cmd = escapeshellarg($py) . ' ' . escapeshellarg($script);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $proc = @proc_open($cmd, $descriptors, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['ok' => false, 'results' => [], 'error' => 'Could not start the probe process.'];
    }
    @fwrite($pipes[0], $payload);
    @fclose($pipes[0]);

    $stdout = '';
    $stderr = '';
    $capturedExit = null;
    $timedOut = false;

    if (DIRECTORY_SEPARATOR === '\\') {
        // Local Windows dev fallback (stream_select does not support proc pipes on Win32).
        $outRaw = stream_get_contents($pipes[1]);
        $errRaw = stream_get_contents($pipes[2]);
        $stdout = is_string($outRaw) ? $outRaw : '';
        $stderr = is_string($errRaw) ? $errRaw : '';
        @fclose($pipes[1]);
        @fclose($pipes[2]);
    } else {
        @stream_set_blocking($pipes[1], false);
        @stream_set_blocking($pipes[2], false);
        $openOut = true;
        $openErr = true;
        $deadline = microtime(true) + max(1, $timeoutSec);

        while ($openOut || $openErr) {
            $status = @proc_get_status($proc);
            if (is_array($status) && empty($status['running']) && $capturedExit === null) {
                $capturedExit = (int)$status['exitcode'];
            }
            $read = [];
            if ($openOut) {
                $read[] = $pipes[1];
            }
            if ($openErr) {
                $read[] = $pipes[2];
            }
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready === false) {
                break;
            }
            if ($openOut) {
                $chunk = @fread($pipes[1], 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $stdout .= $chunk;
                }
                if (@feof($pipes[1])) {
                    @fclose($pipes[1]);
                    $openOut = false;
                }
            }
            if ($openErr) {
                $chunk = @fread($pipes[2], 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $stderr .= $chunk;
                }
                if (@feof($pipes[2])) {
                    @fclose($pipes[2]);
                    $openErr = false;
                }
            }
            if ($capturedExit !== null && !$openOut && !$openErr) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
        }
        if ($openOut) {
            @fclose($pipes[1]);
        }
        if ($openErr) {
            @fclose($pipes[2]);
        }
    }

    if ($timedOut) {
        // SIGKILL (9) ensures wedged network children exit immediately on Unix/DSM.
        @proc_terminate($proc, 9);
        @proc_close($proc);
        return [
            'ok' => false,
            'results' => [],
            'error' => 'Integration probes timed out after ' . $timeoutSec . ' seconds.',
        ];
    }

    if ($capturedExit === null) {
        $finalStatus = @proc_get_status($proc);
        if (is_array($finalStatus) && empty($finalStatus['running'])) {
            $capturedExit = (int)$finalStatus['exitcode'];
        }
    }
    $closeCode = @proc_close($proc);
    $code = ($capturedExit !== null && $capturedExit !== -1) ? $capturedExit : $closeCode;

    if (trim($stdout) === '') {
        $hint = trim($stderr);
        return [
            'ok' => false,
            'results' => [],
            'error' => 'Probe returned no output.' . ($hint !== '' ? ' ' . $hint : ''),
        ];
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'results' => [], 'error' => 'Probe returned invalid JSON.'];
    }
    if (isset($decoded['error'])) {
        return ['ok' => false, 'results' => [], 'error' => (string)$decoded['error']];
    }
    if ($code !== 0) {
        return ['ok' => false, 'results' => [], 'error' => 'Probe exited with code ' . $code . '.'];
    }
    $results = [];
    foreach ($decoded as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $results[(string)$id] = [
            'status' => isset($row['status']) ? (string)$row['status'] : 'fail',
            'message' => isset($row['message']) ? (string)$row['message'] : '',
        ];
    }
    return ['ok' => true, 'results' => $results, 'error' => ''];
}

/**
 * Apply probe / keep-active / clear plan onto settings active flags.
 *
 * @param array<string, string> $settings
 * @param string[] $forceInactive
 * @param array<string, array{status: string, message: string}> $probeResults
 * @param string[] $keepActive untouched active integrations preserved without re-probing (H1)
 * @return array{settings: array<string, string>, warnings: array<int, array{id: string, status: string, message: string}>}
 */
function hp_apply_integration_probe_flags(
    array $settings,
    array $forceInactive,
    array $probeResults,
    array $keepActive = []
): array {
    $keys = hp_integration_active_keys();
    $warnings = [];
    foreach ($keepActive as $id) {
        if (isset($keys[$id])) {
            $settings[$keys[$id]] = '1';
        }
    }
    foreach ($forceInactive as $id) {
        if (isset($keys[$id])) {
            $settings[$keys[$id]] = '0';
        }
    }
    foreach ($probeResults as $id => $row) {
        if (!isset($keys[$id])) {
            continue;
        }
        $status = $row['status'];
        if ($status === 'ok') {
            $settings[$keys[$id]] = '1';
        } else {
            $settings[$keys[$id]] = '0';
            if ($status !== 'skipped') {
                $warnings[] = [
                    'id' => (string)$id,
                    'status' => $status,
                    'message' => $row['message'],
                ];
            }
        }
    }
    return ['settings' => $settings, 'warnings' => $warnings];
}

/**
 * H5: run find_lan_devices.py with a JSON stdin payload (scan or auto).
 *
 * @param array<string, mixed> $request action/kinds/settings/timeout/...
 * @param int $timeoutSec parent wall-clock for the child process
 * @return array{ok: bool, data: array<string, mixed>, error: string}
 */
function hp_run_lan_devices(array $request, int $timeoutSec = 90): array
{
    if (!function_exists('proc_open')) {
        return ['ok' => false, 'data' => [], 'error' => 'PHP proc_open() is disabled on this host.'];
    }
    $script = __DIR__ . '/find_lan_devices.py';
    if (!is_file($script)) {
        return ['ok' => false, 'data' => [], 'error' => 'find_lan_devices.py is missing.'];
    }
    $py = hp_python_bin();
    $payload = json_encode($request);
    if ($payload === false) {
        return ['ok' => false, 'data' => [], 'error' => 'Could not encode LAN find payload.'];
    }
    $cmd = escapeshellarg($py) . ' ' . escapeshellarg($script) . ' --stdin';
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $proc = @proc_open($cmd, $descriptors, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['ok' => false, 'data' => [], 'error' => 'Could not start find_lan_devices.py.'];
    }
    @fwrite($pipes[0], $payload);
    @fclose($pipes[0]);

    $stdout = '';
    $stderr = '';
    $capturedExit = null;

    if (DIRECTORY_SEPARATOR === '\\') {
        $outRaw = stream_get_contents($pipes[1]);
        $errRaw = stream_get_contents($pipes[2]);
        $stdout = is_string($outRaw) ? $outRaw : '';
        $stderr = is_string($errRaw) ? $errRaw : '';
        @fclose($pipes[1]);
        @fclose($pipes[2]);
    } else {
        @stream_set_blocking($pipes[1], false);
        @stream_set_blocking($pipes[2], false);
        $openOut = true;
        $openErr = true;
        $deadline = microtime(true) + max(1, $timeoutSec);
        while ($openOut || $openErr) {
            $status = @proc_get_status($proc);
            if (is_array($status) && empty($status['running']) && $capturedExit === null) {
                $capturedExit = (int)$status['exitcode'];
            }
            $read = [];
            if ($openOut) {
                $read[] = $pipes[1];
            }
            if ($openErr) {
                $read[] = $pipes[2];
            }
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 200000);
            if ($ready === false) {
                break;
            }
            if ($openOut) {
                $chunk = @fread($pipes[1], 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $stdout .= $chunk;
                }
                if (@feof($pipes[1])) {
                    @fclose($pipes[1]);
                    $openOut = false;
                }
            }
            if ($openErr) {
                $chunk = @fread($pipes[2], 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $stderr .= $chunk;
                }
                if (@feof($pipes[2])) {
                    @fclose($pipes[2]);
                    $openErr = false;
                }
            }
            if ($capturedExit !== null && !$openOut && !$openErr) {
                break;
            }
            if (microtime(true) >= $deadline) {
                @proc_terminate($proc);
                $stdout = '';
                @fclose($pipes[1]);
                @fclose($pipes[2]);
                @proc_close($proc);
                return ['ok' => false, 'data' => [], 'error' => 'LAN find timed out after ' . $timeoutSec . 's.'];
            }
        }
    }

    $code = $capturedExit;
    if ($code === null) {
        $code = @proc_close($proc);
    } else {
        @proc_close($proc);
    }
    $stdout = trim($stdout);
    if ($stdout === '') {
        $hint = trim(preg_replace('/[^\x20-\x7E\n]/', '?', substr($stderr, -400)));
        return [
            'ok' => false,
            'data' => [],
            'error' => 'LAN find returned no output.' . ($hint !== '' ? ' ' . $hint : ''),
        ];
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'data' => [], 'error' => 'LAN find returned invalid JSON.'];
    }
    if (!empty($decoded['error']) && empty($decoded['ok'])) {
        return ['ok' => false, 'data' => $decoded, 'error' => (string)$decoded['error']];
    }
    return ['ok' => true, 'data' => $decoded, 'error' => ''];
}

/**
 * Newest usable Python 3 for Synology / Pi host scripts.
 * Prefers Package Center 3.14, then versioned binaries (3.14 .. 3.9), then bare python3.
 * DS723 typically resolves to 3.14; Sofie to /usr/local/bin/python3.9.
 * Keep candidate order in sync with run_python.sh (Task Scheduler wrapper).
 */
function hp_python_bin(): string
{
    $candidates = [
        '/var/packages/Python3.14/target/bin/python3.14',
        '/var/packages/Python3.14/target/bin/python3',
        '/var/packages/Python3.14/target/usr/bin/python3',
        '/usr/local/bin/python3.14',
        '/usr/bin/python3.14',
        '/usr/local/bin/python3.13',
        '/usr/bin/python3.13',
        '/usr/local/bin/python3.12',
        '/usr/bin/python3.12',
        '/usr/local/bin/python3.11',
        '/usr/bin/python3.11',
        '/usr/local/bin/python3.10',
        '/usr/bin/python3.10',
        '/usr/local/bin/python3.9',
        '/usr/bin/python3.9',
        '/usr/local/bin/python3',
        '/usr/bin/python3',
        'python3',
    ];
    foreach ($candidates as $candidate) {
        if (@file_exists($candidate) && @is_executable($candidate)) {
            return $candidate;
        }
    }
    return 'python3';
}
