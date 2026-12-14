import type { Action } from '../api/types.ts';
import { changesNothing, describePlan, rejectedCount } from './summary.ts';

const actions = (over: Partial<Record<Action, number>> = {}): Record<Action, number> => ({
  create: 0,
  update: 0,
  unchanged: 0,
  skip: 0,
  conflict: 0,
  ...over,
});

test('describePlan states every action count and the removals', () => {
  expect(describePlan(actions({ create: 32, skip: 2, conflict: 2 }), 3)).toBe(
    '32 will be created, 0 updated, 0 unchanged, 2 skipped, 2 in conflict; ' +
      '3 existing enrolments not in this file will be removed.',
  );
});

test('describePlan uses the singular for one removal and says so when there are none', () => {
  expect(describePlan(actions(), 1)).toContain('1 existing enrolment not in this file will be removed.');
  expect(describePlan(actions(), 0)).toContain('no existing enrolments will be removed.');
});

test('describePlan does not promise removals for a file that cannot be applied', () => {
  expect(describePlan(actions({ skip: 2 }), 3, true)).toBe(
    '0 will be created, 0 updated, 0 unchanged, 2 skipped, 0 in conflict; ' +
      '3 existing enrolments are not in this file, but this file cannot be applied, so nothing will be removed.',
  );
  expect(describePlan(actions({ skip: 2 }), 0, true)).toMatch(/; this file cannot be applied\.$/);
});

test('rejectedCount adds skipped and conflicting rows', () => {
  expect(rejectedCount(actions({ skip: 2, conflict: 3, create: 9 }))).toBe(5);
});

test('changesNothing is true only without creates, updates and removals', () => {
  expect(changesNothing(actions({ unchanged: 5, skip: 1 }), 0)).toBe(true);
  expect(changesNothing(actions({ update: 1 }), 0)).toBe(false);
  expect(changesNothing(actions(), 1)).toBe(false);
});

test('describePlan groups thousands so large files stay readable', () => {
  expect(describePlan(actions({ create: 200000 }), 12000)).toMatch(
    /^200,000 will be created, .*; 12,000 existing enrolments not in this file will be removed\.$/,
  );
});
