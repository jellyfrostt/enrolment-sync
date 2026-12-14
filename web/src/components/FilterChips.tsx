import { ACTIONS, REASONS, type Action, type Counts, type Reason } from '../api/types.ts';
import { ACTION_TEXT, REASON_TEXT } from '../domain/labels.ts';
import { formatCount } from '../domain/summary.ts';

interface Props {
  counts: Counts;
  action: Action | undefined;
  reason: Reason | undefined;
  onActionChange: (action: Action | undefined) => void;
  onReasonChange: (reason: Reason | undefined) => void;
}

/**
 * Count chips per action and per reason. Each chip is a toggle button that filters the table;
 * pressing the active chip again clears that filter. One action and one reason can be combined.
 */
export function FilterChips({ counts, action, reason, onActionChange, onReasonChange }: Props) {
  // Reasons that never occur in this file are hidden to keep the list short.
  const reasons = REASONS.filter((r) => counts.reasons[r] > 0 || r === reason);

  return (
    <div className="filters">
      <div role="group" aria-labelledby="action-filter-label" className="chip-group">
        <span id="action-filter-label" className="chip-group-label">
          Action
        </span>
        {ACTIONS.map((a) => (
          <button
            key={a}
            type="button"
            className="chip"
            aria-pressed={action === a}
            disabled={counts.actions[a] === 0 && action !== a}
            title={ACTION_TEXT[a].explanation}
            onClick={() => {
              onActionChange(action === a ? undefined : a);
            }}
          >
            {ACTION_TEXT[a].label} <span className="chip-count">{formatCount(counts.actions[a])}</span>
          </button>
        ))}
      </div>

      <div role="group" aria-labelledby="reason-filter-label" className="chip-group">
        <span id="reason-filter-label" className="chip-group-label">
          Reason
        </span>
        {reasons.map((r) => (
          <button
            key={r}
            type="button"
            className="chip"
            aria-pressed={reason === r}
            title={REASON_TEXT[r].explanation}
            onClick={() => {
              onReasonChange(reason === r ? undefined : r);
            }}
          >
            {REASON_TEXT[r].label} <span className="chip-count">{formatCount(counts.reasons[r])}</span>
          </button>
        ))}
      </div>
    </div>
  );
}
