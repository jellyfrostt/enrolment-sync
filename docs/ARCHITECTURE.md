# Architecture

This document is the contract the code follows. `DECISIONS.md` explains *why* each
ambiguous rule was resolved the way it was; this file says *what* the system does.

## 1. Shape of the system

```
               +-------------------+      +--------------------+      +-----------------+
 web (React) ->|  HTTP API (PHP)   |      |  CLI  bin/sync     |      |  MCP  bin/mcp   |
               +---------+---------+      +---------+----------+      +--------+--------+
                         \                          |                          /
                          +-------------------------+-------------------------+
                                                    |
                                    EnrolmentSync\Import\ImportService
                         (preview / apply; the only entry point the adapters use)
                                                    |
          Csv (read, decode) -> Validation (normalise, validate) -> Planner (in-file rules + DB diff) -> ChangeWriter
                                                    |
                                            PostgreSQL 16
```

Every adapter (CLI, HTTP, MCP) is a thin translation layer. All rules live in the core,
so the three entry points cannot disagree: the HTTP preview, the CLI dry run and the MCP
preview of the same file and database produce the same rows.

PHP namespace root: `EnrolmentSync\` -> `src/`. PSR-12, `declare(strict_types=1)` everywhere,
no global state (no static singletons; dependencies are passed in).

## 2. Input format

### 2.1 Bytes and encoding

* A UTF-8 BOM is stripped. UTF-16 LE/BE (with BOM) is transcoded to UTF-8 via a stream filter.
* Without a BOM the file is checked for UTF-8 validity in a first streaming pass; if any byte
  sequence is invalid the whole file is treated as Windows-1252 and transcoded.
* NUL bytes and other C0 control characters (except tab inside fields) are removed from
  name fields; in other fields they make the value invalid.
* CR-only line endings are normalised to LF; CRLF and LF are read natively.

### 2.2 Structure

* An optional first line `sep=<char>` (Excel) sets the delimiter and is not a data row.
* Otherwise the delimiter is sniffed from the header line among `,` `;` `\t` `|`
  (most frequent outside quotes wins; ties go to `,`).
* RFC 4180 quoting: `"` quote, `""` escape, **no backslash escape** (`fgetcsv(..., escape: '')`).
  Quoted fields may contain delimiters and newlines.
* The header row is required. Header names are matched case-insensitively after trimming and
  removing spaces, `_` and `-`, against these aliases:

  | canonical | accepted aliases (normalised) |
  |---|---|
  | email | email, emailaddress, mail, useremail |
  | first_name | firstname, givenname, forename |
  | last_name | lastname, surname, familyname |
  | course_code | coursecode, course, courseid, courseshortname, shortname |
  | role | role, rolename |
  | starts_at | startsat, start, startdate, startsat, timestart, enrolmentstart |
  | ends_at | endsat, end, enddate, timeend, enrolmentend |
  | status | status, enrolmentstatus, state |
  | source_updated_at | sourceupdatedat, updatedat, lastmodified, modifiedat, timemodified |

* Unknown columns (for example `notes`) are ignored. A missing required column, or two
  columns that map to the same canonical name, is a **file-level error** (nothing is
  classified; the CLI exits with code 3).
* A record whose fields are all empty (blank line, `,,,,,,,,`) is not a data row: it is
  not emitted and does not consume a line number.
* A record with fewer fields than the header is rejected (`missing_field`). Extra fields
  beyond the header are ignored if empty, otherwise the row is rejected (`missing_field`,
  message says the column count is wrong, because field alignment can no longer be trusted).
* An unterminated quote, or a single record larger than 1 MiB, is a file-level error naming
  the physical line where the record started.
* A zero-byte file is a file-level error. A header-only file is valid and has zero rows.

### 2.3 Line numbers

* `line` = 1-based ordinal of the data row (header and skipped blank records excluded).
  This is the number in the CLI JSON, the API and the UI.
* `physical_line` = 1-based line in the file where the record starts (counting the header and
  any `sep=` line). Shown next to `line` in the UI, the text report and `rejects.csv` so a human
  can jump to it in an editor.

## 3. Normalisation and validation (per row, stateless)

Validation runs on each row on its own. All problems in a row are collected into messages;
the row gets **one** reason code chosen by precedence:

`missing_field` > `invalid_email` > `bad_date` > `ends_before_start`

