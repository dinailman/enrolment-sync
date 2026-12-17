import { useState } from 'react';
import { getRemovals, type Preview } from './api';
import { formatNumber } from './format';
import { Pager } from './Pager';
import { usePage } from './usePage';

interface Props {
  preview: Preview;
}

export function RemovalsTable({ preview }: Props) {
  const { removed, skipped } = preview.removals;

  return (
    <>
      {removed > 0 && <List title="Will be removed" status="removed" preview={preview} count={removed} />}
      {skipped > 0 && <List title="Removals skipped" status="skipped" preview={preview} count={skipped} />}
    </>
  );
}

interface ListProps extends Props {
  title: string;
  status: 'removed' | 'skipped';
  count: number;
}

function List({ title, status, preview, count }: ListProps) {
  const [filters, setFilters] = useState({ status, page: 1, per_page: 10 });
  const { page, error } = usePage(getRemovals, preview.id, filters);

  return (
    <section>
      <h3>
        {title} ({formatNumber(count)})
      </h3>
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
                <th scope="col">Email</th>
                <th scope="col">Course</th>
                <th scope="col">Role</th>
                {status === 'skipped' && <th scope="col">Kept because</th>}
              </tr>
            </thead>
            <tbody>
              {page.items.map((removal) => (
                <tr key={`${removal.email} ${removal.course_code}`}>
                  <td>{removal.email}</td>
                  <td>{removal.course_code}</td>
                  <td>{removal.role}</td>
                  {status === 'skipped' && <td>{removal.skipped_because}</td>}
                </tr>
              ))}
            </tbody>
          </table>
          <Pager label={`Pages of: ${title}`} page={page} onChange={(number) => setFilters({ ...filters, page: number })} />
        </>
      )}
    </section>
  );
}
