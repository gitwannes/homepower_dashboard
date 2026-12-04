// --- file: chart_yaxis.js ---
/**
 * A30 (revised) + B1d: left-axis W domain for explorer / pulse.
 * - No tickAmount (Apex plot/label drift).
 * - Domain from all power series (incl. Battery); explicit min/max (no Apex autoscale).
 * - Dual-axis with SOC: one yaxis entry PER series in series order (Apex index match).
 *   Power axes share min/max; only the first power axis is shown; SOC is opposite 0-100.
 *   Do NOT set yaxis.seriesName (string or array) — that blanks type:line overlays in
 *   mixed area+line charts. Do not use a 2-axis yaxisIndex-only bind either (Surplus
 *   lands on the SOC scale when series count > axis count).
 * - Mixed charts need chart.type 'line' + per-series type area|line, and
 *   plotOptions.area.fillTo = 'origin' so bipolar areas fill to 0, not the axis floor.
 */
(function (global) {
    'use strict';

    /**
     * @param {number} range
     * @param {boolean} round
     * @returns {number}
     */
    function niceNum(range, round) {
        const r = Math.abs(Number(range));
        if (!Number.isFinite(r) || r === 0) {
            return 1;
        }
        const exp = Math.floor(Math.log10(r));
        const f = r / Math.pow(10, exp);
        let nf;
        if (round) {
            if (f < 1.5) {
                nf = 1;
            } else if (f < 3) {
                nf = 2;
            } else if (f < 7) {
                nf = 5;
            } else {
                nf = 10;
            }
        } else if (f <= 1) {
            nf = 1;
        } else if (f <= 2) {
            nf = 2;
        } else if (f <= 5) {
            nf = 5;
        } else {
            nf = 10;
        }
        return nf * Math.pow(10, exp);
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
        for (let i = 0; i < points.length; i++) {
            const p = points[i];
            let y = null;
            if (p !== null && typeof p === 'object') {
                y = p.y;
            } else {
                y = p;
            }
            if (y === null || y === undefined || !Number.isFinite(Number(y))) {
                continue;
            }
            const n = Number(y);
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
        let len = 0;
        for (let s = 0; s < stackSeries.length; s++) {
            const d = stackSeries[s] && stackSeries[s].data;
            if (Array.isArray(d) && d.length > len) {
                len = d.length;
            }
        }
        for (let i = 0; i < len; i++) {
            let sum = 0;
            let any = false;
            for (let s = 0; s < stackSeries.length; s++) {
                const d = stackSeries[s] && stackSeries[s].data;
                if (!Array.isArray(d) || i >= d.length) {
                    continue;
                }
                const p = d[i];
                let y = null;
                if (p !== null && typeof p === 'object') {
                    y = p.y;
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
        const acc = { min: Infinity, max: -Infinity };
        if (!Array.isArray(series)) {
            return null;
        }
        if (!stacked) {
            for (let i = 0; i < series.length; i++) {
                const s = series[i];
                if (!s || isSocSeries(s)) {
                    continue;
                }
                extendPoints(s.data, acc);
            }
        } else {
            const bands = [];
            const overlays = [];
            for (let i = 0; i < series.length; i++) {
                const s = series[i];
                if (!s || isSocSeries(s)) {
                    continue;
                }
                // Battery may be type area (stroke-only) so it still draws; never stack it.
                if (s.type === 'line' || s.name === 'Battery' || s.group === 'hp_overlay') {
                    overlays.push(s);
                } else {
                    bands.push(s);
                }
            }
            extendStacked(bands, acc);
            for (let i = 0; i < overlays.length; i++) {
                extendPoints(overlays[i].data, acc);
            }
        }
        if (!Number.isFinite(acc.min) || !Number.isFinite(acc.max)) {
            return null;
        }
        return { min: acc.min, max: acc.max };
    }

    /**
     * Nice 1-2-5 W bounds. Pads one step so Apex does not clip values == max.
     *
     * @param {number} dataMin
     * @param {number} dataMax
     * @param {{nonNegative?: boolean, forceZero?: boolean}} [opts]
     * @returns {{min: number, max: number}}
     */
    function hpNiceWattDomain(dataMin, dataMax, opts) {
        const o = opts || {};
        const nonNegative = !!o.nonNegative;
        const forceZero = o.forceZero !== false && !nonNegative;

        let dMin = Number(dataMin);
        let dMax = Number(dataMax);
        if (!Number.isFinite(dMin) || !Number.isFinite(dMax)) {
            return nonNegative ? { min: 0, max: 1000 } : { min: -1000, max: 1000 };
        }
        if (nonNegative) {
            dMin = Math.max(0, dMin);
            if (dMax < dMin) {
                dMax = dMin;
            }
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
            if (nonNegative) {
                dMin = 0;
                dMax = dMax === 0 ? 1000 : dMax;
            } else if (dMin === 0) {
                dMin = -1000;
                dMax = 1000;
            } else if (dMin > 0) {
                dMin = 0;
            } else {
                dMax = 0;
            }
        }

        const span = Math.max(1, dMax - dMin);
        const step = Math.max(1, niceNum(span / 5, true));
        let min = Math.floor(dMin / step) * step - step;
        let max = Math.ceil(dMax / step) * step + step;
        if (nonNegative) {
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
            max = min + step;
        }
        return { min: Math.round(min), max: Math.round(max) };
    }

    /**
     * @param {object} options Apex chart options
     * @param {{stacked?: boolean, nonNegative?: boolean, forceZero?: boolean}} [opts]
     * @returns {object}
     */
    function hpApplyExplorerPowerYAxis(options, opts) {
        if (!options || !Array.isArray(options.series)) {
            return options;
        }
        const o = opts || {};
        const stacked = !!o.stacked;
        const nonNegative = !!o.nonNegative;
        const forceZero = o.forceZero !== false && !nonNegative;

        const extent = hpExtentPowerSeries(options.series, stacked);
        const domain = extent
            ? hpNiceWattDomain(extent.min, extent.max, { nonNegative: nonNegative, forceZero: forceZero })
            : hpNiceWattDomain(nonNegative ? 0 : -1000, 1000, { nonNegative: nonNegative, forceZero: forceZero });

        const yLeftPrev = Array.isArray(options.yaxis) ? options.yaxis[0] : options.yaxis;
        const wattLabels = (yLeftPrev && yLeftPrev.labels)
            ? yLeftPrev.labels
            : {
                formatter: function (val) {
                    if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                        return '';
                    }
                    return Number(val).toFixed(0) + ' W';
                },
                style: { fontSize: '10px', colors: '#94a3b8' }
            };

        const powerSeries = [];
        let socSeries = null;
        for (let i = 0; i < options.series.length; i++) {
            const s = options.series[i];
            if (!s) {
                continue;
            }
            if (isSocSeries(s)) {
                socSeries = s;
            } else {
                powerSeries.push(s);
            }
        }

        // Bipolar area charts: fill toward 0, not the panel floor (Apex default 'end'
        // with an explicit negative min paints Surplus as a band on the axis bottom).
        if (!options.plotOptions) {
            options.plotOptions = {};
        }
        options.plotOptions.area = Object.assign({}, options.plotOptions.area || {}, {
            fillTo: 'origin'
        });

        if (socSeries && powerSeries.length) {
            // One yaxis per series (index match). No seriesName — that blanks line strokes.
            const ySocPrev = Array.isArray(options.yaxis) && options.yaxis.length
                ? options.yaxis[options.yaxis.length - 1]
                : null;
            const socLabels = (ySocPrev && ySocPrev.labels && ySocPrev.opposite)
                ? ySocPrev.labels
                : {
                    formatter: function (val) {
                        if (val === null || val === undefined || !Number.isFinite(Number(val))) {
                            return '';
                        }
                        return Number(val).toFixed(0) + '%';
                    },
                    style: { fontSize: '10px', colors: '#000000' }
                };
            const socTitle = (ySocPrev && ySocPrev.title && ySocPrev.opposite)
                ? ySocPrev.title
                : {
                    text: 'SOC %',
                    style: { color: '#000000', fontSize: '11px' }
                };
            const yaxes = [];
            let shownW = false;
            for (let i = 0; i < options.series.length; i++) {
                const s = options.series[i];
                if (!s) {
                    continue;
                }
                delete s.yaxisIndex;
                if (isSocSeries(s)) {
                    yaxes.push({
                        opposite: true,
                        min: 0,
                        max: 100,
                        tickAmount: 5,
                        forceNiceScale: false,
                        show: true,
                        labels: socLabels,
                        title: socTitle,
                        axisBorder: { show: true },
                        axisTicks: { show: true }
                    });
                } else {
                    const showAxis = !shownW;
                    shownW = true;
                    yaxes.push({
                        min: domain.min,
                        max: domain.max,
                        forceNiceScale: false,
                        show: showAxis,
                        showAlways: showAxis,
                        labels: showAxis ? wattLabels : { show: false },
                        axisBorder: { show: showAxis },
                        axisTicks: { show: showAxis }
                    });
                }
            }
            options.yaxis = yaxes;
        } else {
            for (let i = 0; i < options.series.length; i++) {
                if (options.series[i]) {
                    delete options.series[i].yaxisIndex;
                }
            }
            const base = (yLeftPrev && typeof yLeftPrev === 'object') ? yLeftPrev : {};
            options.yaxis = Object.assign({}, base, {
                min: domain.min,
                max: domain.max,
                forceNiceScale: false,
                labels: wattLabels
            });
            delete options.yaxis.seriesName;
            delete options.yaxis.opposite;
            if (nonNegative && options.yaxis.min === undefined) {
                options.yaxis.min = 0;
            }
        }
        return options;
    }

    global.hpExtentPowerSeries = hpExtentPowerSeries;
    global.hpNiceWattDomain = hpNiceWattDomain;
    global.hpApplyExplorerPowerYAxis = hpApplyExplorerPowerYAxis;
})(typeof window !== 'undefined' ? window : this);