| field | normalisation | rejected as |
|---|---|---|
| any | Unicode-aware trim (incl. NBSP U+00A0, zero-width U+200B..U+200D, U+FEFF); empty after trim = missing | `missing_field` |
| email | trim, NFC, `mb_strtolower`; IDN `xn--` domain labels decoded to Unicode so both spellings are one key | `invalid_email` if `filter_var(FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)` fails on the ASCII (punycode) form, or it contains whitespace, `mailto:`, `<`, `>`, `;`, `,`, more than one `@`, a trailing dot, or a domain without a dot |
| first_name, last_name | trim, NFC, collapse internal whitespace runs to one space, strip control chars; if the name has letters and they are **all** upper or **all** lower case, title-case each word (aware of `'`, `’`, `-`); mixed case is kept as given. Max 100 chars. | `missing_field` if empty or contains no letter or digit (`-`, `.`, `N/A`-style punctuation-only); too long -> `missing_field` with message |
| course_code | trim, collapse internal whitespace, `mb_strtoupper`. Max 100 chars. | `missing_field` if empty |
| role | trim + lowercase; must be `student`, `teacher` or `assistant` | `missing_field` (message: unknown role "x"; the closed reason list has no better code) |
| status | trim + lowercase; must be `active` or `suspended` | `missing_field` (message: unknown status "x") |
| starts_at, ends_at, source_updated_at | see 3.1 | `bad_date` |
| (cross-field) | `ends_at < starts_at` (equal is allowed) | `ends_before_start` (only checked when both dates parsed) |

### 3.1 Date-times

Accepted (case-insensitive `T`):

* `YYYY-MM-DDTHH:MM:SS[.ffffff]`, `YYYY-MM-DD HH:MM:SS[.ffffff]`, `YYYY-MM-DDTHH:MM`, `YYYY-MM-DD`
  (date-only = 00:00:00 local).
* Optionally followed by `Z` or an offset `±HH:MM` / `±HHMM`; an explicit offset is honoured
  as-is (it is unambiguous). Without an offset the value is local time in `Pacific/Auckland`.

Rejected as `bad_date`: anything else (d/m/y, m/d/y, month names, epoch numbers), impossible
calendar values (2026-02-30, 25:00, second 60), and **local times that do not exist** because
of the DST spring-forward gap (detected by round-tripping: parse in Pacific/Auckland, format
back, compare). Local times that occur twice (autumn fall-back) resolve to the **earlier**
instant (NZDT, +13:00).

Plausibility (also `bad_date`, message says which limit was hit):

* every timestamp must lie between `1970-01-01T00:00:00Z` and `2100-01-01T00:00:00Z`
  (catches `0001-01-01`, `9999-12-31` placeholders and two-digit-year accidents);
* `source_updated_at` must not be more than `MAX_FUTURE_SKEW` (default 24 hours) after the time
  of the import. A future watermark would make every later correction of that enrolment
  `stale_source` forever, so it is rejected instead of stored. The skew allows for clock
  differences between exporting systems.

All conversion to UTC happens in PHP (one tz database). Values are stored as `timestamptz`
with microsecond precision, and the DB session runs with `TimeZone=UTC`.

## 4. Classification

Output for every data row: `{line, action, reason}` plus, for the UI/API, `physical_line`,
`message`, the normalised key, and for updates a field-level `changes` list.

Actions: `create`, `update`, `unchanged`, `skip`, `conflict`.
Reasons: `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`,
`role_conflict_in_file`, `stale_source`, `duplicate_in_file`.

Keys: person = normalised email; enrolment = (email, course_code). Role is an attribute of the
enrolment, not part of its identity (role conflicts mean one role per person per course).

Order of rules; the first that applies decides:

1. **Validation** fails -> `skip` + validation reason. Such a row takes no part in later rules.
2. **Role conflict**: among valid rows, if an (email, course_code) group contains more than one
   distinct role, **every** valid row of that group -> `conflict` / `role_conflict_in_file`
   (including rows that are also duplicates). The message names every role with the line where
   it first appears, for example `same email and course appear with different roles in this file:
   student (line 1), teacher (line 4)`.
3. **In-file duplicates**: group valid rows by (email, course_code, role). The first row in file
   order is the winner. Each later row -> `skip` with
   `stale_source` if its `source_updated_at` < the **winner's**, else `duplicate_in_file`.
