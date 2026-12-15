import { useState } from 'react';
import type { ApplyResult, ImportPreview } from './api/types.ts';
import { PreviewStep } from './components/PreviewStep.tsx';
import { ResultStep } from './components/ResultStep.tsx';
import { UploadStep } from './components/UploadStep.tsx';

/** The page is a small state machine: upload -> preview -> result. */
type Step =
  | { kind: 'upload' }
  | { kind: 'preview'; file: File; preview: ImportPreview }
  | { kind: 'result'; preview: ImportPreview; result: ApplyResult };

const STEP_NAMES: Record<Step['kind'], string> = {
  upload: 'Upload',
  preview: 'Preview',
  result: 'Result',
};

export function App() {
  const [step, setStep] = useState<Step>({ kind: 'upload' });
  // Counts previews so each one (including "Re-run preview" of the same import) remounts the
  // preview step with fresh filters and a closed confirmation. The import id may not change.
  const [previewNumber, setPreviewNumber] = useState(0);

  function showPreview(file: File, preview: ImportPreview) {
    setStep({ kind: 'preview', file, preview });
    setPreviewNumber((n) => n + 1);
  }

  function startOver() {
    setStep({ kind: 'upload' });
  }

  return (
    <main className="app">
      <header>
        <h1>Enrolment Sync</h1>
        <ol className="steps" aria-label="Progress">
          {Object.entries(STEP_NAMES).map(([kind, name], index) => (
            <li key={kind} aria-current={step.kind === kind ? 'step' : undefined}>
              <span className="step-number" aria-hidden="true">
                {index + 1}
              </span>
              {name}
            </li>
          ))}
        </ol>
      </header>

      {step.kind === 'upload' && <UploadStep onPreviewed={showPreview} />}
      {step.kind === 'preview' && (
        <PreviewStep
          key={previewNumber}
          file={step.file}
          preview={step.preview}
          onPreviewed={showPreview}
          onApplied={(result) => {
            setStep({ kind: 'result', preview: step.preview, result });
          }}
          onStartOver={startOver}
        />
      )}
      {step.kind === 'result' && (
        <ResultStep
          importId={step.preview.id}
          fileName={step.preview.file_name}
          result={step.result}
          onImportAnother={startOver}
        />
      )}
    </main>
  );
}
