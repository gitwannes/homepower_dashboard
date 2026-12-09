// --- file: chart_phases_series.js ---
/**
 * A31: Phases view series checkboxes — defaults, localStorage, net-injection Surplus.
 * Surfaces: index + analytics Phases only.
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

    global.hpPhasesSeriesDefaults = hpPhasesSeriesDefaults;
    global.hpLoadPhasesSeriesPrefs = hpLoadPhasesSeriesPrefs;
    global.hpSavePhasesSeriesPrefs = hpSavePhasesSeriesPrefs;
    global.hpNetInjectionXy = hpNetInjectionXy;
    global.hpReadPhasesSeriesFromDom = hpReadPhasesSeriesFromDom;
    global.hpApplyPhasesSeriesToDom = hpApplyPhasesSeriesToDom;
})(typeof window !== 'undefined' ? window : this);
