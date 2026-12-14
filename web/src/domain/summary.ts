import type { Action } from '../api/types.ts';

const numberFormat = new Intl.NumberFormat('en-NZ');

/** 200000 -> "200,000". */
export function formatCount(count: number): string {
  return numberFormat.format(count);
}

/** Number of rows that will not be imported and end up in rejects.csv. */
export function rejectedCount(actions: Record<Action, number>): number {
  return actions.skip + actions.conflict;
}

export function pluralize(count: number, singular: string, plural: string): string {
  return `${formatCount(count)} ${count === 1 ? singular : plural}`;
}

/**
 * One sentence that says what an import will do, e.g.
 * "32 will be created, 0 updated, 0 unchanged, 2 skipped, 2 in conflict;
 *  3 existing enrolments not in this file will be removed."
 * For a file the server will refuse to apply (`applyRefused`) it does not promise any removal.
 */
export function describePlan(actions: Record<Action, number>, removals: number, applyRefused = false): string {
  const n = (action: Action) => formatCount(actions[action]);
  const rows =
    `${n('create')} will be created, ${n('update')} updated, ${n('unchanged')} unchanged, ` +
    `${n('skip')} skipped, ${n('conflict')} in conflict`;
  return `${rows}; ${applyRefused ? describeRefusedRemovals(removals) : describeRemovals(removals)}.`;
}

function describeRemovals(removals: number): string {
  return removals === 0
    ? 'no existing enrolments will be removed'
    : `${pluralize(removals, 'existing enrolment', 'existing enrolments')} not in this file will be removed`;
}

function describeRefusedRemovals(removals: number): string {
  if (removals === 0) return 'this file cannot be applied';
  const missing = pluralize(removals, 'existing enrolment is', 'existing enrolments are');
  return `${missing} not in this file, but this file cannot be applied, so nothing will be removed`;
}

/** True when applying would not create, update or delete anything. */
export function changesNothing(actions: Record<Action, number>, removals: number): boolean {
  return actions.create === 0 && actions.update === 0 && removals === 0;
}
