import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { App } from './App.tsx';
import { fakeApi as fullFakeApi, makePreview, sampleRows, type FakeApiOptions } from './test/fakeApi.ts';
import { errorResponse } from './test/fetchMock.ts';

// A small file keeps these flow tests fast: 3 creates, 1 update, 2 conflicts, 2 skips.
const smallRows = () => sampleRows(3);
const fakeApi = (options: FakeApiOptions = {}) => fullFakeApi({ rows: smallRows(), ...options });

const csv = () => new File(['email,course_code\n'], 'enrolments.csv', { type: 'text/csv' });

async function uploadFile(file = csv()) {
  const user = userEvent.setup();
  render(<App />);
  await user.upload(screen.getByLabelText('Choose a CSV file'), file);
  return user;
}

describe('upload', () => {
  test('uploading a file shows the preview summary from the API', async () => {
    const api = fakeApi();
    await uploadFile();

    expect(await screen.findByRole('heading', { name: 'Preview of enrolments.csv' })).toBeInTheDocument();
    expect(
      screen.getByText(
        '3 will be created, 1 updated, 0 unchanged, 2 skipped, 2 in conflict; ' +
          '3 existing enrolments not in this file will be removed.',
      ),
    ).toBeInTheDocument();
    expect(screen.getByText(/8 data rows/)).toBeInTheDocument();
    expect(api.requestsTo('POST', '/api/imports')).toHaveLength(1);
  });

  test('shows a busy status while the server previews the file', async () => {
    let finish: (response: Response) => void = () => undefined;
    fakeApi({ upload: () => new Promise<Response>((resolve) => (finish = resolve)) });
    await uploadFile();

    expect(screen.getByRole('status')).toHaveTextContent('Checking enrolments.csv');
    expect(screen.getByLabelText('Choose a CSV file')).toBeDisabled();

    finish(errorResponse(500, 'internal', 'boom'));
    expect(await screen.findByRole('alert')).toBeInTheDocument();
  });

  test('shows the API error message when the preview fails', async () => {
    fakeApi({
      upload: () => errorResponse(422, 'missing_columns', 'Missing required column: source_updated_at'),
    });
    await uploadFile();

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'Could not preview this file: Missing required column: source_updated_at',
    );
    // Still on the upload step, ready for another file.
    expect(screen.getByLabelText('Choose a CSV file')).toBeEnabled();
  });

  test('refuses a dropped file that is not a CSV without calling the API', async () => {
    const api = fakeApi();
    // applyAccept: false mimics a drop, which bypasses the input's accept filter.
    const user = userEvent.setup({ applyAccept: false });
    render(<App />);
    await user.upload(screen.getByLabelText('Choose a CSV file'), new File(['x'], 'photo.png'));

    expect(screen.getByRole('alert')).toHaveTextContent('"photo.png" is not a .csv file.');
    expect(api.requests).toHaveLength(0);
  });
});

