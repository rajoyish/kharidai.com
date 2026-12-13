/**
 * The zone the shop's times are shown in. Times are stored in UTC.
 *
 * Fixed rather than left to the runtime: the SSR server and the browser can
 * sit in different zones, and a time each renders differently is a hydration
 * mismatch that throws away the server render.
 */
export const SHOP_TIME_ZONE = 'Asia/Kathmandu';

type ShopTimeParts = Pick<
    Intl.DateTimeFormatOptions,
    'day' | 'month' | 'year' | 'weekday'
>;

/**
 * Format a time the way the whole shop shows times: in Nepal time, on a
 * 12-hour clock with an upper-case AM/PM, for example "10 Dec, 9:13 AM".
 *
 * Pass the date parts to show; with none, only the time is shown. The locale
 * and zone are fixed, so the server render and the browser always agree.
 */
export function shopTimeFormatter(
    parts: ShopTimeParts = {},
): (value: string | number | Date) => string {
    const formatter = new Intl.DateTimeFormat('en-GB', {
        ...parts,
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
        timeZone: SHOP_TIME_ZONE,
    });

    // Node and the browser ship different ICU data, which disagree on the
    // space before AM/PM (a narrow no-break space in one, a plain space in
    // the other). Every space is written as a plain one so both render the
    // very same text.
    return (value) =>
        formatter
            .formatToParts(new Date(value))
            .map((part) =>
                part.type === 'dayPeriod'
                    ? part.value.toUpperCase()
                    : part.value.replace(/\s/gu, ' '),
            )
            .join('');
}

/** "10 Dec 2026, 9:13 AM": a date with its year, and the time. */
export const formatShopDateTime = shopTimeFormatter({
    day: 'numeric',
    month: 'short',
    year: 'numeric',
});

/** "10 Dec, 9:13 AM": a recent date without its year, and the time. */
export const formatShopDayTime = shopTimeFormatter({
    day: 'numeric',
    month: 'short',
});

/** "9:13 AM": the time alone. */
export const formatShopTime = shopTimeFormatter();
