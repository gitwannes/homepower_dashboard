// --- file: chart_phases_series.js ---
/**
 * A31: Phases view series checkboxes - defaults, localStorage, net-injection Surplus.
 * A33: viewframe kWh / SOC sentences for the analytics Phases checkboxes.
 * A33b: SOC same-sign run totals on the finite chart polyline (no 1 pp floor).
 * Surfaces: index + analytics Phases only. The energy helpers are analytics-only.
 */
(function (global) {
    'use strict';

    /** @type {Object.<string, boolean>} */
    var DEFAULTS = {
        sum: true,
        l1: true,
        l2: true,
        l3: true,
        battery: true,
        soc: true,
        home: false,
        solar: false,
        surplus: false
    };

    /**
     * @returns {Object.<string, boolean>}
     */
    function hpPhasesSeriesDefaults() {
        var out = {};
        var keys = Object.keys(DEFAULTS);
        for (var i = 0; i < keys.length; i++) {
            out[keys[i]] = DEFAULTS[keys[i]];
        }
        return out;
    }

    /**
     * Merge stored prefs with defaults. Invalid JSON / partial keys fill from defaults.
     *
     * @param {string} storageKey
     * @returns {Object.<string, boolean>}
     */
    function hpLoadPhasesSeriesPrefs(storageKey) {
        var out = hpPhasesSeriesDefaults();
        if (!storageKey || typeof global.localStorage === 'undefined') {
            return out;
        }
        try {
            var raw = global.localStorage.getItem(String(storageKey));
            if (!raw) {
                return out;
            }
            var parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object') {
                return out;
            }
            var keys = Object.keys(DEFAULTS);
            for (var i = 0; i < keys.length; i++) {
                var k = keys[i];
                if (Object.prototype.hasOwnProperty.call(parsed, k)) {
                    out[k] = !!parsed[k];
                }
            }
        } catch (e) {
            // Corrupt storage -> defaults.
        }
        return out;
    }

    /**
     * @param {string} storageKey
     * @param {Object.<string, boolean>} prefs
     * @returns {void}
     */
    function hpSavePhasesSeriesPrefs(storageKey, prefs) {
        if (!storageKey || typeof global.localStorage === 'undefined' || !prefs) {
            return;
        }
        var toSave = hpPhasesSeriesDefaults();
        var keys = Object.keys(DEFAULTS);
        for (var i = 0; i < keys.length; i++) {
            var k = keys[i];
            if (Object.prototype.hasOwnProperty.call(prefs, k)) {
                toSave[k] = !!prefs[k];
            }
        }
        try {
            global.localStorage.setItem(String(storageKey), JSON.stringify(toSave));
        } catch (e) {
            // Quota / private mode — ignore.
        }
    }

    /**
     * Surplus = net injection only: max(0, -grid_net). Positive W line.
     *
     * @param {Array<{x: number, y: number|null}>|*} points Signed grid net (import +, export -).
     * @returns {Array<{x: number, y: number}>}
     */
    function hpNetInjectionXy(points) {
        var out = [];
        if (!Array.isArray(points)) {
            return out;
        }
        for (var i = 0; i < points.length; i++) {
            var p = points[i];
            if (!p || p.x === null || p.x === undefined) {
                continue;
            }
            if (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y))) {
                continue;
            }
            var y = Number(p.y);
            out.push({ x: p.x, y: y < 0 ? -y : 0 });
        }
        return out;
    }

    /**
     * Read checkbox map from a legend root (inputs with data-hp-phase-series).
     *
     * @param {Element|null} root
     * @returns {Object.<string, boolean>}
     */
    function hpReadPhasesSeriesFromDom(root) {
        var out = hpPhasesSeriesDefaults();
        if (!root) {
            return out;
        }
        var inputs = root.querySelectorAll('input[data-hp-phase-series]');
        for (var i = 0; i < inputs.length; i++) {
            var el = inputs[i];
            var key = el.getAttribute('data-hp-phase-series');
            if (!key || !Object.prototype.hasOwnProperty.call(DEFAULTS, key)) {
                continue;
            }
            out[key] = !!el.checked;
        }
        return out;
    }

    /**
     * Apply prefs to checkbox inputs under root (skips missing inputs e.g. Battery gated).
     *
     * @param {Element|null} root
     * @param {Object.<string, boolean>} prefs
     * @returns {void}
     */
    function hpApplyPhasesSeriesToDom(root, prefs) {
        if (!root || !prefs) {
            return;
        }
        var inputs = root.querySelectorAll('input[data-hp-phase-series]');
        for (var i = 0; i < inputs.length; i++) {
            var el = inputs[i];
            var key = el.getAttribute('data-hp-phase-series');
            if (!key || !Object.prototype.hasOwnProperty.call(prefs, key)) {
                continue;
            }
            el.checked = !!prefs[key];
        }
    }

    /** Chip text for a preset id. The stored id stays "today". */
    var CHIP_LABELS = {
        '15m': '15 min',
        '1h': '1 h',
        '2h': '2 h',
        '6h': '6 h',
        '24h': '24 h',
        'today': '1 day',
        '7d': '7 d'
    };

    /**
     * @param {string} presetId
     * @returns {string} empty when the id is unknown
     */
    function hpPhasesChipLabel(presetId) {
        var key = String(presetId || '');
        return Object.prototype.hasOwnProperty.call(CHIP_LABELS, key) ? CHIP_LABELS[key] : '';
    }

    /**
     * Grid total with a null wherever any phase is missing, so the gap is not integrated.
     *
     * @param {Array<{x: number, y: number|null}>|*} l1
     * @param {Array<{x: number, y: number|null}>|*} l2
     * @param {Array<{x: number, y: number|null}>|*} l3
     * @returns {Array<{x: number, y: number|null}>}
     */
    function hpPhaseSumWithGaps(l1, l2, l3) {
        var map = Object.create(null);
        /**
         * @param {Array<{x: number, y: number|null}>|*} arr
         * @param {string} key
         */
        function put(arr, key) {
            if (!Array.isArray(arr)) {
                return;
            }
            for (var i = 0; i < arr.length; i++) {
                var p = arr[i];
                if (!p || p.x === null || p.x === undefined) {
                    continue;
                }
                var x = String(p.x);
                if (!map[x]) {
                    map[x] = { x: Number(p.x) };
                }
                var y = p.y;
                map[x][key] = (y === null || y === undefined || !Number.isFinite(Number(y)))
                    ? null
                    : Number(y);
            }
        }
        put(l1, 'l1');
        put(l2, 'l2');
        put(l3, 'l3');
        var xs = Object.keys(map).map(Number).sort(function (a, b) { return a - b; });
        var out = [];
        for (var i = 0; i < xs.length; i++) {
            var row = map[String(xs[i])];
            var ok = row.l1 !== null && row.l1 !== undefined
                && row.l2 !== null && row.l2 !== undefined
                && row.l3 !== null && row.l3 !== undefined
                && Number.isFinite(row.l1) && Number.isFinite(row.l2) && Number.isFinite(row.l3);
            out.push({ x: xs[i], y: ok ? (row.l1 + row.l2 + row.l3) : null });
        }
        return out;
    }

    /**
     * Surplus watts from signed grid, nulls kept. Positive injection only.
     *
     * @param {Array<{x: number, y: number|null}>|*} grid
     * @returns {Array<{x: number, y: number|null}>}
     */
    function hpSurplusWithGaps(grid) {
        var out = [];
        if (!Array.isArray(grid)) {
            return out;
        }
        for (var i = 0; i < grid.length; i++) {
            var p = grid[i];
            if (!p || p.x === null || p.x === undefined) {
                continue;
            }
            if (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y))) {
                out.push({ x: Number(p.x), y: null });
                continue;
            }
            var y = Number(p.y);
            out.push({ x: Number(p.x), y: y < 0 ? -y : 0 });
        }
        return out;
    }

    /**
     * Clip one finite segment to [t0, t1] and split its trapezoid by sign.
     * Watts * hours. A crossing zero splits into two triangles.
     *
     * @param {number} x0
     * @param {number} y0
     * @param {number} x1
     * @param {number} y1
     * @param {number} t0
     * @param {number} t1
     * @returns {{pos: number, neg: number}}
     */
    function hpSegmentWh(x0, y0, x1, y1, t0, t1) {
        var none = { pos: 0, neg: 0 };
        if (!(x1 > x0) || x1 <= t0 || x0 >= t1) {
            return none;
        }
        var xa = x0;
        var ya = y0;
        var xb = x1;
        var yb = y1;
        if (xa < t0) {
            var f0 = (t0 - xa) / (xb - xa);
            ya = ya + (f0 * (yb - ya));
            xa = t0;
        }
        if (xb > t1) {
            var f1 = (t1 - xa) / (xb - xa);
            yb = ya + (f1 * (yb - ya));
            xb = t1;
        }
        if (!(xb > xa)) {
            return none;
        }
        var hours = (xb - xa) / 3600000;
        if (ya >= 0 && yb >= 0) {
            return { pos: ((ya + yb) / 2) * hours, neg: 0 };
        }
        if (ya <= 0 && yb <= 0) {
            return { pos: 0, neg: -(((ya + yb) / 2) * hours) };
        }
        var frac = ya / (ya - yb);
        if (ya > 0) {
            return {
                pos: (ya * frac * hours) / 2,
                neg: (-yb * (1 - frac) * hours) / 2
            };
        }
        return {
            pos: (yb * (1 - frac) * hours) / 2,
            neg: (-ya * frac * hours) / 2
        };
    }

    /**
     * Trapezoid kWh of a watt polyline clipped to [startMs, endMs].
     * A null y breaks the line. mode "positive" drops the negative side.
     *
     * @param {Array<{x: number, y: number|null}>|*} points
     * @param {number} startMs
     * @param {number} endMs
     * @param {string} mode "split" or "positive"
     * @returns {{pos: number, neg: number}}
     */
    function hpTrapezoidKwh(points, startMs, endMs, mode) {
        var pos = 0;
        var neg = 0;
        if (!Array.isArray(points) || !(endMs > startMs)) {
            return { pos: 0, neg: 0 };
        }
        var prev = null;
        for (var i = 0; i < points.length; i++) {
            var p = points[i];
            if (!p || p.x === null || p.x === undefined || !Number.isFinite(Number(p.x))) {
                prev = null;
                continue;
            }
            var x = Number(p.x);
            var finite = p.y !== null && p.y !== undefined && Number.isFinite(Number(p.y));
            var y = finite ? Number(p.y) : null;
            if (prev && prev.y !== null && y !== null) {
                var part = hpSegmentWh(prev.x, prev.y, x, y, startMs, endMs);
                pos += part.pos;
                if (mode !== 'positive') {
                    neg += part.neg;
                }
            }
            prev = { x: x, y: y };
        }
        return { pos: pos / 1000, neg: neg / 1000 };
    }

    /**
     * SOC charge and discharge in percentage points (A33b).
     * Walks the same finite polyline the chart draws (null / non-finite y omitted),
     * clipped to [startMs, endMs]. Same-sign sample-to-sample deltas form one run;
     * a sign flip ends the run. No per-sample or per-run 1 pp floor. The starting
     * percent is not added - only deltas.
     *
     * @param {Array<{x: number, y: number|null}>|*} points
     * @param {number} startMs
     * @param {number} endMs
     * @returns {{charge: number, discharge: number}}
     */
    function hpSocRunTotals(points, startMs, endMs) {
        var charge = 0;
        var discharge = 0;
        if (!Array.isArray(points) || !(endMs > startMs)) {
            return { charge: 0, discharge: 0 };
        }
        /** @type {Array<{x: number, y: number}>} */
        var poly = [];
        for (var i = 0; i < points.length; i++) {
            var p = points[i];
            if (!p || p.x === null || p.x === undefined || !Number.isFinite(Number(p.x))) {
                continue;
            }
            if (p.y === null || p.y === undefined || !Number.isFinite(Number(p.y))) {
                continue;
            }
            var x = Number(p.x);
            if (x < startMs || x > endMs) {
                continue;
            }
            poly.push({ x: x, y: Number(p.y) });
        }
        if (poly.length < 2) {
            return { charge: 0, discharge: 0 };
        }
        var runSum = 0;
        for (var j = 1; j < poly.length; j++) {
            var delta = poly[j].y - poly[j - 1].y;
            if (Math.abs(delta) < 1e-12) {
                continue;
            }
            if (runSum === 0) {
                runSum = delta;
            } else if ((runSum > 0) === (delta > 0)) {
                runSum += delta;
            } else {
                if (runSum > 0) {
                    charge += runSum;
                } else {
                    discharge += -runSum;
                }
                runSum = delta;
            }
        }
        if (runSum > 0) {
            charge += runSum;
        } else if (runSum < 0) {
            discharge += -runSum;
        }
        return { charge: charge, discharge: discharge };
    }

    /**
     * @param {number} n
     * @returns {string} one decimal, comma, space, kWh
     */
    function hpFmtKwhAmount(n) {
        var v = Math.abs(Number(n));
        return v.toFixed(1).replace('.', ',') + ' kWh';
    }

    /**
     * @param {number} n
     * @returns {string} up to one decimal, comma, no space before %
     */
    function hpFmtPctAmount(n) {
        var v = Math.abs(Number(n));
        var s = v.toFixed(1);
        if (s.slice(-2) === '.0') {
            s = s.slice(0, -2);
        }
        return s.replace('.', ',') + '%';
    }

    /**
     * Both sides, one side, tie, or zero. Compare the raw totals, then format.
     *
     * @param {number} pos
     * @param {number} neg
     * @param {string} posWord
     * @param {string} negWord
     * @param {string} unit "kwh" or "pct"
     * @returns {string}
     */
    function hpFormatSplitBody(pos, neg, posWord, negWord, unit) {
        var fmt = unit === 'pct' ? hpFmtPctAmount : hpFmtKwhAmount;
        var zero = unit === 'pct' ? '0%' : '0 kWh';
        var netZero = unit === 'pct' ? 'net 0%' : 'net 0 kWh';
        var a = Number(pos) || 0;
        var b = Number(neg) || 0;
        if (a <= 0 && b <= 0) {
            return zero;
        }
        if (a > 0 && b <= 0) {
            return posWord + ' ' + fmt(a);
        }
        if (b > 0 && a <= 0) {
            return negWord + ' ' + fmt(b);
        }
        var left = posWord + ' ' + fmt(a) + ' - ' + negWord + ' ' + fmt(b);
        if (Math.abs(a - b) < 1e-9) {
            return left + ' = ' + netZero;
        }
        if (a > b) {
            return left + ' = ' + posWord + ' ' + fmt(a - b);
        }
        return left + ' = ' + negWord + ' ' + fmt(b - a);
    }

    global.hpPhasesSeriesDefaults = hpPhasesSeriesDefaults;
    global.hpLoadPhasesSeriesPrefs = hpLoadPhasesSeriesPrefs;
    global.hpSavePhasesSeriesPrefs = hpSavePhasesSeriesPrefs;
    global.hpNetInjectionXy = hpNetInjectionXy;
    global.hpReadPhasesSeriesFromDom = hpReadPhasesSeriesFromDom;
    global.hpApplyPhasesSeriesToDom = hpApplyPhasesSeriesToDom;
    global.hpPhasesChipLabel = hpPhasesChipLabel;
    global.hpPhaseSumWithGaps = hpPhaseSumWithGaps;
    global.hpSurplusWithGaps = hpSurplusWithGaps;
    global.hpTrapezoidKwh = hpTrapezoidKwh;
    global.hpSocRunTotals = hpSocRunTotals;
    global.hpFormatSplitBody = hpFormatSplitBody;
})(typeof window !== 'undefined' ? window : this);
