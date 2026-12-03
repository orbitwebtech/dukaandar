// Orders M11: date-only values (an order / expense date, a birthday, a trial end) for <input type="date">.
// The server sends them as the plain stored day ('2026-12-03'); older pages may still hold a timestamp form of the
// same day ('2026-12-03T00:00:00.000000Z'). Both are read as TEXT: going through Date (new Date(...).toISOString())
// moves the value into UTC, and when the day was made at 00:00 in a zone ahead of UTC (IST) that is the day before.

const DAY = /^(\d{4})-(\d{2})-(\d{2})/;

/** The 'Y-m-d' day of a date-only value, or '' when there is none. */
export function dateOnly(value) {
    if (value === null || value === undefined) return '';
    const m = DAY.exec(String(value));
    return m ? `${m[1]}-${m[2]}-${m[3]}` : '';
}

/**
 * The browser's own calendar day, 'Y-m-d' - only a fallback for when the page didn't send the shop's day
 * (the server's `today`, in the business time zone). Never toISOString(): that is the UTC day.
 */
export function localToday(now = new Date()) {
    const pad = (n) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}