4. **Against the database** (winners only). Two stored records are compared with the row, each
   with its own `source_updated_at` watermark: the enrolment for (email, course_code) (role,
   starts_at, ends_at, status), and, for the person's **name-source row** only (4.1), the
   person's first_name and last_name. Each comparison follows one rule:

   | stored record | row's data | row's `source_updated_at` | result |
   |---|---|---|---|
   | none | | | write every field |
   | exists | different | >= stored | write the changed fields and the watermark |
   | exists | same | > stored | write the watermark only (it must advance, or an older file could later overwrite newer data) |
   | exists | same | <= stored | nothing to write |
   | exists | different | < stored | **stale**: the stored data is kept |

   The row's action follows from the two comparisons, first match wins:
   * enrolment stale -> `skip` / `stale_source` (its names are not written either);
   * no enrolment stored -> `create` / `ok`;
   * anything to write -> `update` / `ok`; if the names were stale they are kept, and the
     row's message says so;
   * names stale, nothing else to write -> `skip` / `stale_source`;
   * otherwise -> `unchanged` / `ok`.

   `changes` lists every value that would be written, `{field, from, to}` with UTC ISO-8601
   timestamps. The watermarks appear as `source_updated_at` (enrolment) and
   `person_source_updated_at` (person). For a create, `from` is null.

### 4.1 People and names

`people` is keyed by normalised email. One file can carry different names for one email. The
**name-source row** for an email is, among that email's rows that reach rule 4 (valid, not in
a role conflict, first of their (email, course)), the one with the greatest `source_updated_at`;
ties go to the earliest line. Names are compared and written only from that row, under the same
watermark rule as enrolments, using `people.source_updated_at`. If the name-source row is itself
skipped as stale against the stored enrolment, the person's names are not written by any row of
this file. Rows skipped by rules 1-3, or in conflict, never set names.

### 4.2 Removals ("the file is the source of truth")

On apply, stored enrolments whose (email, course_code) does **not** appear in the file are
deleted. An enrolment counts as appearing if **any** row in the file, valid or not, normalises
to its key: the email trimmed, NFC-normalised and lowercased, and the course code normalised as
in section 3. So a row rejected for a bad date, role or name never causes the deletion of the
enrolment it was meant to update. A row whose email or course code is itself garbled (for
example `mailto:` in front of the address) names a different key and does not protect it; such
removals are listed in the preview. People rows are never deleted.

Safety rule: if no row of the file reaches rule 4 (create, update, unchanged, or stale against the
database), apply refuses to run (exit code 3 / HTTP 422 `no_valid_rows`). Invalid rows and rows
in a role conflict do not count, because a broken export must not delete every stored enrolment.

Removals are not data rows, so they are not part of `{"rows":[...]}`. They are reported in the
text format, the API preview (`removals` list + count) and the UI.

## 5. Processing model and memory (200k rows at memory_limit=128M)

The planner makes **two streaming passes** over the file. Nothing proportional to the file is
kept except a compact in-file index of scalar values (no per-row arrays or objects):

* Pass 1 (index): every key is a fixed-size binary hash, so long emails or course codes cost
  no extra memory: a person key is the 16-byte xxh128 of the normalised email, and an enrolment
  key is the person key followed by the 8-byte xxh64 of the course code. The collision
  probability for 200k keys is about 10^-29. For each valid row, keyed by enrolment: the first
  line and its role (one packed int); for keys with a role conflict only, each role's first
  line; per row: `source_updated_at` (int microseconds); per person: the name-source line.
  Keys of rejected rows whose email and course code are present are kept for removal protection.
* Pass 2 (classify): re-read the file, re-validate each row, apply rules 1-3 from the index,
  buffer winners in chunks of 500, look stored state up per chunk with one query, apply
  rule 4, and emit rows **in file order** to a sink. Output writers (JSON, text, NDJSON,
  rejects CSV) stream; nothing builds a 200k-element array.
* Both passes read a private copy of the upload, taken while hashing it, so a file that changes
  during an import cannot make the passes disagree with each other or with the hash.
* Removals are found by streaming stored enrolment keys through a server-side cursor
  (`DECLARE ... CURSOR`, `FETCH 1000`) and checking them against the index.

PDO pgsql buffers whole result sets, so every query that may return many rows uses a cursor
or a bounded `IN (...)`/`VALUES` batch.

## 6. Dry run, apply, concurrency, idempotency

* **Preview / dry run** runs inside `START TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY`,
  so every lookup sees one snapshot even while an apply commits. It never creates tables,
  temp tables or log rows. If the schema does not exist, the stored state is treated as empty.
  An unreachable database is an error (exit 4).
