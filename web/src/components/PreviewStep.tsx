import type { MouseEvent, ReactNode } from 'react';
import type { ApplyResult, ImportPreview } from '../api/types.ts';
import { describePlan, formatCount, rejectedCount } from '../domain/summary.ts';
import { ApplyPanel } from './ApplyPanel.tsx';
import { RejectsLink } from './RejectsLink.tsx';
import { RemovalsPanel } from './RemovalsPanel.tsx';
import { RowsBrowser } from './RowsBrowser.tsx';
import { StepHeading } from './StepHeading.tsx';
import { Timestamp } from './Timestamp.tsx';

interface Props {
  file: File;
  preview: ImportPreview;
  onApplied: (result: ApplyResult) => void;
  onPreviewed: (file: File, preview: ImportPreview) => void;
  onStartOver: () => void;
}

/** Step 2: what the import will do and why, before anything is written. */
export function PreviewStep({ file, preview, onApplied, onPreviewed, onStartOver }: Props) {
  return (
    <section aria-labelledby="preview-heading">
      <StepHeading id="preview-heading">Preview of {preview.file_name}</StepHeading>
      <p className="meta">
        {formatCount(preview.total_rows)} data rows · previewed <Timestamp value={preview.created_at} /> ·
        nothing has been written yet
      </p>
      <p className="plan-summary">
        {describePlan(preview.counts.actions, preview.removals, preview.apply_refusal !== null)}
      </p>
      {preview.apply_refusal && (
        <div className="notice warning" role="status" aria-labelledby="apply-refusal-heading">
          <strong id="apply-refusal-heading">This file cannot be applied</strong>
          <p>{preview.apply_refusal.message}</p>
        </div>
      )}
      {preview.windows1252_rows > 0 && (
        <p className="notice" role="status">
          {preview.windows1252_rows === 1
            ? '1 row was not valid UTF-8 and was read as Windows-1252.'
            : `${formatCount(preview.windows1252_rows)} rows were not valid UTF-8 and were read as Windows-1252.`}{' '}
          Check that accented names look right before applying.
        </p>
      )}
      {preview.future_timestamp_rows > 0 && (
        <p className="notice" role="status">
          {preview.future_timestamp_rows === 1
            ? '1 row has a source_updated_at further in the future than the allowed clock skew.'
            : `${formatCount(preview.future_timestamp_rows)} rows have a source_updated_at further in the future than the allowed clock skew.`}{' '}
          They are imported as usual, but a later correction with an earlier timestamp would be
          skipped as stale. Their messages in the rows below say which rows they are.
        </p>
      )}
      <nav className="section-nav" aria-label="Preview sections">
        <button type="button" onClick={onStartOver}>
          <span aria-hidden="true">← </span>Back to upload
        </button>
        <ul>
          <li>
            <SectionLink target="rows-heading">Rows ({formatCount(preview.total_rows)})</SectionLink>
          </li>
          <li>
            <SectionLink target="removals-heading">Removals ({formatCount(preview.removals)})</SectionLink>
          </li>
          <li>
            <SectionLink target="apply-heading">Apply</SectionLink>
          </li>
        </ul>
      </nav>
      <div className="actions">
        <RejectsLink importId={preview.id} count={rejectedCount(preview.counts.actions)} />
      </div>

      <RowsBrowser preview={preview} />
      <RemovalsPanel importId={preview.id} count={preview.removals} applyRefused={preview.apply_refusal !== null} />
      <ApplyPanel file={file} preview={preview} onApplied={onApplied} onPreviewed={onPreviewed} />
    </section>
  );
}

/**
 * Jumps to a section of this page. It scrolls and focuses the section's heading instead of
 * changing the URL hash, so the browser's Back button still means "back to upload".
 */
function SectionLink({ target, children }: { target: string; children: ReactNode }) {
  function jump(event: MouseEvent<HTMLAnchorElement>) {
    event.preventDefault();
    const heading = document.getElementById(target);
    if (!heading) return;
    // Smooth or instant follows the stylesheet's scroll-behavior, which respects reduced motion.
    heading.scrollIntoView({ block: 'start' });
    heading.focus({ preventScroll: true });
  }
  return (
    <a href={`#${target}`} onClick={jump}>
      {children}
    </a>
  );
}
