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
