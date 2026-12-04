<?php
# --- file: balance_chart.php ---
/**
 * Energy-balance chart helpers (A5 / A5b).
 * Modes: exchange (default) | balance | classic. No vendor product names in UI strings.
 */

/**
 * Chart view from query. Default exchange.
 */
function hp_chart_view(): string
{
    $raw = isset($_GET['view']) ? strtolower(trim((string)$_GET['view'])) : 'exchange';
    if ($raw === 'classic' || $raw === 'balance' || $raw === 'exchange' || $raw === 'phases') {
        return $raw;
    }
    return 'exchange';
}

/**
 * Append view= when not the exchange default.
 *
 * @param array<string, scalar> $params
 */
function hp_chart_view_query(array $params, string $view): string
{
    if ($view === 'classic' || $view === 'balance' || $view === 'phases') {
        $params['view'] = $view;
    } else {
        unset($params['view']);
    }
    if ($params === []) {
        return '';
    }
    return '?' . http_build_query($params);
}

/**
 * True when any phase series point has a non-null y (A18 hide-control gate).
 *
 * @param array{l1?: list<array{x:int,y:int|null}>, l2?: list<array{x:int,y:int|null}>, l3?: list<array{x:int,y:int|null}>} $phases
 */
function hp_phases_series_has_data(array $phases): bool
{
    foreach (['l1', 'l2', 'l3'] as $key) {
        if (empty($phases[$key]) || !is_array($phases[$key])) {
            continue;
        }
        foreach ($phases[$key] as $pt) {
            if (!is_array($pt)) {
                continue;
            }
            if (array_key_exists('y', $pt) && $pt['y'] !== null && $pt['y'] !== '') {
                return true;
            }
        }
    }
    return false;
}

/**
 * Signed grid net watts from a history_5min-style row.
 * P1 grid_power_w wins. Else Fluvius quarter kWh -> average W (kWh * 4000).
 *
 * @param mixed $gridPowerW
 * @param mixed $importKwh
 * @param mixed $exportKwh
 */
function hp_grid_net_w($gridPowerW, $importKwh, $exportKwh): ?float
{
    if ($gridPowerW !== null && $gridPowerW !== '') {
        return (float)$gridPowerW;
    }
    $hasImp = ($importKwh !== null && $importKwh !== '');
    $hasExp = ($exportKwh !== null && $exportKwh !== '');
    if (!$hasImp && !$hasExp) {
        return null;
    }
    $impW = $hasImp ? ((float)$importKwh * 4000.0) : 0.0;
    $expW = $hasExp ? ((float)$exportKwh * 4000.0) : 0.0;
    return $impW - $expW;
}

/**
 * Balance band watts from solar, signed grid net, and optional battery (L6).
 * House load = solar + grid_net - battery_w (charge +, discharge -).
 * Returns null when neither solar nor grid has a sample.
 *
 * @return array{
 *   production: float|null,
 *   consumption: float|null,
 *   self_sufficient: float|null,
 *   grid: float|null,
 *   surplus: float|null,
 *   house_load: float|null
 * }|null
 */
function hp_balance_parts(?float $solarW, ?float $gridNetW, ?float $batteryW = null): ?array
{
    if ($solarW === null && $gridNetW === null) {
        return null;
    }
    $production = max(0.0, (float)($solarW ?? 0.0));
    if ($gridNetW === null) {
        return [
            'production' => $production,
            'consumption' => null,
            'self_sufficient' => null,
            'grid' => null,
            'surplus' => null,
            'house_load' => null,
        ];
    }
    $gridNet = (float)$gridNetW;
    $batt = ($batteryW === null) ? 0.0 : (float)$batteryW;
    // O16: house_load = solar + grid_net - battery_w (L6).
    $houseLoad = $production + $gridNet - $batt;
    $consumption = max(0.0, $houseLoad);
    $self = min($production, $consumption);
    $grid = max(0.0, $consumption - $production);
    $surplus = max(0.0, $production - $consumption);
    return [
        'production' => $production,
        'consumption' => $consumption,
        'self_sufficient' => $self,
        'grid' => $grid,
        'surplus' => $surplus,
        'house_load' => $houseLoad,
    ];
}

/**
 * Bridge runs of 1..$maxGap nulls between known values (day-graph Fluvius 1-in-3 rule).
 * Longer runs stay null (chart gap). Linear interpolation.
 *
 * @param list<float|null> $values
 * @return list<float|null>
 */
function hp_bridge_short_nulls(array $values, int $maxGap = 2): array
{
    $n = count($values);
    if ($n < 3 || $maxGap < 1) {
        return $values;
    }
    $out = $values;
    $i = 0;
    while ($i < $n) {
        if ($out[$i] !== null) {
            $i++;
            continue;
        }
        $start = $i;
        while ($i < $n && $out[$i] === null) {
            $i++;
        }
        $gapLen = $i - $start;
        $left = $start - 1;
        $right = $i;
        if (
            $gapLen >= 1
            && $gapLen <= $maxGap
            && $left >= 0
            && $right < $n
            && $out[$left] !== null
            && $out[$right] !== null
        ) {
            $a = (float)$out[$left];
            $b = (float)$out[$right];
            $span = $gapLen + 1;
            for ($k = 1; $k <= $gapLen; $k++) {
                $out[$left + $k] = $a + ($b - $a) * ($k / $span);
            }
        }
    }
    return $out;
}

/**
 * Round or null for JSON chart points.
 *
 * @param float|null $v
 */
function hp_chart_watt(?float $v): ?int
{
    if ($v === null) {
        return null;
    }
    return (int)round($v);
}

/**
 * Round for stacked Balance bands. Never null (Apex stacked areas blank on null).
 *
 * @param float|null $v
 */
function hp_chart_watt0(?float $v): int
{
    if ($v === null) {
        return 0;
    }
    return (int)round($v);
}