describe('apply', () => {
  test('asks for confirmation, sends the token, then shows the result', async () => {
    const api = fakeApi();
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    expect(api.requestsTo('POST', '/apply')).toHaveLength(0);

    const confirm = screen.getByRole('region', { name: 'Apply this import to the database?' });
    expect(confirm).toHaveTextContent('3 will be created, 1 updated');
    expect(confirm).toHaveTextContent('3 stored enrolments will be deleted.');
    expect(confirm).toHaveTextContent('4 rows will not be imported');

    await user.click(within(confirm).getByRole('button', { name: 'Yes, apply import' }));

    expect(await screen.findByRole('heading', { name: 'Import applied' })).toBeInTheDocument();
    const [applyRequest] = api.requestsTo('POST', '/apply');
    expect(applyRequest?.init?.body).toBe(JSON.stringify({ token: 'token-1' }));

    const counts = screen.getByRole('table', { name: 'What happened' });
    expect(within(counts).getByRole('row', { name: 'Create 3' })).toBeInTheDocument();
    expect(within(counts).getByRole('row', { name: 'Removed (not in file) 3' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Download rejects\.csv/ })).toHaveAttribute(
      'href',
      '/api/imports/imp-1/rejects.csv',
    );

    await user.click(screen.getByRole('button', { name: 'Import another file' }));
    expect(screen.getByLabelText('Choose a CSV file')).toBeInTheDocument();
  });

  test('cancelling the confirmation applies nothing', async () => {
    const api = fakeApi();
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Cancel' }));

    expect(screen.queryByRole('region', { name: /Apply this import/ })).not.toBeInTheDocument();
    expect(api.requestsTo('POST', '/apply')).toHaveLength(0);
  });

  test('says so when applying would change nothing', async () => {
    const rows = smallRows().map((row) => ({ ...row, action: 'unchanged' as const, changes: [] }));
    fakeApi({ rows, removals: [], previews: [makePreview(rows, { removals: 0 })] });
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    expect(screen.getByText(/Nothing in the database will change/)).toBeInTheDocument();
  });

  test('a 409 offers "Re-run preview", which uploads the same file again', async () => {
    const rows = smallRows();
    const first = makePreview(rows);
    const second = makePreview(rows, { id: 'imp-1', token: 'token-2', removals: 4 });
    let applies = 0;
    const api = fakeApi({
      rows,
      previews: [first, second],
      apply: () => {
        applies += 1;
        return applies === 1
          ? errorResponse(409, 'preview_outdated', 'The database changed since this preview.')
          : undefined;
      },
    });
    const file = csv();
    const user = await uploadFile(file);

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Yes, apply import' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('The database changed since this preview.');
    await user.click(screen.getByRole('button', { name: 'Re-run preview' }));

    await waitFor(() => {
      expect(api.requestsTo('POST', '/api/imports')).toHaveLength(2);
    });
    const reupload = api.requestsTo('POST', '/api/imports')[1]?.init?.body;
    expect((reupload as FormData).get('file')).toBe(file);
    expect(await screen.findByText(/4 existing enrolments not in this file will be removed/)).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();

    // The fresh preview's token is the one that is sent next time.
    await user.click(screen.getByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Yes, apply import' }));
    expect(await screen.findByRole('heading', { name: 'Import applied' })).toBeInTheDocument();
    expect(api.requestsTo('POST', '/apply')[1]?.init?.body).toBe(JSON.stringify({ token: 'token-2' }));
  });

  test('a 422 explains that no row is valid and does not offer a re-preview', async () => {
    fakeApi({ apply: () => errorResponse(422, 'no_valid_rows', 'The file has no valid rows.') });
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Yes, apply import' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('The file has no valid rows.');
    expect(screen.getByText(/No row in this file is valid/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Re-run preview' })).not.toBeInTheDocument();
  });
});

describe('navigation', () => {
  test('the browser Back button returns from the preview to the upload step', async () => {
    fakeApi();
    await uploadFile();
    expect(await screen.findByRole('heading', { name: 'Preview of enrolments.csv' })).toBeInTheDocument();
    expect(window.history.state).toEqual({ step: 'preview' });

    act(() => {
      window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
    });
    expect(screen.getByLabelText('Choose a CSV file')).toBeInTheDocument();
  });

  test('"Back to upload" and the Upload step both leave the preview', async () => {
    fakeApi();
    const user = await uploadFile();

    await user.click(await screen.findByRole('button', { name: 'Back to upload' }));
    expect(screen.getByLabelText('Choose a CSV file')).toBeInTheDocument();
    expect(window.history.state).toBeNull();

    await user.upload(screen.getByLabelText('Choose a CSV file'), csv());
    const progress = await screen.findByRole('list', { name: 'Progress' });
    await user.click(within(progress).getByRole('button', { name: 'Upload' }));
    expect(screen.getByLabelText('Choose a CSV file')).toBeInTheDocument();
  });

  test('section links jump to a section without changing the URL', async () => {
    fakeApi();
    const user = await uploadFile();
    const nav = await screen.findByRole('navigation', { name: 'Preview sections' });

    await user.click(within(nav).getByRole('link', { name: 'Apply' }));
    expect(screen.getByRole('heading', { name: 'Apply' })).toHaveFocus();
    expect(window.location.hash).toBe('');
  });

  test('after an apply, Back leads to the upload step, not to the applied preview', async () => {
    fakeApi();
    const user = await uploadFile();
    await user.click(await screen.findByRole('button', { name: 'Apply import…' }));
    await user.click(screen.getByRole('button', { name: 'Yes, apply import' }));
    await screen.findByRole('heading', { name: 'Import applied' });

    expect(window.history.state).toEqual({ step: 'result' });
    const progress = screen.getByRole('list', { name: 'Progress' });
    expect(within(progress).queryByRole('button')).not.toBeInTheDocument();
  });
});
