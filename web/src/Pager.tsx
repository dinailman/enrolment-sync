import type { Page } from './api';
import { formatNumber } from './format';

interface Props {
  label: string;
  page: Page<unknown>;
  onChange: (page: number) => void;
}

export function Pager({ label, page, onChange }: Props) {
  const pages = Math.max(1, Math.ceil(page.total / page.per_page));

  return (
    <nav aria-label={label}>
      <button type="button" disabled={page.page <= 1} onClick={() => onChange(page.page - 1)}>
        Previous
      </button>{' '}
      Page {formatNumber(page.page)} of {formatNumber(pages)} ({formatNumber(page.total)} in total){' '}
      <button type="button" disabled={page.page >= pages} onClick={() => onChange(page.page + 1)}>
        Next
      </button>
    </nav>
  );
}
