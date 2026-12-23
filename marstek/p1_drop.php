<?php
# --- file: marstek/p1_drop.php ---
/**
 * B2i display helpers: Marstek idle-with-import banners.
 * Detect + persist live in marstek/poller.py. PHP only reads and dismisses.
 */

const HP_P1_DROP_SETTING_KEY = 'marstek_p1_drop_json';
const HP_P1_DROP_HB_STALE_SEC = 30;

/**
 * @return array{state: string, detected_ts: int, restored_ts: int, fault_count: int, dismissed: bool}
 */
function hp_p1_drop_empty(): array
{
    return [
        'state' => 'idle',
        'detected_ts' => 0,
        'restored_ts' => 0,
        'fault_count' => 0,
        'dismissed' => false,
    ];
}

/**
 * @param array<string, string> $settings
 * @return array{state: string, detected_ts: int, restored_ts: int, fault_count: int, dismissed: bool}
 */
function hp_p1_drop_load(array $settings): array
{
    $raw = trim((string)($settings[HP_P1_DROP_SETTING_KEY] ?? ''));
    if ($raw === '') {
        return hp_p1_drop_empty();
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return hp_p1_drop_empty();
    }
    $rec = hp_p1_drop_empty();
    $state = (string)($decoded['state'] ?? 'idle');
    if ($state !== 'active' && $state !== 'resolved') {
        $state = 'idle';
    }
    $rec['state'] = $state;
    $rec['detected_ts'] = (int)($decoded['detected_ts'] ?? 0);
    $rec['restored_ts'] = (int)($decoded['restored_ts'] ?? 0);
    $rec['fault_count'] = max(0, (int)($decoded['fault_count'] ?? 0));
    $rec['dismissed'] = !empty($decoded['dismissed']);
    return $rec;
}

function hp_p1_drop_fmt_ts(int $ts): string
{
    if ($ts <= 0) {
        return '--/--/---- --:--';
    }
    return date('d/m/Y H:i', $ts);
}

/**
 * @param array{detected_ts: int, fault_count: int} $rec
 */
function hp_p1_drop_active_text(array $rec): string
{
    return 'Battery idle while the grid is importing. Check the Marstek P1 / CT connection. Detected '
        . hp_p1_drop_fmt_ts((int)$rec['detected_ts'])
        . '. Faults: '
        . (int)$rec['fault_count']
        . '.';
}

/**
 * @param array{detected_ts: int, restored_ts: int, fault_count: int} $rec
 */
function hp_p1_drop_resolved_text(array $rec): string
{
    return 'Resolved. Battery idle while the grid was importing. Detected '
        . hp_p1_drop_fmt_ts((int)$rec['detected_ts'])
        . '. Restored '
        . hp_p1_drop_fmt_ts((int)$rec['restored_ts'])
        . '. Faults: '
        . (int)$rec['fault_count']
        . '.';
}

/**
 * Heartbeat age in seconds, or null when missing.
 */
function hp_p1_drop_heartbeat_age(string $heartbeatFile, array $settings): ?int
{
    $hbTs = 0;
    if (is_readable($heartbeatFile)) {
        $raw = trim((string)@file_get_contents($heartbeatFile));
        if (is_numeric($raw)) {
            $hbTs = (int)$raw;
        } else {
            $mtime = @filemtime($heartbeatFile);
            if ($mtime !== false) {
                $hbTs = (int)$mtime;
            }
        }
    }
    if ($hbTs <= 0) {
        $legacy = trim((string)($settings['marstek_poller_heartbeat_ts'] ?? ''));
        $hbTs = is_numeric($legacy) ? (int)$legacy : 0;
    }
    if ($hbTs <= 0) {
        return null;
    }
    return time() - $hbTs;
}

/**
 * Active banner: configured + active Marstek, live inputs, persisted active fault.
 *
 * @param array<string, string> $settings
 */
function hp_p1_drop_show_active(
    array $settings,
    bool $marstekConfigured,
    bool $marstekActive,
    string $heartbeatFile
): bool {
    if (!$marstekConfigured || !$marstekActive) {
        return false;
    }
    $rec = hp_p1_drop_load($settings);
    if ($rec['state'] !== 'active') {
        return false;
    }
    $age = hp_p1_drop_heartbeat_age($heartbeatFile, $settings);
    if ($age === null || $age > HP_P1_DROP_HB_STALE_SEC) {
        return false;
    }
    if (trim((string)($settings['marstek_link_ok'] ?? '')) !== '1') {
        return false;
    }
    return true;
}

/**
 * Resolved banner stays on /marstek until X. Hidden while Marstek is inactive.
 *
 * @param array<string, string> $settings
 */
function hp_p1_drop_show_resolved(
    array $settings,
    bool $marstekConfigured,
    bool $marstekActive
): bool {
    if (!$marstekConfigured || !$marstekActive) {
        return false;
    }
    $rec = hp_p1_drop_load($settings);
    return $rec['state'] === 'resolved' && !$rec['dismissed'];
}

/**
 * Store dismiss + reset fault count. Only valid on a resolved incident.
 */
function hp_p1_drop_dismiss(PDO $pdo): bool
{
    $stmt = $pdo->prepare('SELECT value FROM app_settings WHERE key = ? LIMIT 1');
    $stmt->execute([HP_P1_DROP_SETTING_KEY]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $raw = is_array($row) ? (string)($row['value'] ?? '') : '';
    $rec = hp_p1_drop_load([HP_P1_DROP_SETTING_KEY => $raw]);
    if ($rec['state'] !== 'resolved') {
        return false;
    }
    $rec['dismissed'] = true;
    $rec['fault_count'] = 0;
    $json = json_encode($rec);
    if (!is_string($json)) {
        return false;
    }
    $upd = $pdo->prepare(
        'INSERT INTO app_settings (key, value) VALUES (?, ?)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value'
    );
    $upd->execute([HP_P1_DROP_SETTING_KEY, $json]);
    return true;
}
