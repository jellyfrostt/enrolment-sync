import { useEffect, useState } from 'react';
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

  // The browser's Back button returns to the upload step. A preview gets its own history entry;
  // the result replaces it, because an applied import cannot be previewed or applied again.
  useEffect(() => {
    function onPopState() {
      setStep({ kind: 'upload' });
    }
    window.addEventListener('popstate', onPopState);
    return () => {
      window.removeEventListener('popstate', onPopState);
    };
  }, []);

  function showPreview(file: File, preview: ImportPreview) {
    if (step.kind === 'upload') {
      window.history.pushState({ step: 'preview' }, '');
    }
    setStep({ kind: 'preview', file, preview });
    setPreviewNumber((n) => n + 1);
  }

  function showResult(preview: ImportPreview, result: ApplyResult) {
    window.history.replaceState({ step: 'result' }, '');
    setStep({ kind: 'result', preview, result });
  }

  function startOver() {
    // Mark the entry as the upload step rather than calling history.back(): a Back that arrives
    // late could otherwise close a preview the user has already opened again.
    window.history.replaceState(null, '');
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
              {/* From the preview, Upload is a way back; after an apply there is nothing to go back to. */}
              {kind === 'upload' && step.kind === 'preview' ? (
                <button type="button" className="link-button" onClick={startOver}>
                  {name}
                </button>
              ) : (
                name
              )}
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
            showResult(step.preview, result);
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
