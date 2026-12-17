import { useState } from 'react';
import { getRows, type Preview } from './api';
import { describeRow, formatNumber } from './format';
import { Pager } from './Pager';
import { usePage } from './usePage';

interface Props {
  preview: Preview;
}

export function RowsTable({ preview }: Props) {
  const [filters, setFilters] = useState({ action: '', reason: '', page: 1 });
  const { page, error } = usePage(getRows, preview.id, filters);
  const { counts } = preview;

  return (
    <section>
      <h3>Rows</h3>
      <p>
        <Filter
          label="Action"
          value={filters.action}
          options={counts.map(({ action, count }) => [action, count])}
          // The reasons depend on the action, so the old one may not exist any more.
          onChange={(action) => setFilters({ action, reason: '', page: 1 })}
        />{' '}
        <Filter
          label="Reason"
          value={filters.reason}
          options={counts
            .filter(({ action }) => filters.action === '' || action === filters.action)
            .map(({ reason, count }) => [reason, count])}
          onChange={(reason) => setFilters({ ...filters, reason, page: 1 })}
        />
      </p>
      {error !== null && (
        <p role="alert" className="box error">
          {error}
        </p>
      )}
      {page !== null && (
        <>
          <table>
            <thead>
              <tr>
                <th scope="col" className="number">
                  Line
                </th>
                <th scope="col">Action</th>
                <th scope="col">Reason</th>
                <th scope="col">Name</th>
                <th scope="col">Email</th>
                <th scope="col">Course</th>
                <th scope="col">Role</th>
                <th scope="col">Details</th>
              </tr>
            </thead>
            <tbody>
              {page.items.map((row) => (
                <tr key={row.line}>
                  <td className="number">{row.line}</td>
                  <td>{row.action}</td>
                  <td>{row.reason}</td>
                  <td>{row.name}</td>
                  <td>{row.email}</td>
                  <td>{row.course_code}</td>
                  <td>{row.role}</td>
                  <td>{describeRow(row)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <Pager label="Pages of rows" page={page} onChange={(number) => setFilters({ ...filters, page: number })} />
        </>
      )}
    </section>
  );
}

interface FilterProps {
  label: string;
  value: string;
  options: [string, number][];
  onChange: (value: string) => void;
}

function Filter({ label, value, options, onChange }: FilterProps) {
  const totals = new Map<string, number>();

  for (const [name, count] of options) {
    totals.set(name, (totals.get(name) ?? 0) + count);
  }

  return (
    <label>
      {label}{' '}
      <select value={value} onChange={(event) => onChange(event.target.value)}>
        <option value="">all</option>
        {[...totals].map(([name, count]) => (
          <option key={name} value={name}>
            {name} ({formatNumber(count)})
          </option>
        ))}
      </select>
    </label>
  );
}
