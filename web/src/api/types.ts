// Types for the HTTP API, copied from docs/ARCHITECTURE.md section 9.
// Keep this file in step with that contract; the UI relies on nothing else.

export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const;
export type Action = (typeof ACTIONS)[number];

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const;
export type Reason = (typeof REASONS)[number];

export interface Counts {
  actions: Record<Action, number>;
  reasons: Record<Reason, number>;
}

export interface ApplyResult {
  run_id: number;
  applied_at: string;
  total_rows: number;
  counts: Counts;
  removed: number;
}

export interface ImportPreview {
  id: string;
  file_name: string;
  file_sha256: string;
  created_at: string;
  total_rows: number;
  counts: Counts;
  removals: number;
  /** Rows that were not valid UTF-8 and were read as Windows-1252. */
  windows1252_rows: number;
  /** Rows imported with a warning: source_updated_at is further in the future than MAX_FUTURE_SKEW. */
  future_timestamp_rows: number;
  /** Null when the file can be applied; otherwise the error apply will refuse it with (no_valid_rows). */
  apply_refusal: ApiErrorBody['error'] | null;
  token: string;
  token_expires_at: string;
  status: 'previewed' | 'applied';
  result: ApplyResult | null;
}

export interface Change {
  field: string;
  from: string | null;
  to: string | null;
}

export interface PreviewRow {
  line: number;
  physical_line: number;
  action: Action;
  reason: Reason;
  message: string | null;
  email: string | null;
  course_code: string | null;
  role: string | null;
  /** For create: every field, with from = null. For update: the fields that change. */
  changes: Change[];
}

export interface RowsPage {
  total: number;
  offset: number;
  limit: number;
  rows: PreviewRow[];
}

export interface Removal {
  email: string;
  course_code: string;
  role: string;
}

export interface RemovalsPage {
  total: number;
  rows: Removal[];
}

/** Body of every non-2xx response. */
export interface ApiErrorBody {
  error: { code: string; message: string };
}
