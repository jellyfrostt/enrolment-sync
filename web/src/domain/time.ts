/** The institution's time zone; the API sends every timestamp in UTC. */
export const DISPLAY_TIME_ZONE = 'Pacific/Auckland';

const formatter = new Intl.DateTimeFormat('en-NZ', {
  timeZone: DISPLAY_TIME_ZONE,
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
  hour: '2-digit',
  minute: '2-digit',
  second: '2-digit',
  hourCycle: 'h23',
  timeZoneName: 'short',
});

/**
 * Format a UTC ISO-8601 string as Auckland local time, e.g.
 * "2026-02-10T19:00:00Z" -> "2026-02-11 08:00:00 NZDT".
 * Fractional seconds are kept (the API stores microseconds, and an update can differ only there).
 * Returns null when the value is not a date, so the caller can show it unchanged.
 */
export function formatLocalDateTime(isoUtc: string): string | null {
  const fraction = /\d{2}:\d{2}:\d{2}\.(\d+)/.exec(isoUtc)?.[1] ?? '';
  // Date only keeps milliseconds, so parse without the fraction and add it back as text.
  const date = new Date(isoUtc.replace(/(\d{2}:\d{2}:\d{2})\.\d+/, '$1'));
  if (Number.isNaN(date.getTime())) return null;

  const part = (type: Intl.DateTimeFormatPartTypes): string =>
    formatter.formatToParts(date).find((p) => p.type === type)?.value ?? '';
  const trimmedFraction = fraction.replace(/0+$/, '');
  const seconds = trimmedFraction === '' ? part('second') : `${part('second')}.${trimmedFraction}`;

  return (
    `${part('year')}-${part('month')}-${part('day')} ` +
    `${part('hour')}:${part('minute')}:${seconds} ${part('timeZoneName')}`
  );
}
