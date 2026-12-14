import { rejectsCsvUrl } from '../api/client.ts';
import { pluralize } from '../domain/summary.ts';

/** Download link for rows that need fixing. Hidden when nothing was rejected. */
export function RejectsLink({ importId, count }: { importId: string; count: number }) {
  if (count === 0) return null;
  return (
    <a className="button" href={rejectsCsvUrl(importId)} download="rejects.csv">
      Download rejects.csv ({pluralize(count, 'row', 'rows')} to fix)
    </a>
  );
}
