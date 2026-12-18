<?php
# --- file: standby_lib.php ---
/**
 * A34 Standby consumption helpers: schema, ensure via Python, baseline math.
 */
require_once __DIR__ . '/site_settings.php';

/** Idle window and baseline constants (must match standby_nightly.py). */
const HP_STANDBY_WINDOW_START_H = 1;
const HP_STANDBY_WINDOW_END_H = 5;
const HP_STANDBY_EXPECTED_SLOTS = 240;
const HP_STANDBY_MIN_COVERAGE = 0.8;
const HP_STANDBY_ROLLING_N = 21;
const HP_STANDBY_OUTLIER_MULT = 1.5;
/** Qualified-night pool for outlier ref explain (match standby_nightly.OUTLIER_POOL). */
const HP_STANDBY_OUTLIER_POOL = 40;

/**
 * Create standby_nightly if missing.
 */
function hp_standby_ensure_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS standby_nightly (
            night_date TEXT PRIMARY KEY,
            median_w REAL NOT NULL,
            sample_count INTEGER NOT NULL,
            expected_count INTEGER NOT NULL,
            coverage_pct REAL NOT NULL,
            qualified INTEGER NOT NULL,
            h_min_w REAL,
            h_p25_w REAL,
            h_p75_w REAL,
            h_max_w REAL,
            outlier_dropped INTEGER NOT NULL DEFAULT 0,
            computed_at TEXT NOT NULL
        )'
    );
}

/**
 * Run standby_nightly.py --ensure (catch up closed nights before rendering).
 *
 * @return array{ok: bool, code: int, output: string}
 */
function hp_standby_run_ensure(int $daysBack = 60): array
{
    $script = __DIR__ . '/standby_nightly.py';
    if (!is_file($script)) {
        return ['ok' => false, 'code' => -1, 'output' => 'standby_nightly.py missing'];
    }
    $py = hp_python_bin();
    $cmd = $py . ' ' . escapeshellarg($script)
        . ' --ensure --days-back ' . (int)$daysBack . ' 2>&1';
    $lines = [];
    $code = 0;
    exec($cmd, $lines, $code);
    return [
        'ok' => $code === 0,
        'code' => (int)$code,
        'output' => implode("\n", $lines),
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function hp_standby_fetch_nights(PDO $pdo, int $limit = 40): array
{
    $stmt = $pdo->query(
        'SELECT night_date, median_w, sample_count, expected_count, coverage_pct,
                qualified, h_min_w, h_p25_w, h_p75_w, h_max_w,
                outlier_dropped, computed_at
         FROM standby_nightly
         ORDER BY night_date DESC
         LIMIT ' . (int)$limit
    );
    if ($stmt === false) {
        return [];
    }
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $out[] = $row;
    }
    return $out;
}

/**
 * Build baseline view model from nightly rows (newest first).
 *
 * @param list<array<string, mixed>> $nights
 * @return array{
 *   kept_n: int,
 *   need_k: int,
 *   trusted: bool,
 *   s_w: ?float,
 *   s_w_raw: ?float,
 *   used: list<array{night_date: string, median_w: float}>,
 *   skipped_n: int,
 *   outlier_n: int,
 *   last_closed: ?array<string, mixed>,
 *   last_kept: ?array<string, mixed>
 * }
 */
function hp_standby_baseline(array $nights): array
{
    $kept = [];
    $skipped = 0;
    $outliers = 0;
    foreach ($nights as $row) {
        $qual = (int)($row['qualified'] ?? 0) === 1;
        $out = (int)($row['outlier_dropped'] ?? 0) === 1;
        if (!$qual) {
            $skipped++;
            continue;
        }
        if ($out) {
            $outliers++;
            continue;
        }
        $kept[] = [
            'night_date' => (string)$row['night_date'],
            'median_w' => (float)$row['median_w'],
        ];
    }

    $n = count($kept);
    $used = array_slice($kept, 0, HP_STANDBY_ROLLING_N);
    $s = null;
    if (count($used) > 0) {
        $sum = 0.0;
        foreach ($used as $u) {
            $sum += $u['median_w'];
        }
        $s = $sum / (float)count($used);
    }

    $lastClosed = $nights[0] ?? null;
    $lastKept = null;
    foreach ($nights as $row) {
        if ((int)($row['qualified'] ?? 0) === 1 && (int)($row['outlier_dropped'] ?? 0) === 0) {
            $lastKept = $row;
            break;
        }
    }

    return [
        'kept_n' => $n,
        'need_k' => max(0, HP_STANDBY_ROLLING_N - $n),
        'trusted' => $n >= HP_STANDBY_ROLLING_N,
        's_w' => $s !== null ? round($s) : null,
        's_w_raw' => $s,
        'used' => $used,
        'skipped_n' => $skipped,
        'outlier_n' => $outliers,
        'last_closed' => is_array($lastClosed) ? $lastClosed : null,
        'last_kept' => is_array($lastKept) ? $lastKept : null,
    ];
}

/**
 * Whether the idle window for a local calendar night is closed.
 */
function hp_standby_night_closed(string $nightYmd, ?DateTimeInterface $now = null): bool
{
    $when = $now instanceof DateTimeInterface
        ? DateTime::createFromFormat('Y-m-d H:i:s', $now->format('Y-m-d H:i:s'))
        : new DateTime('now');
    if (!($when instanceof DateTime)) {
        $when = new DateTime('now');
    }
    $close = DateTime::createFromFormat('Y-m-d H:i:s', $nightYmd . ' 05:00:00');
    if (!($close instanceof DateTime)) {
        return false;
    }
    return $when >= $close;
}

/**
 * Reference median of other kept candidates for outlier explain (tech pane).
 *
 * @param list<array<string, mixed>> $nights newest first
 */
function hp_standby_outlier_ref_w(array $nights, string $focusDate): ?float
{
    $vals = [];
    foreach ($nights as $row) {
        if ((int)($row['qualified'] ?? 0) !== 1) {
            continue;
        }
        if ((string)$row['night_date'] === $focusDate) {
            continue;
        }
        // Same pool as Python: newest qualified (leave room for focus night).
        $vals[] = (float)$row['median_w'];
        if (count($vals) >= HP_STANDBY_OUTLIER_POOL - 1) {
            break;
        }
    }
    if ($vals === []) {
        return null;
    }
    sort($vals, SORT_NUMERIC);
    $n = count($vals);
    $mid = intdiv($n, 2);
    if ($n % 2 === 1) {
        return $vals[$mid];
    }
    return ($vals[$mid - 1] + $vals[$mid]) / 2.0;
}

/**
 * W4 derived tables (created if missing). Does not pull WanOS.
 */
function hp_standby_ensure_circuit_schema(PDO $pdo): void
{
    require_once __DIR__ . '/wanos_bridge.php';
    hp_wanos_ensure_power_schema($pdo);
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS standby_circuit_nightly (
            night_date TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            median_w REAL,
            sample_count INTEGER NOT NULL,
            expected_count INTEGER NOT NULL,
            coverage_pct REAL NOT NULL,
            qualified INTEGER NOT NULL,
            computed_at TEXT NOT NULL,
            PRIMARY KEY (night_date, entity_id)
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS standby_residual_nightly (
            night_date TEXT PRIMARY KEY,
            house_median_w REAL,
            sum_c_w REAL,
            residual_w REAL,
            qualified INTEGER NOT NULL,
            over_accounted INTEGER NOT NULL DEFAULT 0,
            skip_reason TEXT,
            computed_at TEXT NOT NULL
        )'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS standby_circuit_meta (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            last_pull_ok INTEGER NOT NULL DEFAULT 0,
            last_pull_at TEXT,
            last_error TEXT
        )'
    );
    $pdo->exec('INSERT OR IGNORE INTO standby_circuit_meta (id, last_pull_ok) VALUES (1, 0)');
}

