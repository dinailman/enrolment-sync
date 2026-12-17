import { useState } from 'react';
import { ApiError, applyPreview, createPreview, type Preview, type Summary } from './api';
import { ApplyForm } from './ApplyForm';
import { RemovalsTable } from './RemovalsTable';
import { RowsTable } from './RowsTable';
import { RejectsLink, SummaryCounts } from './SummaryCounts';
import { UploadForm } from './UploadForm';
import { Working } from './Working';

type Stage =
  | { name: 'choose' }
  | { name: 'previewing'; file: File }
  | { name: 'preview'; file: File; preview: Preview; applying: boolean }
  | { name: 'done'; previewId: string; result: Summary };

interface Problem {
  message: string;
  previewAgain: boolean;
}

/** After these errors, the preview on the screen can no longer be applied. */
const PREVIEW_IS_OUTDATED = ['preview_outdated', 'file_changed', 'preview_not_found'];

/** These errors can also happen just after the import was saved. */
const OUTCOME_IS_UNKNOWN = ['no_answer', 'internal_error'];

export function App() {
  const [stage, setStage] = useState<Stage>({ name: 'choose' });
  const [problem, setProblem] = useState<Problem | null>(null);

  async function preview(file: File) {
    setProblem(null);
    setStage({ name: 'previewing', file });

    try {
      setStage({ name: 'preview', file, preview: await createPreview(file), applying: false });
    } catch (error) {
      setProblem({ message: messageOf(error), previewAgain: false });
      setStage({ name: 'choose' });
    }
  }

  async function apply(file: File, current: Preview) {
    setProblem(null);
    setStage({ name: 'preview', file, preview: current, applying: true });

    try {
      setStage({ name: 'done', previewId: current.id, result: await applyPreview(current.id) });
    } catch (error) {
      setProblem(explainFailedApply(error));
      setStage({ name: 'preview', file, preview: current, applying: false });
    }
  }

  function startAgain() {
    setProblem(null);
    setStage({ name: 'choose' });
  }

  return (
    <main>
      <h1>Enrolment Sync</h1>

      {problem !== null && (
        <div role="alert" className="box error">
          <p>{problem.message}</p>
          {problem.previewAgain && stage.name === 'preview' && (
            <button type="button" onClick={() => preview(stage.file)}>
              Preview again
            </button>
          )}
        </div>
      )}

      {stage.name === 'choose' && <UploadForm onPreview={preview} />}

      {stage.name === 'previewing' && <Working label={`Checking ${stage.file.name}. Nothing is changed yet.`} />}

      {stage.name === 'preview' && (
        <>
          <h2>Preview of {stage.preview.file_name}</h2>
          {stage.preview.warning !== null && <p className="box warning">{stage.preview.warning}</p>}
          <ApplyForm
            // A new preview needs a new confirmation.
            key={stage.preview.id}
            removed={stage.preview.removals.removed}
            applying={stage.applying}
            blocked={problem?.previewAgain ?? false}
            onApply={() => apply(stage.file, stage.preview)}
            onCancel={startAgain}
          />
          <SummaryCounts summary={stage.preview} applied={false} />
          <RejectsLink id={stage.preview.id} counts={stage.preview.counts} />
          <RemovalsTable key={`removals-${stage.preview.id}`} preview={stage.preview} />
          <RowsTable key={`rows-${stage.preview.id}`} preview={stage.preview} />
        </>
      )}

      {stage.name === 'done' && (
        <>
          <p role="status" className="box success">
            {stage.result.file_name} was imported.
          </p>
          {stage.result.warning !== null && <p className="box warning">{stage.result.warning}</p>}
          <SummaryCounts summary={stage.result} applied={true} />
          <RejectsLink id={stage.previewId} counts={stage.result.counts} />
          <button type="button" onClick={startAgain}>
            Import another file
          </button>
        </>
      )}
    </main>
  );
}

function messageOf(error: unknown): string {
  const message = error instanceof Error ? error.message : String(error);

  return message.charAt(0).toUpperCase() + message.slice(1);
}

function explainFailedApply(error: unknown): Problem {
  const code = error instanceof ApiError ? error.code : '';
  const message = messageOf(error).replace(/\.$/, '');

  if (OUTCOME_IS_UNKNOWN.includes(code)) {
    return {
      message:
        `${message}. The import may or may not have finished. ` +
        'Preview the file again: if everything is unchanged, it did.',
      previewAgain: true,
    };
  }

  return {
    message: message.endsWith('Nothing was imported') ? `${message}.` : `${message}. Nothing was imported.`,
    previewAgain: PREVIEW_IS_OUTDATED.includes(code),
  };
}
