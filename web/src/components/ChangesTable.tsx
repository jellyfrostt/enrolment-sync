import type { Action, Change } from '../api/types.ts';
import { Timestamp } from './Timestamp.tsx';

/** Fields whose values are UTC timestamps; they are shown in Auckland time. */
const TIMESTAMP_FIELDS = new Set(['starts_at', 'ends_at', 'source_updated_at', 'person_source_updated_at']);

const FIELD_LABELS: Record<string, string> = {
  email: 'Email',
  first_name: 'First name',
  last_name: 'Last name',
  course_code: 'Course',
  role: 'Role',
  starts_at: 'Starts',
  ends_at: 'Ends',
  status: 'Status',
  source_updated_at: 'Source updated',
  // The person's own watermark: it moves when this row's names are written (ARCHITECTURE §4).
  person_source_updated_at: 'Source updated (names)',
};

interface Props {
  line: number;
  action: Action;
  changes: Change[];
}

/** Field-level "from -> to" for one row. For a create every value is new. */
export function ChangesTable({ line, action, changes }: Props) {
  return (
    <table className="changes">
      <caption>
        {action === 'create' ? 'Values to be created' : 'Changes'} for line {line}
      </caption>
      <thead>
        <tr>
          <th scope="col">Field</th>
          <th scope="col">Stored now</th>
          <th scope="col" aria-hidden="true"></th>
          <th scope="col">After import</th>
        </tr>
      </thead>
      <tbody>
        {changes.map((change) => (
          <tr key={change.field}>
            <th scope="row">{FIELD_LABELS[change.field] ?? change.field}</th>
            <td className="from">
              {action === 'create' ? <span className="new">new</span> : <Value field={change.field} value={change.from} />}
            </td>
            <td aria-hidden="true">→</td>
            <td className="to">
              <Value field={change.field} value={change.to} />
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}

function Value({ field, value }: { field: string; value: string | null }) {
  if (value === null) return <span className="empty">(empty)</span>;
  if (TIMESTAMP_FIELDS.has(field)) return <Timestamp value={value} />;
  return <>{value}</>;
}
