import type {
  Action,
  ApiErrorBody,
  ApplyResult,
  ImportPreview,
  Reason,
  RemovalsPage,
  RowsPage,
} from './types.ts';

/** A failed API call: the server's error code and message plus the HTTP status (0 = no response). */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;

  constructor(status: number, code: string, message: string) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
  }
}

export interface RowsQuery {
  action?: Action | undefined;
  reason?: Reason | undefined;
  q?: string | undefined;
  offset: number;
  limit: number;
}

const BASE = '/api/imports';

function importUrl(importId: string, suffix = ''): string {
  return `${BASE}/${encodeURIComponent(importId)}${suffix}`;
}

/** Upload a CSV and get its preview. Nothing is written to the database. */
export function createImport(file: File, signal?: AbortSignal): Promise<ImportPreview> {
  const body = new FormData();
  body.append('file', file);
  return request<ImportPreview>(BASE, { method: 'POST', body, signal: signal ?? null });
}

/** One page of preview rows, optionally filtered by action, reason and a search text. */
export function getRows(importId: string, query: RowsQuery, signal?: AbortSignal): Promise<RowsPage> {
  const params = new URLSearchParams();
  if (query.action) params.set('action', query.action);
  if (query.reason) params.set('reason', query.reason);
  if (query.q) params.set('q', query.q);
  params.set('offset', String(query.offset));
  params.set('limit', String(query.limit));
  return request<RowsPage>(`${importUrl(importId, '/rows')}?${params.toString()}`, { signal: signal ?? null });
}

/** One page of stored enrolments that the import would delete. */
export function getRemovals(
  importId: string,
  offset: number,
  limit: number,
  signal?: AbortSignal,
): Promise<RemovalsPage> {
  const params = new URLSearchParams({ offset: String(offset), limit: String(limit) });
  return request<RemovalsPage>(`${importUrl(importId, '/removals')}?${params.toString()}`, {
    signal: signal ?? null,
  });
}

/** Apply a previewed import. The token proves the preview was seen and is still current. */
export function applyImport(importId: string, token: string): Promise<ApplyResult> {
  return request<ApplyResult>(importUrl(importId, '/apply'), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token }),
  });
}

/** Plain URL for the rejects.csv download (used as a link href, not fetched). */
export function rejectsCsvUrl(importId: string): string {
  return importUrl(importId, '/rejects.csv');
}

async function request<T>(url: string, init: RequestInit): Promise<T> {
  const headers = new Headers(init.headers);
  headers.set('Accept', 'application/json');
  let response: Response;
  try {
    response = await fetch(url, { ...init, headers });
  } catch (error) {
    // An abort is the caller's own decision, not a failure to report.
    if (error instanceof DOMException && error.name === 'AbortError') throw error;
    throw new ApiError(0, 'network_error', 'Could not reach the server. Check that the API is running.');
  }

  if (!response.ok) {
    throw await toApiError(response);
  }
  // A body that is not JSON at all (say, a PHP error page or a proxy's HTML) is a server fault to
  // report, not a SyntaxError. JSON is trusted to match the contract in docs/ARCHITECTURE.md section 9.
  const body = parseJson(await response.text());
  if (body === undefined) {
    throw new ApiError(
      response.status,
      'invalid_response',
      `The server sent a response that is not JSON (HTTP ${response.status}).`,
    );
  }
  return body as T;
}

/** Map a non-2xx response to an ApiError, using the `{error:{code,message}}` body when present. */
export async function toApiError(response: Response): Promise<ApiError> {
  const text = await response.text().catch(() => '');
  const body = parseJson(text);
  if (isApiErrorBody(body)) {
    return new ApiError(response.status, body.error.code, body.error.message);
  }
  const statusText = response.statusText ? ` ${response.statusText}` : '';
  return new ApiError(
    response.status,
    `http_${response.status}`,
    `The server returned an unexpected error (HTTP ${response.status}${statusText}).`,
  );
}

function parseJson(text: string): unknown {
  try {
    return JSON.parse(text) as unknown;
  } catch {
    return undefined;
  }
}

function isApiErrorBody(value: unknown): value is ApiErrorBody {
  if (typeof value !== 'object' || value === null || !('error' in value)) return false;
  const error: unknown = value.error;
  return (
    typeof error === 'object' &&
    error !== null &&
    'code' in error &&
    typeof error.code === 'string' &&
    'message' in error &&
    typeof error.message === 'string'
  );
}
