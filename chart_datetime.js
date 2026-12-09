// --- file: chart_datetime.js ---
/**
 * Shared date-time display for charts and window labels.
 * Format: DD/MM/YYYY HH:MM (24h, browser local time). Independent of the browser locale
 * (no toLocaleString), so en-US viewers do not get AM/PM or MM/DD ordering.
 * Storage and CSV timestamps are NOT affected (they stay YYYY-MM-DD HH:MM:SS).
 */

/**
 * @param {number} n
 * @returns {string} two-digit zero-padded number
 */
function hpDtPad2(n) {
    return String(n).padStart(2, '0');
}

/**
 * @param {number|Date} value epoch milliseconds or a Date
 * @returns {string} "DD/MM/YYYY HH:MM", or "-" when the value is not a valid time
 */
function hpFmtDateTime(value) {
    const d = value instanceof Date ? value : new Date(Number(value));
    if (Number.isNaN(d.getTime())) {
        return '-';
    }
    return hpDtPad2(d.getDate()) + '/' + hpDtPad2(d.getMonth() + 1) + '/' + d.getFullYear()
        + ' ' + hpDtPad2(d.getHours()) + ':' + hpDtPad2(d.getMinutes());
}
