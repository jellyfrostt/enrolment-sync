import { useCallback, useState } from 'react';
import { getRemovals } from '../api/client.ts';
import { formatCount } from '../domain/summary.ts';
import { useApiResource } from '../hooks/useApiResource.ts';
import { ErrorMessage } from './ErrorMessage.tsx';
import { Pagination } from './Pagination.tsx';

const PAGE_SIZE = 50;

interface Props {
  importId: string;
  count: number;
}

/** Stored enrolments that are not in the file and will be deleted on apply. */
export function RemovalsPanel({ importId, count }: Props) {
  return (
    <section aria-labelledby="removals-heading" className="panel">
      <h3 id="removals-heading">Enrolments that will be removed ({formatCount(count)})</h3>
      {count === 0 ? (
        <p>Every stored enrolment appears in this file, so nothing will be removed.</p>
      ) : (
        <>
          <p>
            These enrolments are in the database but not in this file. The file is the source of
            truth, so applying the import deletes them. People records are kept.
          </p>
          <RemovalsTable importId={importId} />
        </>
      )}
    </section>
  );
}

function RemovalsTable({ importId }: { importId: string }) {
  const [offset, setOffset] = useState(0);
  const load = useCallback(
    (signal: AbortSignal) => getRemovals(importId, offset, PAGE_SIZE, signal),
    [importId, offset],
  );
  const removals = useApiResource(load);

  return (
    <>
      <div role="status" aria-live="polite" className="busy">
        {removals.loading ? 'Loading removals…' : ''}
      </div>
      {removals.error && <ErrorMessage error={removals.error} prefix="Could not load removals:" />}
      {removals.data && (
        <div className={removals.loading ? 'stale' : undefined}>
          <Pagination
            label="Removals"
            offset={offset}
            limit={PAGE_SIZE}
            total={removals.data.total}
            onOffsetChange={setOffset}
          />
          <div className="table-scroll">
            <table className="rows">
              <thead>
                <tr>
                  <th scope="col">Email</th>
                  <th scope="col">Course</th>
                  <th scope="col">Role</th>
                </tr>
              </thead>
              <tbody>
                {removals.data.rows.map((removal) => (
                  <tr key={`${removal.email}\u0000${removal.course_code}`}>
                    <td>{removal.email}</td>
                    <td>{removal.course_code}</td>
                    <td>{removal.role}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </>
  );
}
