import { useState, type ChangeEvent, type DragEvent } from 'react';
import { createImport } from '../api/client.ts';
import type { ImportPreview } from '../api/types.ts';
import { toError } from '../hooks/useApiResource.ts';
import { ErrorMessage } from './ErrorMessage.tsx';
import { StepHeading } from './StepHeading.tsx';
import { Spinner } from './Spinner.tsx';

interface Props {
  onPreviewed: (file: File, preview: ImportPreview) => void;
}

/** Step 1: pick or drop a CSV file; the server previews it (nothing is written yet). */
export function UploadStep({ onPreviewed }: Props) {
  const [busyFile, setBusyFile] = useState<File | null>(null);
  const [error, setError] = useState<Error | null>(null);
  const [dragging, setDragging] = useState(false);

  async function upload(file: File) {
    if (!file.name.toLowerCase().endsWith('.csv')) {
      setError(new Error(`"${file.name}" is not a .csv file.`));
      return;
    }
    setBusyFile(file);
    setError(null);
    try {
      const preview = await createImport(file);
      onPreviewed(file, preview);
    } catch (caught) {
      setError(toError(caught));
      setBusyFile(null);
    }
  }

  function handleChange(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    // Reset so choosing the same file again (after fixing it) fires another change event.
    event.target.value = '';
    if (file) void upload(file);
  }

  function handleDragOver(event: DragEvent) {
    event.preventDefault();
    setDragging(true);
  }

  function handleDrop(event: DragEvent) {
    event.preventDefault();
    setDragging(false);
    const file = event.dataTransfer.files[0];
    if (file && !busyFile) void upload(file);
  }

  return (
    <section aria-labelledby="upload-heading">
      <StepHeading id="upload-heading">Upload an enrolment export</StepHeading>
      <p>
        Choose the CSV file exported from the student information system. You will see a preview of
        every change before anything is written to the database.
      </p>

      <div
        className={`dropzone${dragging ? ' dropzone-active' : ''}${busyFile ? ' dropzone-busy' : ''}`}
        onDragOver={handleDragOver}
        onDragLeave={() => {
          setDragging(false);
        }}
        onDrop={handleDrop}
      >
        <svg className="dropzone-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"
          strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
          <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
          <path d="M14 3v5h5M12 18v-6M9 15l3-3 3 3" />
        </svg>
        <label htmlFor="csv-file">Choose a CSV file</label>
        <input
          id="csv-file"
          type="file"
          accept=".csv,text/csv"
          disabled={busyFile !== null}
          onChange={handleChange}
        />
        <p className="hint">or drag and drop it here</p>
      </div>

      {/* The live region stays mounted so screen readers announce text put into it. */}
      <div role="status" aria-live="polite">
        {busyFile && (
          <p className="busy">
            <Spinner />
            Checking {busyFile.name}… Large files can take a minute.
          </p>
        )}
      </div>
      {error && <ErrorMessage error={error} prefix="Could not preview this file:" />}
    </section>
  );
}
