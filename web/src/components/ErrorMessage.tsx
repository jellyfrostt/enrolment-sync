import { ApiError } from '../api/client.ts';

/** An error shown to the user. role="alert" makes screen readers announce it immediately. */
export function ErrorMessage({ error, prefix }: { error: Error; prefix?: string }) {
  const code = error instanceof ApiError && error.status !== 0 ? ` (${error.code}, HTTP ${error.status})` : '';
  return (
    <p role="alert" className="error">
      {prefix ? `${prefix} ` : ''}
      {error.message}
      <span className="error-code">{code}</span>
    </p>
  );
}
