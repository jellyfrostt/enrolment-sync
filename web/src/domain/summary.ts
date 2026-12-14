import type { Action } from '../api/types.ts';

/** Number of rows that will not be imported and end up in rejects.csv. */
export function rejectedCount(actions: Record<Action, number>): number {
  return actions.skip + actions.conflict;
}

export function pluralize(count: number, singular: string, plural: string): string {
  return `${count} ${count === 1 ? singular : plural}`;
}

/**
 * One sentence that says what an import will do, e.g.
 * "32 will be created, 0 updated, 0 unchanged, 2 skipped, 2 in conflict;
 *  3 existing enrolments not in this file will be removed."
 */
export function describePlan(actions: Record<Action, number>, removals: number): string {
  const rows =
    `${actions.create} will be created, ${actions.update} updated, ${actions.unchanged} unchanged, ` +
    `${actions.skip} skipped, ${actions.conflict} in conflict`;
  const removed =
    removals === 0
      ? 'no existing enrolments will be removed'
      : `${pluralize(removals, 'existing enrolment', 'existing enrolments')} not in this file will be removed`;
  return `${rows}; ${removed}.`;
}

/** True when applying would not create, update or delete anything. */
export function changesNothing(actions: Record<Action, number>, removals: number): boolean {
  return actions.create === 0 && actions.update === 0 && removals === 0;
}
