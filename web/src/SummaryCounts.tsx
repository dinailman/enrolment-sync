import { rejectsUrl, type Count, type Summary } from './api';
import { countEnrolments, countRows, formatNumber } from './format';

interface SummaryProps {
  summary: Summary;
  applied: boolean;
}

export function SummaryCounts({ summary, applied }: SummaryProps) {
  const { removed, skipped } = summary.removals;

  return (
    <section>
      <h3>Summary</h3>
      <table className="narrow">
        <thead>
          <tr>
            <th scope="col">Action</th>
            <th scope="col">Reason</th>
            <th scope="col" className="number">
              Rows
            </th>
          </tr>
        </thead>
        <tbody>
          {summary.counts.map(({ action, reason, count }) => (
            <tr key={`${action} ${reason}`}>
              <td>{action}</td>
              <td>{reason}</td>
              <td className="number">{formatNumber(count)}</td>
            </tr>
          ))}
          <tr>
            <th scope="row" colSpan={2}>
              All rows
            </th>
            <td className="number">{formatNumber(summary.total)}</td>
          </tr>
        </tbody>
      </table>
      <p>
        {applied ? 'Removed' : 'Will be removed'}: {countEnrolments(removed)}. Not in the file, but kept to be safe:{' '}
        {countEnrolments(skipped)}.
      </p>
    </section>
  );
}

interface RejectsProps {
  id: string;
  counts: Count[];
}

export function RejectsLink({ id, counts }: RejectsProps) {
  const rejected = countRows(counts, 'skip', 'conflict');

  if (rejected === 0) {
    return null;
  }

  return (
    <p>
      <a href={rejectsUrl(id)} download>
        Download rejects.csv
      </a>{' '}
      ({formatNumber(rejected)} skipped and conflict rows). Correct them in the full export. Don't import rejects.csv on
      its own: every enrolment that isn't in it would be removed.
    </p>
  );
}
