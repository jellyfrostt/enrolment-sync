import { formatLocalDateTime } from './time.ts';

describe('formatLocalDateTime (Pacific/Auckland)', () => {
  test('converts a summer UTC instant to NZDT (+13)', () => {
    expect(formatLocalDateTime('2026-02-10T19:00:00Z')).toBe('2026-02-11 08:00:00 NZDT');
  });

  test('converts a winter UTC instant to NZST (+12)', () => {
    expect(formatLocalDateTime('2026-07-01T00:00:00+00:00')).toBe('2026-07-01 12:00:00 NZST');
  });

  test('keeps microseconds so a sub-second change stays visible', () => {
    expect(formatLocalDateTime('2026-02-10T19:00:00.000001Z')).toBe('2026-02-11 08:00:00.000001 NZDT');
    expect(formatLocalDateTime('2026-02-10T19:00:00.000000Z')).toBe('2026-02-11 08:00:00 NZDT');
  });

  test('handles the autumn fall-back hour, which occurs twice locally', () => {
    // 2026-04-05 03:00 NZDT becomes 02:00 NZST; 13:30Z is the first 02:30, 14:30Z the second.
    expect(formatLocalDateTime('2026-04-04T13:30:00Z')).toBe('2026-04-05 02:30:00 NZDT');
    expect(formatLocalDateTime('2026-04-04T14:30:00Z')).toBe('2026-04-05 02:30:00 NZST');
  });

  test('returns null for something that is not a date', () => {
    expect(formatLocalDateTime('student')).toBeNull();
  });
});
