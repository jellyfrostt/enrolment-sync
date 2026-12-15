import { ACTIONS, type ApplyResult } from '../api/types.ts';
import { ACTION_TEXT } from '../domain/labels.ts';
import { formatCount, rejectedCount } from '../domain/summary.ts';
import { RejectsLink } from './RejectsLink.tsx';
import { StepHeading } from './StepHeading.tsx';
import { Timestamp } from './Timestamp.tsx';

interface Props {
  importId: string;
  fileName: string;
  result: ApplyResult;
  onImportAnother: () => void;
}

/** Step 3: what the apply actually did. */
export function ResultStep({ importId, fileName, result, onImportAnother }: Props) {
  return (
    <section aria-labelledby="result-heading">
      <StepHeading id="result-heading">Import applied</StepHeading>
      <p role="status" className="notice success">
        {fileName} was applied at <Timestamp value={result.applied_at} /> (run #{result.run_id},{' '}
        {formatCount(result.total_rows)} data rows).
      </p>

      <table className="result-counts">
        <caption>What happened</caption>
        <thead>
          <tr>
            <th scope="col">Outcome</th>
            <th scope="col">Count</th>
          </tr>
        </thead>
        <tbody>
          {ACTIONS.map((action) => (
            <tr key={action}>
              <th scope="row">{ACTION_TEXT[action].label}</th>
              <td>{formatCount(result.counts.actions[action])}</td>
            </tr>
          ))}
          <tr>
            <th scope="row">Removed (not in file)</th>
            <td>{formatCount(result.removed)}</td>
          </tr>
        </tbody>
      </table>

      <div className="actions">
        <RejectsLink importId={importId} count={rejectedCount(result.counts.actions)} />
        <button type="button" className="primary" onClick={onImportAnother}>
          Import another file
        </button>
      </div>
    </section>
  );
}
