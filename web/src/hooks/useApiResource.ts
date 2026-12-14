import { useEffect, useState } from 'react';

export interface Resource<T> {
  /** Latest loaded value. While a new load runs, the previous value stays here so the page does not jump. */
  data: T | undefined;
  error: Error | undefined;
  loading: boolean;
}

type Load<T> = (signal: AbortSignal) => Promise<T>;

/**
 * Run `load` and keep its result. It runs again whenever `load` changes identity, so callers
 * wrap it in useCallback with the query it depends on. The previous request is aborted, and a
 * late answer to an outdated request is ignored.
 */
export function useApiResource<T>(load: Load<T>): Resource<T> {
  const [state, setState] = useState<{ load: Load<T>; data?: T; error?: Error }>();

  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal).then(
      (data) => {
        if (!controller.signal.aborted) setState({ load, data });
      },
      (error: unknown) => {
        if (!controller.signal.aborted) setState({ load, error: toError(error) });
      },
    );
    return () => {
      controller.abort();
    };
  }, [load]);

  const current = state?.load === load;
  return {
    data: state?.data,
    error: current ? state.error : undefined,
    loading: !current,
  };
}

export function toError(error: unknown): Error {
  return error instanceof Error ? error : new Error(String(error));
}
