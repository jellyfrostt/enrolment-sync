import {
  ACTIONS,
  REASONS,
  type Action,
  type ApplyResult,
  type Counts,
  type ImportPreview,
  type PreviewRow,
  type Reason,
  type Removal,
} from '../api/types.ts';
import { errorResponse, jsonResponse, mockFetch, type RecordedRequest } from './fetchMock.ts';

export const IMPORT_ID = 'imp-1';

function createRow(line: number): PreviewRow {
  return {
    line,
    physical_line: line + 1,
    action: 'create',
    reason: 'ok',
    message: null,
    email: `user${line}@example.com`,
    course_code: 'CS101',
    role: 'student',
    changes: [
      { field: 'email', from: null, to: `user${line}@example.com` },
      { field: 'starts_at', from: null, to: '2026-03-10T20:00:00Z' },
    ],
  };
}

/**
 * `creates` create rows, then one update, two role conflicts and two skips.
 * The default (52) gives 57 rows: more than one page of 50.
 */
export function sampleRows(creates = 52): PreviewRow[] {
  const rows = Array.from({ length: creates }, (_, i) => createRow(i + 1));
  const line = (n: number) => creates + n;
  rows.push(
    {
      line: line(1),
      physical_line: line(1) + 1,
      action: 'skip',
      reason: 'invalid_email',
      message: 'email "not-an-email" is not a valid address',
      email: 'not-an-email',
      course_code: 'CS101',
      role: 'student',
      changes: [],
    },
    {
      line: line(2),
      physical_line: line(2) + 1,
      action: 'conflict',
      reason: 'role_conflict_in_file',
      message: 'roles in file for this person and course: student, teacher',
      email: 'kim@example.com',
      course_code: 'BIO150',
      role: 'student',
      changes: [],
    },
    {
      line: line(3),
      physical_line: line(3) + 2,
      action: 'conflict',
      reason: 'role_conflict_in_file',
      message: 'roles in file for this person and course: student, teacher',
      email: 'kim@example.com',
      course_code: 'BIO150',
      role: 'teacher',
      changes: [],
    },
    {
      line: line(4),
      physical_line: line(4) + 2,
      action: 'update',
      reason: 'ok',
      message: null,
      email: 'ana@example.com',
      course_code: 'ENG120',
      role: 'teacher',
      changes: [
        { field: 'status', from: 'active', to: 'suspended' },
        { field: 'source_updated_at', from: '2026-02-10T19:00:00Z', to: '2026-07-01T00:00:00Z' },
      ],
    },
    {
      line: line(5),
      physical_line: line(5) + 2,
      action: 'skip',
      reason: 'duplicate_in_file',
      message: 'same as line 1',
      email: 'user1@example.com',
      course_code: 'CS101',
      role: 'student',
      changes: [],
    },
  );
  return rows;
}

export function countsOf(rows: PreviewRow[]): Counts {
  const actions = Object.fromEntries(ACTIONS.map((a) => [a, 0])) as Record<Action, number>;
  const reasons = Object.fromEntries(REASONS.map((r) => [r, 0])) as Record<Reason, number>;
  for (const row of rows) {
    actions[row.action] += 1;
    reasons[row.reason] += 1;
  }
  return { actions, reasons };
}

export const sampleRemovals: Removal[] = [
  { email: 'old1@example.com', course_code: 'HIS100', role: 'student' },
  { email: 'old2@example.com', course_code: 'HIS100', role: 'teacher' },
  { email: 'old3@example.com', course_code: 'ART200', role: 'assistant' },
];

export function makePreview(rows: PreviewRow[], over: Partial<ImportPreview> = {}): ImportPreview {
  return {
    id: IMPORT_ID,
    file_name: 'enrolments.csv',
    file_sha256: 'abc123',
    created_at: '2026-12-14T01:00:00Z',
    total_rows: rows.length,
    counts: countsOf(rows),
    removals: sampleRemovals.length,
    windows1252_rows: 0,
    future_timestamp_rows: 0,
    apply_refusal: null,
    token: 'token-1',
    token_expires_at: '2026-12-14T01:30:00Z',
    status: 'previewed',
    result: null,
    ...over,
  };
}

export function makeApplyResult(preview: ImportPreview): ApplyResult {
  return {
    run_id: 7,
    applied_at: '2026-12-14T01:05:00Z',
    total_rows: preview.total_rows,
    counts: preview.counts,
    removed: preview.removals,
  };
}

export interface FakeApiOptions {
  rows?: PreviewRow[];
  /** Previews returned by successive uploads (the last one repeats). */
  previews?: ImportPreview[];
  removals?: Removal[];
  upload?: (request: RecordedRequest) => Response | Promise<Response> | undefined;
  apply?: (request: RecordedRequest) => Response | Promise<Response> | undefined;
}

/**
 * A fake of the section 9 API backed by in-memory rows. It filters and paginates the way the
 * contract describes, so tests can check what the UI asks for and what it then shows.
 */
export function fakeApi(options: FakeApiOptions = {}) {
  const rows = options.rows ?? sampleRows();
  const removals = options.removals ?? sampleRemovals;
  const previews = options.previews ?? [makePreview(rows, { removals: removals.length })];
  let uploads = 0;

  const mock = mockFetch(async (request) => {
    const { method, url } = request;
    const path = url.pathname;
    const params = url.searchParams;
    const offset = Number(params.get('offset') ?? 0);
    const limit = Number(params.get('limit') ?? 50);

    if (method === 'POST' && path === '/api/imports') {
      const custom = await options.upload?.(request);
      if (custom) return custom;
      const preview = previews[Math.min(uploads, previews.length - 1)];
      uploads += 1;
      return jsonResponse(preview, 201);
    }
    if (method === 'GET' && path === `/api/imports/${IMPORT_ID}/rows`) {
      const action = params.get('action');
      const reason = params.get('reason');
      const q = params.get('q')?.toLowerCase();
      const matching = rows.filter(
        (row) =>
          (!action || row.action === action) &&
          (!reason || row.reason === reason) &&
          (!q || `${row.email ?? ''} ${row.course_code ?? ''}`.toLowerCase().includes(q)),
      );
      return jsonResponse({ total: matching.length, offset, limit, rows: matching.slice(offset, offset + limit) });
    }
    if (method === 'GET' && path === `/api/imports/${IMPORT_ID}/removals`) {
      return jsonResponse({ total: removals.length, rows: removals.slice(offset, offset + limit) });
    }
    if (method === 'POST' && path === `/api/imports/${IMPORT_ID}/apply`) {
      const custom = await options.apply?.(request);
      if (custom) return custom;
      const preview = previews[Math.min(uploads, previews.length) - 1] ?? previews[0];
      if (!preview) throw new Error('fakeApi needs at least one preview');
      return jsonResponse(makeApplyResult(preview));
    }
    return errorResponse(404, 'not_found', `No fake route for ${method} ${path}`);
  });

  /** Requests to one endpoint, e.g. requestsTo('GET', '/rows'). */
  function requestsTo(method: string, suffix: string): RecordedRequest[] {
    return mock.requests.filter((r) => r.method === method && r.url.pathname.endsWith(suffix));
  }

  return { ...mock, requestsTo };
}
