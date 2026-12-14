import type { Action, Reason } from '../api/types.ts';

/** Short label and one-line explanation for each action, as shown on badges and chips. */
export const ACTION_TEXT: Record<Action, { label: string; explanation: string }> = {
  create: { label: 'Create', explanation: 'A new enrolment will be added.' },
  update: { label: 'Update', explanation: 'The stored enrolment will be changed.' },
  unchanged: { label: 'Unchanged', explanation: 'Already matches the database; nothing is written.' },
  skip: { label: 'Skip', explanation: 'This row will not be imported.' },
  conflict: {
    label: 'Conflict',
    explanation: 'This row will not be imported until the conflict in the file is fixed.',
  },
};

/** Plain-language meaning of each reason code (see docs/ARCHITECTURE.md sections 3 and 4). */
export const REASON_TEXT: Record<Reason, { label: string; explanation: string }> = {
  ok: { label: 'OK', explanation: 'The row is valid.' },
  invalid_email: { label: 'Invalid email', explanation: 'The email address is not valid.' },
  missing_field: {
    label: 'Missing or invalid field',
    explanation:
      'A required value is empty, the role or status is not allowed, or the row has the wrong number of columns.',
  },
  bad_date: {
    label: 'Bad date',
    explanation:
      'A date is not in a supported ISO-8601 format, does not exist, or falls in the daylight-saving gap.',
  },
  ends_before_start: {
    label: 'Ends before start',
    explanation: 'The end date is earlier than the start date.',
  },
  role_conflict_in_file: {
    label: 'Role conflict in file',
    explanation: 'Same person and course appear with different roles in this file.',
  },
  stale_source: {
    label: 'Older than existing data',
    explanation:
      'A newer version of this enrolment exists (earlier in the file or in the database), so this older row is ignored.',
  },
  duplicate_in_file: {
    label: 'Duplicate in file',
    explanation: 'An earlier row has the same person, course and role; the first row wins.',
  },
};
