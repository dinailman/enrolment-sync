import { useState } from 'react';
import { countEnrolments } from './format';
import { Working } from './Working';

interface Props {
  /** How many enrolments the import removes */
  removed: number;
  applying: boolean;
  /** Whether this preview can no longer be applied */
  blocked: boolean;
  onApply: () => void;
  onCancel: () => void;
}

export function ApplyForm({ removed, applying, blocked, onApply, onCancel }: Props) {
  const [understood, setUnderstood] = useState(false);
  const confirmed = removed === 0 || understood;

  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        onApply();
      }}
    >
      {removed > 0 && (
        <div className="box danger">
          <p>
            <strong>{countEnrolments(removed)} will be removed</strong> because they are not in this file.
          </p>
          <label>
            <input
              type="checkbox"
              checked={understood}
              disabled={applying || blocked}
              onChange={(event) => setUnderstood(event.target.checked)}
            />{' '}
            I understand {countEnrolments(removed)} will be removed
          </label>
        </div>
      )}
      {applying && <Working label="Importing." />}
      <button type="submit" disabled={!confirmed || applying || blocked}>
        {applying ? 'Applying…' : 'Apply'}
      </button>{' '}
      <button type="button" disabled={applying} onClick={onCancel}>
        Choose another file
      </button>
    </form>
  );
}