/**
 * Recompute residual nights from stored house + circuit rows (no WanOS pull).
 * Settings mapping CRUD does not call this; rollup.py -daily / standby_circuits.py does.
 */
function hp_standby_recompute_residual(PDO $pdo, int $daysBack = 60): void
{
    hp_standby_ensure_schema($pdo);
    hp_standby_ensure_circuit_schema($pdo);
    $meters = [];
    foreach (hp_wanos_list_power_mappings($pdo) as $m) {
        if ((int)($m['use_standby'] ?? 0) === 1) {
            $meters[] = $m;
        }
    }
    $today = new DateTime('now');
    $ins = $pdo->prepare(
        'INSERT INTO standby_residual_nightly (
            night_date, house_median_w, sum_c_w, residual_w,
            qualified, over_accounted, skip_reason, computed_at
        ) VALUES (:d, :h, :s, :r, :q, :o, :k, :c)
        ON CONFLICT(night_date) DO UPDATE SET
            house_median_w = excluded.house_median_w,
            sum_c_w = excluded.sum_c_w,
            residual_w = excluded.residual_w,
            qualified = excluded.qualified,
            over_accounted = excluded.over_accounted,
            skip_reason = excluded.skip_reason,
            computed_at = excluded.computed_at'
    );
    $now = $today->format('Y-m-d H:i:s');
    for ($i = 0; $i <= $daysBack; $i++) {
        $night = clone $today;
        $night->modify('-' . $i . ' day');
        $nightS = $night->format('Y-m-d');
        $houseStmt = $pdo->prepare(
            'SELECT median_w, qualified, outlier_dropped FROM standby_nightly WHERE night_date = :d'
        );
        $houseStmt->execute([':d' => $nightS]);
        $house = $houseStmt->fetch(PDO::FETCH_ASSOC);
        $skip = null;
        $houseMed = null;
        if (!is_array($house)) {
            $skip = 'no house night';
        } else {
            $houseMed = (float)$house['median_w'];
            if ((int)$house['qualified'] !== 1 || (int)$house['outlier_dropped'] === 1) {
                $skip = 'house not kept';
            }
        }
        $sumC = null;
        $residual = null;
        $over = 0;
        $qual = 0;
        if ($skip === null) {
            if ($meters === []) {
                $skip = 'no standby meters';
            } else {
                $total = 0.0;
                $missing = false;
                $cStmt = $pdo->prepare(
                    'SELECT median_w, qualified FROM standby_circuit_nightly
                     WHERE night_date = :d AND entity_id = :e'
                );
                foreach ($meters as $meter) {
                    $cStmt->execute([':d' => $nightS, ':e' => (string)$meter['entity_id']]);
                    $row = $cStmt->fetch(PDO::FETCH_ASSOC);
                    if (!is_array($row) || (int)$row['qualified'] !== 1 || $row['median_w'] === null) {
                        $missing = true;
                        break;
                    }
                    $total += (float)$row['median_w'];
                }
                if ($missing) {
                    $skip = 'circuit coverage';
                } else {
                    $sumC = $total;
                    $residual = (float)$houseMed - $total;
                    $over = ($total > (float)$houseMed) ? 1 : 0;
                    $qual = 1;
                }
            }
        }
        $ins->execute([
            ':d' => $nightS,
            ':h' => $houseMed,
            ':s' => $sumC,
            ':r' => $residual,
            ':q' => $qual,
            ':o' => $over,
            ':k' => $skip,
            ':c' => $now,
        ]);
    }
}

