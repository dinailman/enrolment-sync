import { useState } from 'react';

interface Props {
  onPreview: (file: File) => void;
}

export function UploadForm({ onPreview }: Props) {
  const [file, setFile] = useState<File | null>(null);

  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();

        if (file !== null) {
          onPreview(file);
        }
      }}
    >
      <p>Choose a CSV export. You see what would change before anything is imported.</p>
      <p>
        <label>
          CSV file{' '}
          <input type="file" accept=".csv,text/csv" onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
        </label>
      </p>
      <button type="submit" disabled={file === null}>
        Preview
      </button>
    </form>
  );
}
