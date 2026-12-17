import type { Action, Count, Row } from './api';

export function formatNumber(value: number): string {
  return value.toLocaleString('en-NZ');
}

export function countEnrolments(count: number): string {
  return `${formatNumber(count)} ${count === 1 ? 'enrolment' : 'enrolments'}`;
}

export function countRows(counts: Count[], ...actions: Action[]): number {
  return counts.filter(({ action }) => actions.includes(action)).reduce((sum, { count }) => sum + count, 0);
}

export function describeRow(row: Row): string {
  if (row.changes.length === 1 && row.changes[0] === 'source_updated_at') {
    return 'changes only source_updated_at';
  }

  return row.changes.length > 0 ? `changes ${row.changes.join(', ')}` : (row.problem ?? '');
}