/**
 * @return array<string, mixed>
 */
function hp_standby_circuit_meta(PDO $pdo): array
{
    hp_standby_ensure_circuit_schema($pdo);
    $row = $pdo->query('SELECT last_pull_ok, last_pull_at, last_error FROM standby_circuit_meta WHERE id = 1')
        ->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : ['last_pull_ok' => 0, 'last_pull_at' => null, 'last_error' => null];
}

/**
 * @return list<array<string, mixed>>
 */
function hp_standby_fetch_residual_nights(PDO $pdo, int $limit = 40): array
{
    hp_standby_ensure_circuit_schema($pdo);
    $stmt = $pdo->query(
        'SELECT night_date, house_median_w, sum_c_w, residual_w, qualified, over_accounted, skip_reason, computed_at
         FROM standby_residual_nightly
         ORDER BY night_date DESC
         LIMIT ' . (int)$limit
    );
    $out = [];
    if ($stmt) {
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * Residual headline from qualified residual nights (newest first).
 *
 * @param list<array<string, mixed>> $rows
 * @return array{kept_n: int, need_k: int, trusted: bool, s_w: ?float, s_w_raw: ?float, over: bool}
 */
function hp_standby_residual_baseline(array $rows): array
{
    $kept = [];
    foreach ($rows as $row) {
        if ((int)($row['qualified'] ?? 0) !== 1) {
            continue;
        }
        if ($row['residual_w'] === null || $row['residual_w'] === '') {
            continue;
        }
        $kept[] = (float)$row['residual_w'];
    }
    $n = count($kept);
    $used = array_slice($kept, 0, HP_STANDBY_ROLLING_N);
    $s = null;
    if (count($used) > 0) {
        $s = array_sum($used) / (float)count($used);
    }
    return [
        'kept_n' => $n,
        'need_k' => max(0, HP_STANDBY_ROLLING_N - $n),
        'trusted' => $n >= HP_STANDBY_ROLLING_N,
        's_w' => $s !== null ? round($s) : null,
        's_w_raw' => $s,
        'over' => ($s !== null && $s < 0.0),
    ];
}

/**
 * Circuit medians for one night (standby-used meters only).
 *
 * @return list<array<string, mixed>>
 */
function hp_standby_circuit_rows_for_night(PDO $pdo, string $nightDate): array
{
    hp_standby_ensure_circuit_schema($pdo);
    $stmt = $pdo->prepare(
        'SELECT m.entity_id, m.display_name, c.median_w, c.sample_count, c.coverage_pct, c.qualified
         FROM wanos_power_mappings m
         LEFT JOIN standby_circuit_nightly c
           ON c.entity_id = m.entity_id AND c.night_date = :d
         WHERE m.use_standby = 1
         ORDER BY m.id ASC'
    );
    $stmt->execute([':d' => $nightDate]);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $out[] = $row;
    }
    return $out;
}
