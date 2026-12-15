import { render, screen, within } from '@testing-library/react';
import { ChangesTable } from './ChangesTable.tsx';

test('the names watermark gets a label and is shown in Auckland time', () => {
  render(
    <ChangesTable
      line={1}
      action="update"
      changes={[
        { field: 'last_name', from: 'Nakamura', to: 'Nakamura-Ito' },
        { field: 'person_source_updated_at', from: '2026-02-10T19:00:00Z', to: '2026-11-30T19:00:00Z' },
      ]}
    />,
  );

  const table = screen.getByRole('table', { name: 'Changes for line 1' });
  const row = within(table).getByRole('row', { name: /Source updated \(names\)/ });
  expect(row).toHaveTextContent('2026-02-11 08:00:00 NZDT→2026-12-01 08:00:00 NZDT');
  expect(within(table).queryByText('person_source_updated_at')).not.toBeInTheDocument();
});
