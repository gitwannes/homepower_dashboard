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

/**
 * Date only, DD/MM/YYYY. Local wall clock.
 *
 * @param {Date} d
 * @returns {string}
 */
function hpFmtDateOnly(d) {
    return hpDtPad2(d.getDate()) + '/' + hpDtPad2(d.getMonth() + 1) + '/' + d.getFullYear();
}

/**
 * HH:MM. Local wall clock.
 *
 * @param {Date} d
 * @returns {string}
 */
function hpFmtTimeOnly(d) {
    return hpDtPad2(d.getHours()) + ':' + hpDtPad2(d.getMinutes());
}

/**
 * True when start is local midnight and end is that calendar day's last second
 * or the next local midnight (exclusive).
 *
 * @param {Date} start
 * @param {Date} end
 * @returns {boolean}
 */
function hpIsFullLocalDay(start, end) {
    if (start.getHours() !== 0 || start.getMinutes() !== 0 || start.getSeconds() !== 0 || start.getMilliseconds() !== 0) {
        return false;
    }
    var next = new Date(start.getTime());
    next.setDate(next.getDate() + 1);
    next.setHours(0, 0, 0, 0);
    if (end.getTime() === next.getTime()) {
        return true;
    }
    if (end.getTime() === next.getTime() - 1000) {
        return true;
    }
    return end.getFullYear() === start.getFullYear()
        && end.getMonth() === start.getMonth()
        && end.getDate() === start.getDate()
        && end.getHours() === 23
        && end.getMinutes() === 59
        && end.getSeconds() === 59;
}

/**
 * True when both ends are local midnight and the dates are 7 calendar days apart.
 *
 * @param {Date} start
 * @param {Date} end
 * @returns {boolean}
 */
function hpIsSevenMidnightSpan(start, end) {
    if (start.getHours() !== 0 || start.getMinutes() !== 0 || start.getSeconds() !== 0 || start.getMilliseconds() !== 0) {
        return false;
    }
    if (end.getHours() !== 0 || end.getMinutes() !== 0 || end.getSeconds() !== 0 || end.getMilliseconds() !== 0) {
        return false;
    }
    var a = Date.UTC(start.getFullYear(), start.getMonth(), start.getDate());
    var b = Date.UTC(end.getFullYear(), end.getMonth(), end.getDate());
    return Math.round((b - a) / 86400000) === 7;
}

/**
 * A33 range text for the analytics power explorer. Does not replace hpFmtDateTime.
 * Full calendar day: DD/MM/YYYY. Seven midnights: DD/MM/YYYY -> DD/MM/YYYY.
 * Same day: DD/MM/YYYY HH:MM -> HH:MM. Otherwise both dates keep their clocks.
 *
 * @param {number} startMs
 * @param {number} endMs
 * @returns {string}
 */
function hpFmtExplorerRange(startMs, endMs) {
    var start = new Date(Number(startMs));
    var end = new Date(Number(endMs));
    if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) {
        return '-';
    }
    if (hpIsFullLocalDay(start, end)) {
        return hpFmtDateOnly(start);
    }
    if (hpIsSevenMidnightSpan(start, end)) {
        return hpFmtDateOnly(start) + ' -> ' + hpFmtDateOnly(end);
    }
    var sameDay = start.getFullYear() === end.getFullYear()
        && start.getMonth() === end.getMonth()
        && start.getDate() === end.getDate();
    if (sameDay) {
        return hpFmtDateOnly(start) + ' ' + hpFmtTimeOnly(start) + ' -> ' + hpFmtTimeOnly(end);
    }
    return hpFmtDateOnly(start) + ' ' + hpFmtTimeOnly(start)
        + ' -> ' + hpFmtDateOnly(end) + ' ' + hpFmtTimeOnly(end);
}