* **Apply** first builds the in-file index and refuses a file with no applicable row (4.2).
  Then it runs in **one transaction**:
  1. Take the transaction-scoped advisory lock `pg_advisory_xact_lock(<constant>)` with
     `SET LOCAL lock_timeout = IMPORT_LOCK_TIMEOUT` (default 10 s). Waiters queue in PostgreSQL,
     so they get the lock in arrival order. A timeout of `0` tries once
     (`pg_try_advisory_xact_lock`), because `lock_timeout = 0` would mean "wait forever". On
     timeout: "Another import is running" (CLI exit 5, HTTP 409 `import_locked`). Previews take
     no lock.
  2. Create the schema if it does not exist.
  3. If a preview token was supplied, check it (6.1). Mismatch -> refuse (CLI exit 5, HTTP 409).
  4. **Plan everything first**: recompute the plan with the same planner, inside the lock, from
     committed data only. Rows go to the sink as they are classified, and every write decision
     is spooled to a private temporary file. Nothing is written while planning, because
     PostgreSQL's statistics cannot see uncommitted rows: planning against half-written tables
     produced sequential scans and a 30-minute apply for 200k rows.
  5. **Write** in batches of 500: people, then deletions, then enrolments (each enrolment looks its
     person up by email, so a missing person fails on `NOT NULL` rather than dropping the row).
     Upserts are additionally guarded in SQL (`ON CONFLICT ... DO UPDATE ... WHERE
     stored.source_updated_at <= excluded.source_updated_at AND (...) IS DISTINCT FROM (...)`), so
     even without the lock a stale or identical row could not overwrite anything. If any row
     changed, run `ANALYZE people, enrolments` once and bump `sync_state.revision`.
  6. Insert one `import_runs` audit row (origin cli/api/mcp, file name and sha256, start and finish
     time, counts per action and reason, number removed).
  7. Commit. Any exception rolls back the whole import. The CLI prints its report only after the
     commit, so a failed apply never leaves half a report on stdout.
* **Idempotency**: re-applying the same file classifies every row `unchanged` (or the same
  skip/conflict as before), issues no UPDATE that changes a row, bumps nothing, and leaves
  `updated_at` untouched. The only write is the append-only `import_runs` audit record.

### 6.1 Preview tokens

`token = base64url(json{sha256, revision, exp}) . "." . base64url(HMAC-SHA256(APP_SECRET, payload))`

* `sha256`: hash of the file bytes. Apply recomputes it; a different file -> refused.
* `revision`: `sync_state.revision` at preview time (0 when the schema does not exist).
  If it changed, the database moved on since the preview -> refused, preview again.
* `exp`: expiry (default 30 minutes).

The HTTP API requires a token on apply. MCP `apply_import` requires one. The CLI `import`
without `--dry-run` computes and applies in one step (it previews inside the lock).

## 7. Schema (`php bin/sync create-schema`, idempotent)

```sql
people(id bigserial pk, email text unique not null, first_name text not null,
       last_name text not null, source_updated_at timestamptz not null,
       created_at timestamptz not null default now(), updated_at timestamptz not null default now())
enrolments(id bigserial pk, person_id bigint not null references people(id),
       course_code text not null, role text not null check (role in ('student','teacher','assistant')),
       starts_at timestamptz not null, ends_at timestamptz not null,
       status text not null check (status in ('active','suspended')),
       source_updated_at timestamptz not null,
       created_at ..., updated_at ...,
       unique (person_id, course_code), check (ends_at >= starts_at))
import_runs(id bigserial pk, started_at timestamptz, finished_at timestamptz, origin text,
       file_name text, file_sha256 text, counts jsonb, removed int)   -- one row per successful apply
sync_state(id int pk check (id = 1), revision bigint not null)
```

## 8. CLI

```
php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<path>]
php bin/sync create-schema
```

* `--format` defaults to `text`; `--format json` and `--format=json` both work.
* JSON is exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}`: compact, keys in
  that order, rows in file order, one trailing newline, written as a stream. Without `--dry-run`
  the same shape reports what was applied.
* Text: a summary (counts per action and reason, removals), then one line per row that is not
  `create`/`unchanged` with its line, physical line, action, reason and message, then removals.
* `--rejects=<path>` writes the rejects CSV (8.1) as well.
* stdout carries only the report; progress, warnings and errors go to stderr. No stack traces
  for expected errors.
* Exit codes: `0` completed (even if some rows were rejected), `2` invalid arguments,
  `3` file error (missing, unreadable, empty, malformed CSV, missing columns, no valid rows on apply),
  `4` database error, `5` concurrent import / outdated preview, `1` unexpected.

### 8.1 rejects.csv

All `skip` and `conflict` rows: the original header and raw values, then `line`, `physical_line`,
`action`, `reason`, `message`. UTF-8 with BOM (so Excel opens it correctly), every field quoted.
Cells that start with `=`, `+`, `-`, `@`, tab or CR are prefixed with `'` to prevent formula
injection when opened in a spreadsheet.

