import { useState } from 'react';
import type { PreviewRow } from '../api/types.ts';
import { REASON_TEXT } from '../domain/labels.ts';
import { ActionBadge } from './ActionBadge.tsx';
import { ChangesTable } from './ChangesTable.tsx';

const COLUMN_COUNT = 8;

/** One page of classified rows. Rows with field changes can be expanded. */
export function RowsTable({ rows }: { rows: PreviewRow[] }) {
  return (
    <table className="rows">
      <thead>
        <tr>
          <th scope="col">Line</th>
          <th scope="col">Action</th>
          <th scope="col">Reason</th>
          <th scope="col">Email</th>
          <th scope="col">Course</th>
          <th scope="col">Role</th>
          <th scope="col">Message</th>
          <th scope="col">Details</th>
        </tr>
      </thead>
      <tbody>
        {rows.map((row) => (
          <RowItem key={row.line} row={row} />
        ))}
      </tbody>
    </table>
  );
}

function RowItem({ row }: { row: PreviewRow }) {
  const [expanded, setExpanded] = useState(false);
  const detailsId = `row-${row.line}-changes`;
  const hasChanges = row.changes.length > 0;

  return (
    <>
      <tr className={`row-${row.action}`}>
        <td>
          {row.line}
          <span className="physical-line" title="Line in the file, counting the header">
            file line {row.physical_line}
          </span>
        </td>
        <td>
          <ActionBadge action={row.action} />
        </td>
        <td>
          <span className="reason-code">{REASON_TEXT[row.reason].label}</span>
          {row.reason !== 'ok' && <span className="reason-text">{REASON_TEXT[row.reason].explanation}</span>}
        </td>
        <td className="mono">{row.email}</td>
        <td className="mono">{row.course_code}</td>
        <td>{row.role}</td>
        <td>{row.message}</td>
        <td>
          {hasChanges && (
            <button
              type="button"
              className="link-button"
              aria-expanded={expanded}
              aria-controls={detailsId}
              onClick={() => {
                setExpanded(!expanded);
              }}
            >
              {expanded ? 'Hide' : 'Show'} {row.action === 'create' ? 'values' : 'changes'}{' '}
              <span className="visually-hidden">for line {row.line}</span>
            </button>
          )}
        </td>
      </tr>
      {hasChanges && expanded && (
        <tr id={detailsId} className="changes-row">
          <td colSpan={COLUMN_COUNT}>
            <ChangesTable line={row.line} action={row.action} changes={row.changes} />
          </td>
        </tr>
      )}
    </>
  );
}
