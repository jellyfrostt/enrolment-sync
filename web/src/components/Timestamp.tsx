import { formatLocalDateTime } from '../domain/time.ts';

/** A UTC timestamp shown in Auckland time; the original UTC value is in the tooltip. */
export function Timestamp({ value }: { value: string }) {
  const local = formatLocalDateTime(value);
  if (local === null) return <>{value}</>;
  return (
    <time dateTime={value} title={`UTC: ${value}`}>
      {local}
    </time>
  );
}
