import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ImportPreview } from '../api/types.ts';
import { fakeApi, makePreview, sampleRows } from '../test/fakeApi.ts';
import { PreviewStep } from './PreviewStep.tsx';

function renderPreview(preview: ImportPreview) {
  render(
    <PreviewStep
      file={new File(['x'], 'enrolments.csv')}
      preview={preview}
      onApplied={vi.fn()}
      onPreviewed={vi.fn()}
      onStartOver={vi.fn()}
    />,
  );
  return userEvent.setup();
}

function setup() {
  const api = fakeApi();
  const preview = makePreview(sampleRows());
  const user = renderPreview(preview);
  return { api, user };
}

const rowsTable = () => screen.getAllByRole('table')[0] as HTMLElement;
const lastRowsRequest = (api: ReturnType<typeof fakeApi>) => api.requestsTo('GET', '/rows').at(-1)?.url.searchParams;

test('loads the first page and shows "Rows 1–50 of N"', async () => {
  const { api } = setup();

  expect(await screen.findByText('Rows 1–50 of 57')).toBeInTheDocument();
  expect(Object.fromEntries(lastRowsRequest(api) ?? [])).toEqual({ offset: '0', limit: '50' });
  expect(within(rowsTable()).getAllByRole('row')).toHaveLength(51); // header + 50
});

test('warns when rows were read as Windows-1252, and only then', async () => {
  fakeApi();
  renderPreview(makePreview(sampleRows(), { windows1252_rows: 3 }));
  expect(
    await screen.findByText(/3 rows were not valid UTF-8 and were read as Windows-1252/),
  ).toBeInTheDocument();
});

test('warns when rows have a source_updated_at far in the future, and only then', async () => {
  fakeApi();
  renderPreview(makePreview(sampleRows(), { future_timestamp_rows: 2 }));
  expect(
    await screen.findByText(/2 rows have a source_updated_at further in the future than the allowed clock skew/),
  ).toBeInTheDocument();
});

test('shows no future timestamp warning when every source_updated_at is plausible', async () => {
  setup();
  await screen.findByText('Rows 1–50 of 57');
  expect(screen.queryByText(/in the future/)).not.toBeInTheDocument();
});

test('shows no encoding warning for a clean UTF-8 file', async () => {
  setup();
  await screen.findByText('Rows 1–50 of 57');
  expect(screen.queryByText(/Windows-1252/)).not.toBeInTheDocument();
});

test('Next and Previous request other pages', async () => {
  const { api, user } = setup();
  await screen.findByText('Rows 1–50 of 57');
  const pages = screen.getByRole('navigation', { name: 'Rows pages' });
  expect(within(pages).getByRole('button', { name: 'Previous' })).toBeDisabled();

  await user.click(within(pages).getByRole('button', { name: 'Next' }));

  expect(await screen.findByText('Rows 51–57 of 57')).toBeInTheDocument();
  expect(lastRowsRequest(api)?.get('offset')).toBe('50');
  expect(within(pages).getByRole('button', { name: 'Next' })).toBeDisabled();

  await user.click(within(pages).getByRole('button', { name: 'Previous' }));
  expect(await screen.findByText('Rows 1–50 of 57')).toBeInTheDocument();
});

test('an action chip filters rows on the server and toggles off again', async () => {
  const { api, user } = setup();
  await screen.findByText('Rows 1–50 of 57');

  const conflictChip = screen.getByRole('button', { name: 'Conflict 2' });
  await user.click(conflictChip);

  expect(await screen.findByText('Rows 1–2 of 2')).toBeInTheDocument();
  expect(conflictChip).toHaveAttribute('aria-pressed', 'true');
  expect(lastRowsRequest(api)?.get('action')).toBe('conflict');
  const bodyRows = within(rowsTable()).getAllByRole('row').slice(1);
  expect(bodyRows).toHaveLength(2);
  for (const row of bodyRows) {
    expect(row).toHaveTextContent('Conflict');
    expect(row).toHaveTextContent('Same person and course appear with different roles in this file.');
  }

  await user.click(conflictChip);
  expect(await screen.findByText('Rows 1–50 of 57')).toBeInTheDocument();
  expect(lastRowsRequest(api)?.has('action')).toBe(false);
});

