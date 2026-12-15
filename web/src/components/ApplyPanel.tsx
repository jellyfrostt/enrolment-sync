import { useEffect, useRef, useState } from 'react';
import { ApiError, applyImport, createImport } from '../api/client.ts';
import type { ApplyResult, ImportPreview } from '../api/types.ts';
import { changesNothing, describePlan, pluralize, rejectedCount } from '../domain/summary.ts';
import { toError } from '../hooks/useApiResource.ts';
import { ErrorMessage } from './ErrorMessage.tsx';
import { Spinner } from './Spinner.tsx';

interface Props {
  file: File;
  preview: ImportPreview;
  onApplied: (result: ApplyResult) => void;
  /** Called with a fresh preview of the same file after "Re-run preview". */
  onPreviewed: (file: File, preview: ImportPreview) => void;
}

type Busy = 'applying' | 'repreviewing' | null;

/**
 * Apply with an in-page confirmation that restates what will happen.
 * 409 (another import running, or the database changed since the preview) offers a new preview.
 */
export function ApplyPanel({ file, preview, onApplied, onPreviewed }: Props) {
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState<Busy>(null);
  const [error, setError] = useState<Error | null>(null);

  async function apply() {
    setBusy('applying');
    setError(null);
    try {
      onApplied(await applyImport(preview.id, preview.token));
    } catch (caught) {
      setError(toError(caught));
      setBusy(null);
    }
  }

  async function repreview() {
    setBusy('repreviewing');
    setError(null);
    try {
      onPreviewed(file, await createImport(file));
    } catch (caught) {
      setError(toError(caught));
      setBusy(null);
    }
  }

  const { actions } = preview.counts;
  const rejected = rejectedCount(actions);
  const status = error instanceof ApiError ? error.status : undefined;

  if (preview.apply_refusal) {
    // The server would answer 422 no_valid_rows; say so now instead of after a confirmation.
    return (
      <section aria-labelledby="apply-heading" className="panel apply">
        <h3 id="apply-heading" tabIndex={-1}>Apply</h3>
        <button type="button" className="primary" disabled aria-describedby="apply-refused">
          Apply import…
        </button>
        <p id="apply-refused" className="notice">
          This file cannot be applied: {preview.apply_refusal.message} Fix the file and upload it again.
        </p>
      </section>
    );
  }

  return (
    <section aria-labelledby="apply-heading" className="panel apply">
      <h3 id="apply-heading" tabIndex={-1}>Apply</h3>
      {!confirming ? (
        <button
          type="button"
          className="primary"
          onClick={() => {
            setConfirming(true);
          }}
        >
          Apply import…
        </button>
      ) : (
        <Confirmation
          summary={describePlan(actions, preview.removals)}
          nothingChanges={changesNothing(actions, preview.removals)}
          removals={preview.removals}
          rejected={rejected}
          disabled={busy !== null}
          onConfirm={() => void apply()}
          onCancel={() => {
            setConfirming(false);
            setError(null);
          }}
        />
      )}

      <div role="status" aria-live="polite" className="busy">
        {busy === 'applying' && (
          <>
            <Spinner />
            Applying the import…
          </>
        )}
        {busy === 'repreviewing' && (
          <>
            <Spinner />
            Previewing {file.name} again…
          </>
        )}
      </div>

      {error && <ErrorMessage error={error} prefix="The import was not applied:" />}
      {status === 409 && (
        <div className="notice">
          <p>
            Another import may be running, or the database changed after this preview was made. Run
            the preview again to see the current plan, then apply it.
          </p>
          <button type="button" disabled={busy !== null} onClick={() => void repreview()}>
            Re-run preview
          </button>
        </div>
      )}
      {status === 422 && (
        <p className="notice">
          No row in this file is valid, so nothing was applied (an import never deletes everything
          because of a broken export). Fix the file and upload it again.
        </p>
      )}
    </section>
  );
}

interface ConfirmationProps {
  summary: string;
  nothingChanges: boolean;
  removals: number;
  rejected: number;
  disabled: boolean;
  onConfirm: () => void;
  onCancel: () => void;
}

function Confirmation(props: ConfirmationProps) {
  const headingRef = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    headingRef.current?.focus();
  }, []);

  return (
    <div className="confirm" role="region" aria-labelledby="confirm-heading">
      <h4 id="confirm-heading" ref={headingRef} tabIndex={-1}>
        Apply this import to the database?
      </h4>
      <p className="plan-summary">{props.summary}</p>
      {props.nothingChanges && <p>Nothing in the database will change; only an audit record is written.</p>}
      {props.removals > 0 && (
        <p className="warning">
          {pluralize(props.removals, 'stored enrolment', 'stored enrolments')} will be deleted.
        </p>
      )}
      {props.rejected > 0 && (
        <p>
          {pluralize(props.rejected, 'row', 'rows')} will not be imported; download rejects.csv to
          fix them.
        </p>
      )}
      <div className="actions">
        <button type="button" className="primary" disabled={props.disabled} onClick={props.onConfirm}>
          Yes, apply import
        </button>
        <button type="button" disabled={props.disabled} onClick={props.onCancel}>
          Cancel
        </button>
      </div>
    </div>
  );
}
