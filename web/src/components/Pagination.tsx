import { formatCount } from '../domain/summary.ts';

interface Props {
  /** Used in button labels so two paginators on one page stay distinguishable. */
  label: string;
  offset: number;
  limit: number;
  total: number;
  onOffsetChange: (offset: number) => void;
}

/** "Rows 1-50 of N" with Previous / Next buttons for server-side pages. */
export function Pagination({ label, offset, limit, total, onOffsetChange }: Props) {
  if (total === 0) return null;
  const first = offset + 1;
  const last = Math.min(offset + limit, total);

  return (
    <nav className="pagination" aria-label={`${label} pages`}>
      <button
        type="button"
        disabled={offset === 0}
        onClick={() => {
          onOffsetChange(Math.max(0, offset - limit));
        }}
      >
        Previous
      </button>
      <span>
        {label} {formatCount(first)}–{formatCount(last)} of {formatCount(total)}
      </span>
      <button
        type="button"
        disabled={last >= total}
        onClick={() => {
          onOffsetChange(offset + limit);
        }}
      >
        Next
      </button>
    </nav>
  );
}