test('a reason chip filters by reason and resets to the first page', async () => {
  const { api, user } = setup();
  await screen.findByText('Rows 1–50 of 57');
  const pages = screen.getByRole('navigation', { name: 'Rows pages' });
  await user.click(within(pages).getByRole('button', { name: 'Next' }));
  await screen.findByText('Rows 51–57 of 57');

  await user.click(screen.getByRole('button', { name: 'Invalid email 1' }));

  expect(await screen.findByText('Rows 1–1 of 1')).toBeInTheDocument();
  const params = lastRowsRequest(api);
  expect(params?.get('reason')).toBe('invalid_email');
  expect(params?.get('offset')).toBe('0');
  expect(within(rowsTable()).getByText('email "not-an-email" is not a valid address')).toBeInTheDocument();
});

test('reason chips only list reasons that occur in the file', async () => {
  setup();
  const reasons = screen.getByRole('group', { name: 'Reason' });

  expect(within(reasons).queryByRole('button', { name: /Bad date/ })).not.toBeInTheDocument();
  expect(within(reasons).getByRole('button', { name: 'Duplicate in file 1' })).toBeInTheDocument();
  await screen.findByText('Rows 1–50 of 57');
});

test('search sends q and shows the matching rows', async () => {
  const { api, user } = setup();
  await screen.findByText('Rows 1–50 of 57');

  await user.type(screen.getByLabelText('Search email or course'), 'ENG120{Enter}');

  expect(await screen.findByText('Rows 1–1 of 1')).toBeInTheDocument();
  expect(lastRowsRequest(api)?.get('q')).toBe('ENG120');
  expect(within(rowsTable()).getByText('ana@example.com')).toBeInTheDocument();

  await user.click(screen.getByRole('button', { name: 'Clear search' }));
  expect(await screen.findByText('Rows 1–50 of 57')).toBeInTheDocument();
});

test('says so when no row matches', async () => {
  const { user } = setup();
  await screen.findByText('Rows 1–50 of 57');

  await user.type(screen.getByLabelText('Search email or course'), 'nobody{Enter}');

  expect(await screen.findByText('No rows match these filters.')).toBeInTheDocument();
});

test('expanding an update row shows each change from -> to, with times in Auckland', async () => {
  const { user } = setup();
  await user.click(await screen.findByRole('button', { name: 'Update 1' }));

  const toggle = await screen.findByRole('button', { name: 'Show changes for line 56' });
  expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await user.click(toggle);
  expect(toggle).toHaveAttribute('aria-expanded', 'true');

  const changes = screen.getByRole('table', { name: 'Changes for line 56' });
  expect(within(changes).getByRole('row', { name: 'Status active suspended' })).toBeInTheDocument();
  const updated = within(changes).getByRole('row', { name: /Source updated/ });
  expect(updated).toHaveTextContent('2026-02-11 08:00:00 NZDT→2026-07-01 12:00:00 NZST');
  expect(within(updated).getByText('2026-07-01 12:00:00 NZST')).toHaveAttribute(
    'title',
    'UTC: 2026-07-01T00:00:00Z',
  );

  await user.click(toggle);
  expect(screen.queryByRole('table', { name: 'Changes for line 56' })).not.toBeInTheDocument();
});

test('expanding a create row marks every value as new', async () => {
  const { user } = setup();
  await user.click(await screen.findByRole('button', { name: 'Show values for line 1' }));

  const values = screen.getByRole('table', { name: 'Values to be created for line 1' });
  expect(within(values).getByRole('row', { name: 'Email new user1@example.com' })).toBeInTheDocument();
  expect(within(values).getByRole('row', { name: 'Starts new 2026-03-11 09:00:00 NZDT' })).toBeInTheDocument();
});