## 9. HTTP API (JSON, `/api` prefix)

| method + path | purpose |
|---|---|
| `GET /api/health` | `{"status":"ok","database":"ok"}` |
| `POST /api/imports` (multipart, field `file`) | upload + preview. 201 `ImportPreview` |
| `GET /api/imports/{id}` | `ImportPreview` again |
| `GET /api/imports/{id}/rows?action=&reason=&q=&offset=0&limit=50` | `{"total":n,"offset":0,"limit":50,"rows":[PreviewRow]}` |
| `GET /api/imports/{id}/removals?offset=0&limit=50` | `{"total":n,"offset":0,"limit":50,"rows":[{email,course_code,role}]}`, ordered by email, course_code |
| `GET /api/imports/{id}/rejects.csv` | the rejects CSV, `Content-Disposition: attachment; filename="rejects.csv"` |
| `POST /api/imports/{id}/apply` body `{"token":"..."}` | 200 `ApplyResult`; 409 lock busy / outdated or expired preview; 422 no valid rows |

Filters: `action` and `reason` take one value each and combine with AND; `q` is a case-insensitive
substring match on email or course_code. `limit` is capped at 500.

Errors are always `{"error":{"code":"...","message":"..."}}` with these codes:

| HTTP | code | when |
|---|---|---|
| 400 | `invalid_request` | missing upload field, bad query parameter, malformed JSON body |
| 404 | `not_found` | unknown route or import id |
| 409 | `import_locked` | another import is being applied |
| 409 | `preview_outdated` | the database changed since this preview, or the file differs from the token's |
| 409 | `preview_expired` | the token's expiry passed |
| 409 | `already_applied` | this preview was already applied |
| 413 | `file_too_large` | upload exceeds the configured limit |
| 422 | `invalid_file` | missing/empty/unreadable file, malformed CSV, missing required column |
| 422 | `no_valid_rows` | apply refused because the file has no valid rows |
| 422 | `invalid_token` | token missing, malformed or signature invalid |
| 500 | `internal_error` | anything unexpected (details go to the server log, not the response) |
| 503 | `database_unavailable` | the database cannot be reached |

```ts
type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
type Reason = 'ok' | 'invalid_email' | 'missing_field' | 'bad_date' | 'ends_before_start'
            | 'role_conflict_in_file' | 'stale_source' | 'duplicate_in_file';
interface ImportPreview {
  id: string; file_name: string; file_sha256: string; created_at: string;
  total_rows: number;
  counts: { actions: Record<Action, number>; reasons: Record<Reason, number> };
  removals: number; token: string; token_expires_at: string;
  status: 'previewed' | 'applied'; result: ApplyResult | null;
}
interface Change { field: string; from: string | null; to: string | null }
interface PreviewRow {
  line: number; physical_line: number; action: Action; reason: Reason; message: string | null;
  email: string | null; course_code: string | null; role: string | null;
  changes: Change[];             // for create: every field with from = null
}
interface ApplyResult {
  run_id: number; applied_at: string; total_rows: number;
  counts: { actions: Record<Action, number>; reasons: Record<Reason, number> };
  removed: number;
}
interface ApiError { error: { code: string; message: string } }
```

Uploads and preview results live under `STORAGE_DIR/imports/<id>/` (`upload.csv`, `preview.json`,
`rows.ndjson`); they are not database writes. Filters and pagination stream `rows.ndjson`.
The API is unauthenticated and meant for local/trusted use (see DECISIONS.md).

## 10. MCP server (stdio)

`php bin/mcp` speaks JSON-RPC 2.0 over stdio (MCP protocol version `2025-06-18`): `initialize`,
`notifications/initialized`, `tools/list`, `tools/call`, `ping`. Two tools:

* `preview_import {file_path}` -> counts per action and reason, removal count, up to 50 rows that need attention (skip, conflict, update) with messages and changes, and a token.
* `apply_import {file_path, token}` -> refused unless the token was issued by `preview_import`
  for a file with the same sha256 and the database has not changed since. Returns `ApplyResult`.

stdout carries only protocol messages; logs go to stderr.

## 11. Configuration (environment variables)

`DB_HOST`, `DB_PORT` (5432), `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `APP_SECRET`, `STORAGE_DIR` (`var`),
`IMPORT_LOCK_TIMEOUT` (10), `PREVIEW_TOKEN_TTL` (1800), `MAX_FUTURE_SKEW` (86400 seconds). Missing DB settings are a configuration
error with a clear message; nothing is hard-coded.
