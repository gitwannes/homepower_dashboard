// --- file: chart_csv.js ---
/**
 * Shared chart CSV export (A32). Loaded before page scripts on analytics.php, weather.php and topn.php.
 * Format: UTF-8 BOM, ';' delimiter, ',' decimals, 'YYYY-MM-DD HH:MM:SS' local timestamp
 * (or a caller-supplied label), blank cell = gap (no zero-fill).
 */

/**
 * One exported column. Points carry x (epoch ms, or any key the caller maps via stampOf) and y.
 * @typedef {{header: string, points: Array<{x: number, y: *}>}} HpCsvColumn
 */

/**
 * dropEmptyRows: skip rows where every cell is blank (synthetic gap markers only).
 * stampOf: turns an x key into the Timestamp cell text; default is local epoch-ms stamp.
 * @typedef {{dropEmptyRows?: boolean, stampOf?: function(number): string}} HpCsvOptions
 */

/**
 * Two-digit zero padding.
 * @param {number} n integer
 * @returns {string} two-digit text
 */
function hpCsvPad2(n) {
    return String(n).padStart(2, '0');
}

/**
 * Local timestamp text for an epoch-ms x value.
 * @param {number} ms epoch milliseconds
 * @returns {string} 'YYYY-MM-DD HH:MM:SS' in local time
 */
function hpCsvLocalStamp(ms) {
    const d = new Date(ms);
    return d.getFullYear() + '-' + hpCsvPad2(d.getMonth() + 1) + '-' + hpCsvPad2(d.getDate())
        + ' ' + hpCsvPad2(d.getHours()) + ':' + hpCsvPad2(d.getMinutes()) + ':' + hpCsvPad2(d.getSeconds());
}

/**
 * Cell text: comma decimal separator; empty string for null or non-finite values.
 * @param {*} v raw value
 * @returns {string} cell text
 */
function hpCsvNum(v) {
    if (v === null || v === undefined || !Number.isFinite(Number(v))) return '';
    return String(Number(v)).replace('.', ',');
}

/**
 * Join column point lists on x into ';' rows. A column without a point at x gets a blank cell.
 * @param {HpCsvColumn[]} cols columns in output order
 * @param {HpCsvOptions} [opts] row options
 * @returns {string} CSV text including the UTF-8 BOM
 */
function hpCsvBuildText(cols, opts) {
    const o = opts || {};
    const stampOf = typeof o.stampOf === 'function' ? o.stampOf : hpCsvLocalStamp;
    /** @type {Map<number, Array<*>>} */
    const rowsByX = new Map();
    cols.forEach(function (col, idx) {
        (col.points || []).forEach(function (p) {
            if (!p || p.x === null || p.x === undefined) return;
            const x = Number(p.x);
            if (!rowsByX.has(x)) rowsByX.set(x, new Array(cols.length).fill(null));
            rowsByX.get(x)[idx] = p.y;
        });
    });
    const xs = Array.from(rowsByX.keys()).sort(function (a, b) { return a - b; });
    const lines = [['Timestamp'].concat(cols.map(function (c) { return c.header; })).join(';')];
    xs.forEach(function (x) {
        const vals = rowsByX.get(x) || [];
        const cells = vals.map(function (v) { return hpCsvNum(v); });
        if (o.dropEmptyRows && cells.every(function (c) { return c === ''; })) return;
        lines.push([stampOf(x)].concat(cells).join(';'));
    });
    return '\uFEFF' + lines.join('\r\n') + '\r\n';
}

/**
 * Build the CSV and trigger a browser download.
 * @param {string} fileName download name, e.g. energy_day_BE90_20261209.csv
 * @param {HpCsvColumn[]} cols columns in output order
 * @param {HpCsvOptions} [opts] row options
 * @returns {void}
 */
function hpCsvDownload(fileName, cols, opts) {
    const blob = new Blob([hpCsvBuildText(cols, opts)], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = fileName;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
}