test('rows without changes have nothing to expand', async () => {
  const { user } = setup();
  await user.click(await screen.findByRole('button', { name: 'Skip 2' }));
  await screen.findByText('Rows 1–2 of 2');

  expect(within(rowsTable()).queryByRole('button', { name: /Show/ })).not.toBeInTheDocument();
});

test('lists the enrolments that will be removed', async () => {
  const { api } = setup();

  const panel = screen.getByRole('region', { name: 'Enrolments that will be removed (3)' });
  expect(await within(panel).findByText('old2@example.com')).toBeInTheDocument();
  expect(within(panel).getAllByRole('row')).toHaveLength(4);
  expect(api.requestsTo('GET', '/removals')[0]?.url.searchParams.get('offset')).toBe('0');
});

test('when apply will be refused, says why, disables Apply and removes nothing', async () => {
  fakeApi();
  const message = 'Cannot apply "enrolments.csv": it has no valid rows that can be applied.';
  renderPreview(makePreview(sampleRows(), { apply_refusal: { code: 'no_valid_rows', message } }));

  const apply = screen.getByRole('button', { name: 'Apply import…' });
  expect(apply).toBeDisabled();
  expect(apply).toHaveAccessibleDescription(`This file cannot be applied: ${message} Fix the file and upload it again.`);
  expect(screen.getByRole('status', { name: 'This file cannot be applied' })).toHaveTextContent(message);
  const panel = screen.getByRole('region', { name: 'Enrolments not in this file (3)' });
  expect(within(panel).getByText(/none of them will be removed/)).toBeInTheDocument();
  expect(screen.queryByRole('region', { name: /will be removed/ })).not.toBeInTheDocument();
  expect(screen.queryByText(/not in this file will be removed/)).not.toBeInTheDocument();
  expect(await within(panel).findByText('old2@example.com')).toBeInTheDocument();
});

test('Apply is enabled when the file can be applied', async () => {
  setup();
  await screen.findByText('Rows 1–50 of 57');

  expect(screen.getByRole('button', { name: 'Apply import…' })).toBeEnabled();
  expect(screen.queryByText(/cannot be applied/)).not.toBeInTheDocument();
});

test('does not fetch removals when there are none', async () => {
  const api = fakeApi({ removals: [] });
  renderPreview(makePreview(sampleRows(), { removals: 0 }));

  expect(screen.getByText(/nothing will be removed/)).toBeInTheDocument();
  await screen.findByText('Rows 1–50 of 57');
  expect(api.requestsTo('GET', '/removals')).toHaveLength(0);
});

test('the rejects link points at rejects.csv for this import', async () => {
  setup();

  const link = screen.getByRole('link', { name: 'Download rejects.csv (4 rows to fix)' });
  expect(link).toHaveAttribute('href', '/api/imports/imp-1/rejects.csv');
  expect(link).toHaveAttribute('download');
  await screen.findByText('Rows 1–50 of 57');
});

test('the rejects link is hidden when nothing is rejected', async () => {
  const rows = sampleRows().filter((row) => row.action !== 'skip' && row.action !== 'conflict');
  fakeApi({ rows });
  renderPreview(makePreview(rows));

  await screen.findByText('Rows 1–50 of 53');
  expect(screen.queryByRole('link', { name: /rejects\.csv/ })).not.toBeInTheDocument();
});

test('shows an error when rows cannot be loaded', async () => {
  fakeApi({ rows: [] });
  render(
    <PreviewStep
      file={new File(['x'], 'enrolments.csv')}
      preview={makePreview([], { id: 'missing' })}
      onApplied={vi.fn()}
      onPreviewed={vi.fn()}
      onStartOver={vi.fn()}
    />,
  );

  expect(await screen.findByText(/Could not load rows: No fake route/)).toBeInTheDocument();
});
