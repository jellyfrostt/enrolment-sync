import { useEffect, useRef, type ReactNode } from 'react';

/**
 * The heading of a step. It takes focus when the step appears, so keyboard and screen reader
 * users land on the new content instead of on a button that no longer exists.
 */
export function StepHeading({ id, children }: { id: string; children: ReactNode }) {
  const ref = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    ref.current?.focus();
  }, []);
  return (
    <h2 ref={ref} id={id} tabIndex={-1} className="step-heading">
      {children}
    </h2>
  );
}
