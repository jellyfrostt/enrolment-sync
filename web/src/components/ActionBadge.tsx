import type { Action } from '../api/types.ts';
import { ACTION_TEXT } from '../domain/labels.ts';

/** Coloured badge that always carries the action as text, so colour is never the only signal. */
export function ActionBadge({ action }: { action: Action }) {
  return (
    <span className={`badge badge-${action}`} title={ACTION_TEXT[action].explanation}>
      {ACTION_TEXT[action].label}
    </span>
  );
}
