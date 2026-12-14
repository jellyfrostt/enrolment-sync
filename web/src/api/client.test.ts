import { errorResponse, jsonResponse, mockFetch } from '../test/fetchMock.ts';
import { ApiError, applyImport, createImport, getRemovals, getRows, rejectsCsvUrl } from './client.ts';

describe('API client error mapping', () => {
  test('maps an {error:{code,message}} body to ApiError with the HTTP status', async () => {
    mockFetch(() => errorResponse(409, 'preview_outdated', 'The database changed since this preview.'));

    const failure = applyImport('abc', 'tok').catch((error: unknown) => error);

    const error = await failure;
    expect(error).toBeInstanceOf(ApiError);
    expect(error).toMatchObject({
      status: 409,
      code: 'preview_outdated',
      message: 'The database changed since this preview.',
    });
  });

  test('falls back to a generic error when the body is not JSON', async () => {
    mockFetch(() => new Response('<html>Bad gateway</html>', { status: 502, statusText: 'Bad Gateway' }));

    await expect(getRemovals('abc', 0, 50)).rejects.toMatchObject({
      status: 502,
      code: 'http_502',
      message: 'The server returned an unexpected error (HTTP 502 Bad Gateway).',
    });
  });

  test('falls back to a generic error when the JSON has the wrong shape', async () => {
    mockFetch(() => jsonResponse({ message: 'nope' }, 500));

    await expect(getRemovals('abc', 0, 50)).rejects.toMatchObject({ status: 500, code: 'http_500' });
  });

  test('reports a successful response whose body is not JSON as an ApiError', async () => {
    // What `php -S` sent before the front controller handled fatal errors: 200, text/html.
    const page = '<br />\n<b>Fatal error</b>:  Maximum execution time of 30 seconds exceeded';
    mockFetch(() => new Response(page, { status: 200, headers: { 'Content-Type': 'text/html' } }));

    const failure = createImport(new File(['email\n'], 'big.csv')).catch((error: unknown) => error);

    const error = await failure;
    expect(error).toBeInstanceOf(ApiError);
    expect(error).toMatchObject({
      status: 200,
      code: 'invalid_response',
      message: 'The server sent a response that is not JSON (HTTP 200).',
    });
  });

  test('reports a network failure as status 0', async () => {
    mockFetch(() => Promise.reject(new TypeError('Failed to fetch')));

    await expect(getRemovals('abc', 0, 50)).rejects.toMatchObject({
      status: 0,
      code: 'network_error',
    });
  });

  test('lets an abort through unchanged so callers can ignore it', async () => {
    mockFetch(() => Promise.reject(new DOMException('aborted', 'AbortError')));

    await expect(getRemovals('abc', 0, 50)).rejects.toMatchObject({ name: 'AbortError' });
  });
});

describe('API client requests', () => {
  test('createImport posts the file as multipart field "file"', async () => {
    const { requests } = mockFetch(() => jsonResponse({ id: 'abc' }, 201));
    const file = new File(['email\n'], 'export.csv', { type: 'text/csv' });

    await createImport(file);

    const request = requests[0];
    expect(request?.method).toBe('POST');
    expect(request?.url.pathname).toBe('/api/imports');
    const body = request?.init?.body;
    expect(body).toBeInstanceOf(FormData);
    expect((body as FormData).get('file')).toBe(file);
  });

  test('getRows sends only the filters that are set, plus offset and limit', async () => {
    const { requests } = mockFetch(() => jsonResponse({ total: 0, offset: 50, limit: 50, rows: [] }));

    await getRows('a/b', { action: 'skip', q: 'cs101', offset: 50, limit: 50 });

    const url = requests[0]?.url;
    expect(url?.pathname).toBe('/api/imports/a%2Fb/rows');
    expect(Object.fromEntries(url?.searchParams ?? [])).toEqual({
      action: 'skip',
      q: 'cs101',
      offset: '50',
      limit: '50',
    });
  });

  test('applyImport posts the preview token as JSON', async () => {
    const { requests } = mockFetch(() => jsonResponse({ run_id: 1 }));

    await applyImport('abc', 'the-token');

    const request = requests[0];
    expect(request?.method).toBe('POST');
    expect(request?.url.pathname).toBe('/api/imports/abc/apply');
    expect(request?.init?.body).toBe(JSON.stringify({ token: 'the-token' }));
    expect(new Headers(request?.init?.headers).get('Content-Type')).toBe('application/json');
  });

  test('rejectsCsvUrl points at the rejects download', () => {
    expect(rejectsCsvUrl('abc')).toBe('/api/imports/abc/rejects.csv');
  });
});
