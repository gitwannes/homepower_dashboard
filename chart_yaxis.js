// --- file: chart_yaxis.js ---
/**
 * A30 reopen: unit-snap Y domains + shared up/down scale arrows.
 * - Fit: floor min / ceil max to the unit step (no extra pad).
 * - W / peak: force 0 into the fit, then snap. % does not force 0.
 * - Gas/water: min stays >= 0.
 * - Mode switch (Exchange/Balance/Classic/Phases) must NOT refit — callers keep a
 *   fitted domain and only refit on window change / first load.
 * - Arrows: one shared integer offset; each axis moves by its own unit step.
 *   Down may clip. Ignore a down step that would make min >= max.
 * - Labels: at most 10 per axis (coarsen label step x2/x5/x10). Never tickAmount
 *   (A30 plot/label shift). Formatter blanks non-step values.
 * - Dual-axis W+SOC: one yaxis entry PER series (Apex index match). Do NOT set
 *   yaxis.seriesName. Mixed charts need chart.type 'line' + fillTo origin.
 * - A31: drag-zoom X stash across destroy+recreate (checkboxes / Y arrows). Clear
 *   on window/mode change / reload (memory only; not localStorage).
 */
(function (global) {
    'use strict';

    var MAX_LABELS = 10;

    /** @type {Object.<string, {min: number, max: number}>} */
    var hpXZoomStash = Object.create(null);

    /**
     * Stable key for a chart host element.
     *
     * @param {Element|string|null|undefined} hostOrKey
     * @returns {string}
     */
    function hpZoomHostKey(hostOrKey) {
        if (hostOrKey == null || hostOrKey === '') {
            return '';
        }
        if (typeof hostOrKey === 'string') {
            return hostOrKey;
        }
        if (hostOrKey.id) {
            return String(hostOrKey.id);
        }
        var attr = hostOrKey.getAttribute && hostOrKey.getAttribute('data-hp-zoom-key');
        return attr ? String(attr) : '';
    }

    /**
     * Read current X zoom from a live Apex chart (globals minX/maxX).
     *
     * @param {object|null|undefined} chart
     * @returns {{min: number, max: number}|null}
     */
    function hpCaptureChartXZoom(chart) {
        try {
            if (!chart || !chart.w || !chart.w.globals) {
                return null;
            }
            var min = Number(chart.w.globals.minX);
            var max = Number(chart.w.globals.maxX);
            if (!Number.isFinite(min) || !Number.isFinite(max) || max <= min) {
                return null;
            }
            return { min: min, max: max };
        } catch (e) {
            return null;
        }
    }

    /**
     * Stash X zoom for a host before destroy+recreate.
     *
     * @param {Element|string} hostOrKey
     * @param {object|null|undefined} chart
     * @returns {void}
     */
    function hpStashChartXZoom(hostOrKey, chart) {
        var key = hpZoomHostKey(hostOrKey);
        if (!key) {
            return;
        }
        var z = hpCaptureChartXZoom(chart);
        if (z) {
            hpXZoomStash[key] = z;
        }
    }

    /**
     * Apply stashed X zoom onto Apex options.xaxis (min/max).
     *
     * @param {object} options
     * @param {Element|string} hostOrKey
     * @returns {boolean}
     */
    function hpApplyStashedChartXZoom(options, hostOrKey) {
        var key = hpZoomHostKey(hostOrKey);
        if (!key || !options) {
            return false;
        }
        var z = hpXZoomStash[key];
        if (!z || !Number.isFinite(z.min) || !Number.isFinite(z.max) || z.max <= z.min) {
            return false;
        }
        if (!options.xaxis) {
            options.xaxis = {};
        }
        options.xaxis.min = z.min;
        options.xaxis.max = z.max;
        return true;
    }

    /**
     * Clear stashed zoom for one host, or all when hostOrKey is null/empty.
     *
     * @param {Element|string|null|undefined} hostOrKey
     * @returns {void}
     */
    function hpClearChartXZoom(hostOrKey) {
        if (hostOrKey == null || hostOrKey === '') {
            hpXZoomStash = Object.create(null);
            return;
        }
        var key = hpZoomHostKey(hostOrKey);
        if (key) {
            delete hpXZoomStash[key];
        }
    }

    /**
     * @param {string} kind
     * @param {number} [dataMax]
     * @returns {number}
     */
    function hpUnitStep(kind, dataMax) {
        var k = String(kind || '');
        if (k === 'W') {
            return 100;
        }
        if (k === 'kW' || k === 'peak') {
            return 0.1;
        }
        if (k === 'pct' || k === '%') {
            return 10;
        }
        if (k === 'kWh') {
            var m = Number(dataMax);
            if (!Number.isFinite(m)) {
                m = 0;
            }
            if (m < 100) {
                return 10;
            }
            if (m < 1000) {
                return 100;
            }
            return 1000;
        }
        if (k === 'm3h' || k === 'm3/h') {
            return 1;
        }
        if (k === 'm3') {
            return 0.05;
        }
        if (k === 'ms' || k === 'm/s') {
            return 1;
        }
        if (k === 'C' || k === 'temp') {
            return 1;
        }
        return 1;
    }

    /**
     * @param {number} value
     * @param {number} step
     * @returns {number}
     */
    function floorToStep(value, step) {
        var s = Number(step);
        if (!Number.isFinite(s) || s <= 0) {
            return value;
        }
        // Avoid float dust (0.05 / 0.1).
        var n = Math.floor((value / s) + 1e-12) * s;
        return roundStep(n, s);
    }

    /**
     * @param {number} value
     * @param {number} step
     * @returns {number}
     */
    function ceilToStep(value, step) {
        var s = Number(step);
        if (!Number.isFinite(s) || s <= 0) {
            return value;
        }
        var n = Math.ceil((value / s) - 1e-12) * s;
        return roundStep(n, s);
    }

    /**
     * @param {number} value
     * @param {number} step
     * @returns {number}
     */
    function roundStep(value, step) {
        var s = Number(step);
        if (!Number.isFinite(s) || s <= 0) {
            return value;
        }
        var decimals = 0;
        var t = s;
        while (decimals < 6 && Math.abs(t - Math.round(t)) > 1e-9) {
            t *= 10;
            decimals += 1;
        }
        var f = Math.pow(10, decimals);
        return Math.round(value * f) / f;
    }

    /**
     * Snap a data extent to the unit grid.
     *
     * @param {number} dataMin
     * @param {number} dataMax
     * @param {{kind: string, forceZero?: boolean, minZero?: boolean}} opts
     * @returns {{min: number, max: number, step: number, kind: string}}
     */
    function hpSnapDomain(dataMin, dataMax, opts) {
        var o = opts || {};
        var kind = String(o.kind || 'W');
        var forceZero = !!o.forceZero;
        var minZero = !!o.minZero;

        var dMin = Number(dataMin);
        var dMax = Number(dataMax);
        if (!Number.isFinite(dMin) || !Number.isFinite(dMax)) {
            dMin = 0;
            dMax = kind === 'pct' ? 100 : (kind === 'W' ? 1000 : 1);
        }
        if (dMax < dMin) {
            var swap = dMin;
            dMin = dMax;
            dMax = swap;
        }
        if (minZero) {
            dMin = Math.max(0, dMin);
        }
        if (forceZero) {
            if (dMin > 0) {
                dMin = 0;
            }
            if (dMax < 0) {
                dMax = 0;
            }
        }
        if (dMax === dMin) {
            if (forceZero || minZero) {
                dMin = minZero || dMin >= 0 ? 0 : dMin;
                if (dMax === 0) {
                    dMax = hpUnitStep(kind, 0);
                }
            } else {
                dMax = dMin + hpUnitStep(kind, Math.abs(dMin));
            }
        }

        var step = hpUnitStep(kind, dMax);
        var min = floorToStep(dMin, step);
        var max = ceilToStep(dMax, step);
        if (minZero && min < 0) {
            min = 0;
        }
        if (forceZero) {
            if (dMin >= 0) {
                min = 0;
            } else if (min > 0) {
                min = 0;
            }
            if (dMax <= 0) {
                max = 0;
            } else if (max < 0) {
                max = 0;
            }
        }
        if (max <= min) {
            max = roundStep(min + step, step);
        }
        return { min: min, max: max, step: step, kind: kind };
    }

    /**
     * Label step so (max-min)/labelStep <= 10.
     * labelBase may be finer than the domain unit (e.g. SOC snap 10, labels from 1%).
     * Multipliers x2 / x5 / x10 of labelBase.
     *
     * @param {number} min
     * @param {number} max
     * @param {number} unitStep domain snap step (fallback base)
     * @param {number} [labelBase] optional finer label unit
     * @returns {number}
     */
    function hpLabelStep(min, max, unitStep, labelBase) {
        var span = Math.abs(Number(max) - Number(min));
        var base = Number(labelBase);
        if (!Number.isFinite(base) || base <= 0) {
            base = Number(unitStep);
        }
        if (!Number.isFinite(span) || span <= 0) {
            return Number.isFinite(base) && base > 0 ? base : 1;
        }
        if (!Number.isFinite(base) || base <= 0) {
            base = 1;
        }
        var mults = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1000];
        for (var i = 0; i < mults.length; i++) {
            var ls = base * mults[i];
            // intervals = span/ls; labels = intervals+1. Cap labels at MAX_LABELS.
            if (span / ls <= (MAX_LABELS - 1) + 1e-9) {
                return roundStep(ls, base);
            }
        }
        return roundStep(base * mults[mults.length - 1], base);
    }

    /**
     * Apply an integer arrow offset. Up = +1 widens both ends by one unit step.
     * Returns null when a down step would invert the domain.
     *
     * @param {{min: number, max: number, step: number}} domain
     * @param {number} offset
     * @returns {{min: number, max: number, step: number}|null}
     */
    function hpApplyYOffset(domain, offset) {
        if (!domain) {
            return null;
        }
        var step = Number(domain.step);
        var off = Number(offset) || 0;
        if (!Number.isFinite(step) || step <= 0) {
            return { min: domain.min, max: domain.max, step: domain.step };
        }
        var min = roundStep(domain.min - off * step, step);
        var max = roundStep(domain.max + off * step, step);
        if (max <= min) {
            return null;
        }
        return { min: min, max: max, step: step, kind: domain.kind };
    }

    /**
     * @param {*} points
     * @param {{min: number, max: number}} acc
     * @returns {void}
     */
    function extendPoints(points, acc) {
        if (!Array.isArray(points)) {
            return;
        }
        for (var i = 0; i < points.length; i++) {
            var p = points[i];
            var y = null;
            if (p !== null && typeof p === 'object') {
                y = Array.isArray(p) ? p[1] : p.y;
            } else {
                y = p;
            }
            if (y === null || y === undefined || !Number.isFinite(Number(y))) {
                continue;
            }
            var n = Number(y);
            if (n < acc.min) {
                acc.min = n;
            }
            if (n > acc.max) {
                acc.max = n;
            }
        }
    }

    /**
     * @param {Array<object>} stackSeries
     * @param {{min: number, max: number}} acc
     * @returns {void}
     */
    function extendStacked(stackSeries, acc) {
        var len = 0;
        for (var s = 0; s < stackSeries.length; s++) {
            var d = stackSeries[s] && stackSeries[s].data;
            if (Array.isArray(d) && d.length > len) {
                len = d.length;
            }
        }
        for (var i = 0; i < len; i++) {
            var sum = 0;
            var any = false;
            for (var si = 0; si < stackSeries.length; si++) {
                var dd = stackSeries[si] && stackSeries[si].data;
                if (!Array.isArray(dd) || i >= dd.length) {
                    continue;
                }
                var p = dd[i];
                var y = null;
                if (p !== null && typeof p === 'object') {
                    y = Array.isArray(p) ? p[1] : p.y;
                } else {
                    y = p;
                }
                if (y === null || y === undefined || !Number.isFinite(Number(y))) {
                    continue;
                }
                sum += Number(y);
                any = true;
            }
            if (!any) {
                continue;
            }
            if (sum < acc.min) {
                acc.min = sum;
            }
            if (sum > acc.max) {
                acc.max = sum;
            }
        }
    }

    /**
     * @param {object|null|undefined} s
     * @returns {boolean}
     */
    function isSocSeries(s) {
        return !!(s && (s.name === 'SOC' || s.yaxisIndex === 1));
    }

    /**
     * @param {Array<object>|null|undefined} series
     * @param {boolean} stacked
     * @returns {{min: number, max: number}|null}
     */
    function hpExtentPowerSeries(series, stacked) {
        var acc = { min: Infinity, max: -Infinity };
        if (!Array.isArray(series)) {
            return null;
        }
        if (!stacked) {
            for (var i = 0; i < series.length; i++) {
                var s = series[i];
                if (!s || isSocSeries(s)) {
                    continue;
                }
                extendPoints(s.data, acc);
            }
        } else {
            var bands = [];
            var overlays = [];
            for (var j = 0; j < series.length; j++) {
                var ss = series[j];
                if (!ss || isSocSeries(ss)) {
                    continue;
                }
                if (ss.type === 'line' || ss.name === 'Battery' || ss.group === 'hp_overlay') {
                    overlays.push(ss);
                } else {
                    bands.push(ss);
                }
            }
            extendStacked(bands, acc);
            for (var k = 0; k < overlays.length; k++) {
                extendPoints(overlays[k].data, acc);
            }
        }
        if (!Number.isFinite(acc.min) || !Number.isFinite(acc.max)) {
            return null;
        }
        return { min: acc.min, max: acc.max };
    }

    /**
     * @param {Array<object>|null|undefined} series
     * @returns {{min: number, max: number}|null}
     */
    function hpExtentSocSeries(series) {
        var acc = { min: Infinity, max: -Infinity };
        if (!Array.isArray(series)) {
            return null;
        }
        for (var i = 0; i < series.length; i++) {
            if (isSocSeries(series[i])) {
                extendPoints(series[i].data, acc);
            }
        }
        if (!Number.isFinite(acc.min) || !Number.isFinite(acc.max)) {
            return null;
        }
        return { min: acc.min, max: acc.max };
    }

    /**
     * @param {Array<*>|null|undefined} points
     * @returns {{min: number, max: number}|null}
     */
    function hpExtentPoints(points) {
        var acc = { min: Infinity, max: -Infinity };
        extendPoints(points, acc);
        if (!Number.isFinite(acc.min) || !Number.isFinite(acc.max)) {
            return null;
        }
        return { min: acc.min, max: acc.max };
    }

    /**
     * @param {number} val
     * @param {number} step
     * @param {number} [decimals]
     * @returns {string}
     */
    function formatTick(val, step, decimals) {
        if (val === null || val === undefined || !Number.isFinite(Number(val))) {
            return '';
        }
        var n = Number(val);
        var d = decimals;
        if (d === undefined || d === null) {
            d = 0;
            var t = Math.abs(Number(step));
            while (d < 6 && Math.abs(t - Math.round(t)) > 1e-9) {
                t *= 10;
                d += 1;
            }
        }
        return n.toFixed(d);
    }

    /**
     * Default label base for a domain kind. SOC uses 1% labels (domain still snaps by 10).
     *
     * @param {{min: number, max: number, step: number, kind?: string}} domain
     * @returns {number}
     */
    function hpLabelBase(domain) {
        var kind = domain && domain.kind ? String(domain.kind) : '';
        if (kind === 'pct' || kind === '%') {
            return 1;
        }
        return domain && Number.isFinite(Number(domain.step)) && Number(domain.step) > 0
            ? Number(domain.step)
            : 1;
    }

    /**
     * Apex label formatter: always print (ticks are placed on the label grid via tickAmount).
     *
     * @param {{min: number, max: number, step: number, kind?: string}} domain
     * @param {string} [suffix]
     * @param {number} [decimals]
     * @param {number} [labelStep]
     * @returns {function(number): string}
     */
    function hpAxisLabelFormatter(domain, suffix, decimals, labelStep) {
        var step = Number(labelStep);
        if (!Number.isFinite(step) || step <= 0) {
            step = hpLabelStep(domain.min, domain.max, domain.step, hpLabelBase(domain));
        }
        var suf = suffix || '';
        return function (val) {
            if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                return '';
            }
            return formatTick(Number(val), step, decimals) + suf;
        };
    }

    /**
     * Build a single Apex yaxis object from a (possibly offset) domain.
     * Places ticks on the label grid with tickAmount (= interval count) so labels
     * are not blanked. Domain min/max stay exact (forceNiceScale false).
     *
     * @param {{min: number, max: number, step: number, kind?: string}} domain
     * @param {object} [extra]
     * @returns {object}
     */
    function hpBuildYAxis(domain, extra) {
        var e = extra || {};
        var suffix = e.suffix || '';
        var decimals = e.decimals;
        var labelBase = e.labelBase != null ? Number(e.labelBase) : hpLabelBase(domain);
        var labelStep = hpLabelStep(domain.min, domain.max, domain.step, labelBase);
        var span = Math.abs(Number(domain.max) - Number(domain.min));
        var intervals = Math.max(1, Math.round(span / labelStep));
        // Keep ≤ MAX_LABELS labels (= intervals + 1).
        while (intervals + 1 > MAX_LABELS && labelStep > 0) {
            labelStep = roundStep(labelStep * 2, labelBase > 0 ? labelBase : labelStep);
            intervals = Math.max(1, Math.round(span / labelStep));
            if (labelStep > span) {
                intervals = 1;
                break;
            }
        }
        var labels = e.labels;
        if (!labels) {
            labels = {
                formatter: hpAxisLabelFormatter(domain, suffix, decimals, labelStep),
                style: e.labelStyle || { fontSize: '10px', colors: '#94a3b8' }
            };
        } else if (labels.formatter && e.rebindFormatter !== false && suffix !== undefined) {
            // Callers may pass style-only fragments; keep explicit formatters as-is.
        }
        var axis = {
            min: domain.min,
            max: domain.max,
            tickAmount: intervals,
            forceNiceScale: false,
            show: e.show !== false,
            showAlways: e.show !== false,
            labels: e.show === false ? { show: false } : labels,
            axisBorder: { show: e.show !== false },
            axisTicks: { show: e.show !== false }
        };
        if (e.opposite) {
            axis.opposite = true;
        }
        if (e.title) {
            axis.title = e.title;
        }
        if (e.seriesName) {
            axis.seriesName = e.seriesName;
        }
        return axis;
    }

    /**
     * Fit or reuse power (+ optional SOC) domains, then write options.yaxis.
     *
     * @param {object} options Apex chart options
     * @param {{
     *   stacked?: boolean,
     *   nonNegative?: boolean,
     *   forceZero?: boolean,
     *   fitted?: {watt: object, soc: object|null}|null,
     *   offset?: number
     * }} [opts]
     * @returns {{fitted: {watt: object, soc: object|null}, offset: number}}
     */
    function hpApplyExplorerPowerYAxis(options, opts) {
        var empty = { fitted: null, offset: 0 };
        if (!options || !Array.isArray(options.series)) {
            return empty;
        }
        var o = opts || {};
        var stacked = !!o.stacked;
        var nonNegative = !!o.nonNegative;
        var forceZero = o.forceZero !== false && !nonNegative;
        var offset = Number(o.offset) || 0;

        var powerSeries = [];
        var socSeries = null;
        for (var i = 0; i < options.series.length; i++) {
            var s = options.series[i];
            if (!s) {
                continue;
            }
            if (isSocSeries(s)) {
                socSeries = s;
            } else {
                powerSeries.push(s);
            }
        }

        var fitted = o.fitted || null;
        if (!fitted || !fitted.watt) {
            var extent = hpExtentPowerSeries(options.series, stacked);
            var wattSnap = extent
                ? hpSnapDomain(extent.min, extent.max, {
                    kind: 'W',
                    forceZero: forceZero || nonNegative,
                    minZero: nonNegative
                })
                : hpSnapDomain(nonNegative ? 0 : -1000, 1000, {
                    kind: 'W',
                    forceZero: forceZero || nonNegative,
                    minZero: nonNegative
                });
            var socSnap = null;
            if (socSeries) {
                var socExt = hpExtentSocSeries(options.series);
                socSnap = socExt
                    ? hpSnapDomain(socExt.min, socExt.max, { kind: 'pct' })
                    : hpSnapDomain(0, 100, { kind: 'pct' });
            }
            fitted = { watt: wattSnap, soc: socSnap };
        } else if (socSeries && !fitted.soc) {
            // Window fit had no SOC; series appeared later — fit SOC once, keep W.
            var socExt2 = hpExtentSocSeries(options.series);
            fitted = {
                watt: fitted.watt,
                soc: socExt2
                    ? hpSnapDomain(socExt2.min, socExt2.max, { kind: 'pct' })
                    : hpSnapDomain(0, 100, { kind: 'pct' })
            };
        }

        var wattDom = hpApplyYOffset(fitted.watt, offset);
        if (!wattDom) {
            wattDom = fitted.watt;
            offset = 0;
        }
        var socDom = null;
        if (fitted.soc) {
            socDom = hpApplyYOffset(fitted.soc, offset);
            if (!socDom) {
                wattDom = fitted.watt;
                socDom = fitted.soc;
                offset = 0;
            }
        }

        if (!options.plotOptions) {
            options.plotOptions = {};
        }
        options.plotOptions.area = Object.assign({}, options.plotOptions.area || {}, {
            fillTo: 'origin'
        });

        var yLeftPrev = Array.isArray(options.yaxis) ? options.yaxis[0] : options.yaxis;
        var wattLabelStyle = (yLeftPrev && yLeftPrev.labels && yLeftPrev.labels.style)
            ? yLeftPrev.labels.style
            : { fontSize: '10px', colors: '#94a3b8' };

        if (socSeries && powerSeries.length && socDom) {
            var ySocPrev = Array.isArray(options.yaxis) && options.yaxis.length
                ? options.yaxis[options.yaxis.length - 1]
                : null;
            var socTitle = (ySocPrev && ySocPrev.title && ySocPrev.opposite)
                ? ySocPrev.title
                : {
                    text: 'State of Charge (%)',
                    style: { color: '#000000', fontSize: '11px' }
                };
            var socLabelStyle = (ySocPrev && ySocPrev.labels && ySocPrev.opposite && ySocPrev.labels.style)
                ? ySocPrev.labels.style
                : { fontSize: '10px', colors: '#000000' };
            var yaxes = [];
            var shownW = false;
            for (var yi = 0; yi < options.series.length; yi++) {
                var ys = options.series[yi];
                if (!ys) {
                    continue;
                }
                delete ys.yaxisIndex;
                if (isSocSeries(ys)) {
                    // Domain snaps by 10%; labels start at 1% and coarsen to <=10 ticks.
                    yaxes.push(hpBuildYAxis(socDom, {
                        opposite: true,
                        show: true,
                        suffix: '%',
                        decimals: 0,
                        labelBase: 1,
                        labelStyle: socLabelStyle,
                        title: socTitle
                    }));
                } else {
                    var showAxis = !shownW;
                    shownW = true;
                    yaxes.push(hpBuildYAxis(wattDom, {
                        show: showAxis,
                        suffix: showAxis ? ' W' : '',
                        decimals: 0,
                        labelStyle: wattLabelStyle,
                        labels: showAxis ? undefined : { show: false }
                    }));
                }
            }
            options.yaxis = yaxes;
        } else {
            for (var zi = 0; zi < options.series.length; zi++) {
                if (options.series[zi]) {
                    delete options.series[zi].yaxisIndex;
                }
            }
            var base = (yLeftPrev && typeof yLeftPrev === 'object') ? yLeftPrev : {};
            options.yaxis = Object.assign({}, base, hpBuildYAxis(wattDom, {
                show: true,
                suffix: ' W',
                decimals: 0,
                labelStyle: wattLabelStyle
            }));
            delete options.yaxis.seriesName;
            delete options.yaxis.opposite;
        }

        return { fitted: fitted, offset: offset };
    }

    /**
     * Apply a single snapped (+offset) domain onto options.yaxis (object or array[0]).
     *
     * @param {object} options
     * @param {{min: number, max: number, step: number}} domain
     * @param {object} [extra] passed to hpBuildYAxis
     * @returns {object}
     */
    function hpApplySingleYAxis(options, domain, extra) {
        if (!options || !domain) {
            return options;
        }
        var axis = hpBuildYAxis(domain, extra || {});
        if (Array.isArray(options.yaxis)) {
            var first = Object.assign({}, options.yaxis[0] || {}, axis);
            options.yaxis = [first].concat(options.yaxis.slice(1));
        } else if (options.yaxis && typeof options.yaxis === 'object') {
            options.yaxis = Object.assign({}, options.yaxis, axis);
        } else {
            options.yaxis = axis;
        }
        return options;
    }

    /**
     * Ensure the Apex host sits in a relative wrap so scale buttons survive zoom.
     * Apex clears the mount element's children on selection/zoom; buttons must NOT
     * be children of that host.
     *
     * @param {HTMLElement} host
     * @returns {HTMLElement}
     */
    function hpEnsureYScaleWrap(host) {
        var parent = host.parentElement;
        if (parent && parent.classList && parent.classList.contains('hp-chart-yscale-wrap')) {
            return parent;
        }
        var wrap = document.createElement('div');
        wrap.className = 'hp-chart-yscale-wrap';
        wrap.style.cssText = 'position:relative;width:100%;';
        if (host.parentNode) {
            host.parentNode.insertBefore(wrap, host);
            wrap.appendChild(host);
        }
        return wrap;
    }

    /**
     * Mount up/down Y-scale buttons on a wrapper around the Apex host (not inside it).
     *
     * @param {HTMLElement|null} host
     * @param {{onUp: function(): void, onDown: function(): void}} handlers
     * @param {object} [chart] optional ApexCharts instance - remount after zoom/updated
     * @returns {void}
     */
    function hpMountYScaleButtons(host, handlers, chart) {
        if (!host || !handlers) {
            return;
        }
        var shell = hpEnsureYScaleWrap(host);
        var existing = null;
        for (var ci = 0; ci < shell.children.length; ci++) {
            if (shell.children[ci].classList && shell.children[ci].classList.contains('hp-yscale-btns')) {
                existing = shell.children[ci];
                break;
            }
        }
        if (existing) {
            existing.remove();
        }
        // Also remove any leftover buttons incorrectly left inside the Apex host.
        var stray = host.querySelector('.hp-yscale-btns');
        if (stray) {
            stray.remove();
        }
        var btns = document.createElement('div');
        btns.className = 'hp-yscale-btns';
        btns.setAttribute('role', 'group');
        btns.setAttribute('aria-label', 'Y axis scale');
        btns.style.cssText = [
            'position:absolute',
            'right:4px',
            'top:50%',
            'transform:translateY(-50%)',
            'z-index:20',
            'display:flex',
            'flex-direction:column',
            'gap:4px',
            'pointer-events:auto'
        ].join(';');

        function makeBtn(label, title, fn) {
            var b = document.createElement('button');
            b.type = 'button';
            b.title = title;
            b.setAttribute('aria-label', title);
            b.textContent = label;
            b.style.cssText = [
                'width:28px',
                'height:28px',
                'border-radius:8px',
                'border:1px solid #cbd5e1',
                'background:#fff',
                'color:#334155',
                'font-size:14px',
                'font-weight:700',
                'line-height:1',
                'cursor:pointer',
                'box-shadow:0 1px 2px rgba(15,23,42,0.08)'
            ].join(';');
            b.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                fn();
            });
            return b;
        }

        btns.appendChild(makeBtn('\u25B2', 'Widen Y axis', handlers.onUp));
        btns.appendChild(makeBtn('\u25BC', 'Tighten Y axis', handlers.onDown));
        shell.appendChild(btns);

        // Selection/zoom redraws Apex internals; keep buttons on the outer wrap.
        // A31: also stash X zoom on zoomed so destroy+recreate (Y arrows / series) can restore.
        if (chart && typeof chart.addEventListener === 'function' && !host.getAttribute('data-hp-yscale-bound')) {
            host.setAttribute('data-hp-yscale-bound', '1');
            var remount = function () {
                hpStashChartXZoom(host, chart);
                hpMountYScaleButtons(host, handlers, chart);
            };
            chart.addEventListener('zoomed', remount);
            chart.addEventListener('updated', remount);
        }
    }

    /**
     * Stateful helper: refit only when windowKey changes.
     *
     * @returns {{
     *   windowKey: string|null,
     *   fitted: object|null,
     *   offset: number,
     *   beginPaint: function(string): boolean,
     *   setFitted: function(object): void,
     *   nudge: function(number, function(object, number): boolean): boolean
     * }}
     */
    function hpCreateYScaleState() {
        return {
            windowKey: null,
            fitted: null,
            offset: 0,
            /**
             * @param {string} windowKey
             * @returns {boolean} true when a refit is required
             */
            beginPaint: function (windowKey) {
                var key = String(windowKey || '');
                if (this.windowKey !== key) {
                    this.windowKey = key;
                    this.fitted = null;
                    this.offset = 0;
                    return true;
                }
                return this.fitted === null;
            },
            /**
             * @param {object} fitted
             * @returns {void}
             */
            setFitted: function (fitted) {
                this.fitted = fitted;
            },
            /**
             * @param {number} dir +1 up / -1 down
             * @param {function(object, number): boolean} canApply
             * @returns {boolean}
             */
            nudge: function (dir, canApply) {
                var next = this.offset + (dir >= 0 ? 1 : -1);
                if (next < 0) {
                    // Negative offset = tighten; still allowed (may clip).
                }
                if (typeof canApply === 'function' && !canApply(this.fitted, next)) {
                    return false;
                }
                // Validate against every axis in fitted.
                if (this.fitted) {
                    var keys = Object.keys(this.fitted);
                    for (var i = 0; i < keys.length; i++) {
                        var d = this.fitted[keys[i]];
                        if (!d) {
                            continue;
                        }
                        if (!hpApplyYOffset(d, next)) {
                            return false;
                        }
                    }
                }
                this.offset = next;
                return true;
            }
        };
    }

    // Back-compat alias used by older call sites (1-2-5). Now unit-snap W.
    function hpNiceWattDomain(dataMin, dataMax, opts) {
        var o = opts || {};
        var nonNegative = !!o.nonNegative;
        var forceZero = o.forceZero !== false && !nonNegative;
        return hpSnapDomain(dataMin, dataMax, {
            kind: 'W',
            forceZero: forceZero || nonNegative,
            minZero: nonNegative
        });
    }

    /**
     * Fit or reuse a single-axis snap domain and write options.yaxis.
     *
     * @param {object} options
     * @param {object} state from hpCreateYScaleState()
     * @param {string} windowKey
     * @param {string} kind
     * @param {Array<*>|Array<Array<*>>} pointsOrLists
     * @param {{forceZero?: boolean, minZero?: boolean, suffix?: string, decimals?: number, title?: object}} [extra]
     * @returns {{min: number, max: number, step: number}}
     */
    function hpPrepareSingleAxis(options, state, windowKey, kind, pointsOrLists, extra) {
        var e = extra || {};
        if (state && typeof state.beginPaint === 'function') {
            state.beginPaint(String(windowKey || ''));
        }
        var domain = state && state.fitted && state.fitted.main ? state.fitted.main : null;
        if (!domain) {
            var acc = { min: Infinity, max: -Infinity };
            if (Array.isArray(pointsOrLists) && pointsOrLists.length && Array.isArray(pointsOrLists[0])) {
                for (var i = 0; i < pointsOrLists.length; i++) {
                    extendPoints(pointsOrLists[i], acc);
                }
            } else {
                extendPoints(pointsOrLists, acc);
            }
            domain = hpSnapDomain(
                Number.isFinite(acc.min) ? acc.min : 0,
                Number.isFinite(acc.max) ? acc.max : hpUnitStep(kind, 0),
                {
                    kind: kind,
                    forceZero: !!e.forceZero,
                    minZero: !!e.minZero
                }
            );
            if (state && typeof state.setFitted === 'function') {
                state.setFitted({ main: domain });
            }
        }
        var applied = domain;
        var off = state ? (Number(state.offset) || 0) : 0;
        var shifted = hpApplyYOffset(domain, off);
        if (shifted) {
            applied = shifted;
        } else if (state) {
            state.offset = 0;
            applied = domain;
        }
        hpApplySingleYAxis(options, applied, {
            suffix: e.suffix || '',
            decimals: e.decimals,
            title: e.title
        });
        return applied;
    }

    global.hpUnitStep = hpUnitStep;
    global.hpSnapDomain = hpSnapDomain;
    global.hpLabelStep = hpLabelStep;
    global.hpApplyYOffset = hpApplyYOffset;
    global.hpExtentPowerSeries = hpExtentPowerSeries;
    global.hpExtentSocSeries = hpExtentSocSeries;
    global.hpExtentPoints = hpExtentPoints;
    global.hpAxisLabelFormatter = hpAxisLabelFormatter;
    global.hpBuildYAxis = hpBuildYAxis;
    global.hpApplyExplorerPowerYAxis = hpApplyExplorerPowerYAxis;
    global.hpApplySingleYAxis = hpApplySingleYAxis;
    global.hpPrepareSingleAxis = hpPrepareSingleAxis;
    global.hpMountYScaleButtons = hpMountYScaleButtons;
    global.hpCreateYScaleState = hpCreateYScaleState;
    global.hpNiceWattDomain = hpNiceWattDomain;
    global.hpZoomHostKey = hpZoomHostKey;
    global.hpCaptureChartXZoom = hpCaptureChartXZoom;
    global.hpStashChartXZoom = hpStashChartXZoom;
    global.hpApplyStashedChartXZoom = hpApplyStashedChartXZoom;
    global.hpClearChartXZoom = hpClearChartXZoom;
})(typeof window !== 'undefined' ? window : this);
