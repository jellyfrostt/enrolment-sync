import { useCallback, useState } from 'react';
import { getRows } from '../api/client.ts';
import type { Action, ImportPreview, Reason } from '../api/types.ts';
import { useApiResource } from '../hooks/useApiResource.ts';
import { ErrorMessage } from './ErrorMessage.tsx';
import { FilterChips } from './FilterChips.tsx';
import { Pagination } from './Pagination.tsx';
import { RowsTable } from './RowsTable.tsx';
import { SearchForm } from './SearchForm.tsx';
import { Spinner } from './Spinner.tsx';

export const ROWS_PAGE_SIZE = 50;

interface Filters {
  action: Action | undefined;
  reason: Reason | undefined;
  q: string;
}

const NO_FILTERS: Filters = { action: undefined, reason: undefined, q: '' };

/** Filters, search and a paginated table of the preview rows. Filtering happens on the server. */
export function RowsBrowser({ preview }: { preview: ImportPreview }) {
  const [filters, setFilters] = useState<Filters>(NO_FILTERS);
  const [offset, setOffset] = useState(0);

  const loadRows = useCallback(
    (signal: AbortSignal) =>
      getRows(preview.id, { ...filters, offset, limit: ROWS_PAGE_SIZE }, signal),
    [preview.id, filters, offset],
  );
  const rows = useApiResource(loadRows);

  // Any change to the filters starts again at the first page.
  function updateFilters(change: Partial<Filters>) {
    setFilters({ ...filters, ...change });
    setOffset(0);
  }

  const filtered = filters.action !== undefined || filters.reason !== undefined || filters.q !== '';

  return (
    <section aria-labelledby="rows-heading" className="panel">
      <h3 id="rows-heading" tabIndex={-1}>Rows in the file</h3>
      <FilterChips
        counts={preview.counts}
        action={filters.action}
        reason={filters.reason}
        onActionChange={(action) => {
          updateFilters({ action });
        }}
        onReasonChange={(reason) => {
          updateFilters({ reason });
        }}
      />
      <div className="toolbar">
        <SearchForm
          value={filters.q}
          onSearch={(q) => {
            updateFilters({ q });
          }}
        />
        {filtered && (
          <button
            type="button"
            onClick={() => {
              updateFilters(NO_FILTERS);
            }}
          >
            Show all rows
          </button>
        )}
      </div>

      <div role="status" aria-live="polite" className="busy">
        {rows.loading && (
          <>
            <Spinner />
            Loading rows…
          </>
        )}
      </div>
      {rows.error && <ErrorMessage error={rows.error} prefix="Could not load rows:" />}
      {rows.data && (
        <div className={rows.loading ? 'stale' : undefined}>
          {rows.data.total === 0 ? (
            <p>{filtered ? 'No rows match these filters.' : 'This file has no data rows.'}</p>
          ) : (
            <>
              <Pagination
                label="Rows"
                offset={rows.data.offset}
                limit={ROWS_PAGE_SIZE}
                total={rows.data.total}
                onOffsetChange={setOffset}
              />
              <div className="table-scroll">
                <RowsTable rows={rows.data.rows} />
              </div>
            </>
          )}
        </div>
      )}
    </section>
  );
}
