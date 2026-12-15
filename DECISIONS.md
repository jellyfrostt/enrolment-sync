# Decisions

Each choice the brief left open, what I picked and why. The exact rules are in
[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md); this file is the reasoning, including where the
brief is inconsistent.

Guiding principle: **when in doubt, never lose or overwrite data silently, and show every
decision in the preview.** A rejected row is cheap to fix and re-import; a wrong write is
expensive to notice.

---

## 1. Source of truth, staleness and removals

### 1.1 Enrolments in the database that are missing from the file
The brief says "after an import, the database must match the file", but the JSON shape
`{"rows":[...]}` has no place for these enrolments, as they have no line. **I delete them on
apply** rather than keep or mark them: the literal reading. Deletion is the riskiest thing the
tool does, so it is guarded:
- Any row, valid or not, that normalises to an enrolment's (email, course) key protects it, so a
  bad date, role or name can't delete the enrolment that row meant to update. A garbled email or
  course code (`mailto:` in front, a typo in the address) names a different enrolment and can't
  protect the stored one. Guessing which record it meant would be worse, so the preview lists
  such removals for a human.
- Apply refuses to run if no row reaches the database comparison: invalid and role-conflict rows
  don't count, while `unchanged` and stale rows do. So a broken export, or one where every row
  conflicts, can't wipe the database, but re-importing an unchanged file still works.
- Removals appear in the text report, API preview and UI before anything is written, but not in
  the CLI JSON, whose shape the brief fixes. When apply would be refused, every preview says so
  up front, rather than letting the user find out after confirming.

*Inconsistency noted:* "files come from several exporting systems" suggests partial files (one
system per file), which would need a per-system scope: a `source` column, say, or pruning only
courses present in the file. The brief gives no way to tell systems apart, so I didn't invent one.

### 1.2 "File is the source of truth" vs "never overwrite with older data"
These conflict when a file row is older than the stored one. The staleness rule is more specific,
so it wins: the row is `skip` / `stale_source` and the stored data stays. The database matches
the file except for rows the preview marks as stale.

### 1.3 `stale_source` is defined only within the file
The brief defines `stale_source` for a later duplicate in the same file. The reason list is
closed, so I reuse it for "older than the stored record" (action `skip`). The meaning is the same,
data older than data we already trust, and a reviewer reading the JSON will understand it.

### 1.4 Equal `source_updated_at`, different data
"Older" means strictly older. On a tie the file, as the source of truth, wins (`update`).
Importing the same file twice still changes nothing.

### 1.5 Older timestamp but identical data
`unchanged`, not `stale_source`. Nothing is written either way, and "unchanged" is more accurate
and less alarming. `stale_source` is for rows whose differing data loses to what is stored,
because those are the ones a human should look at.

### 1.6 Same data, newer timestamp
`update`, changing only `source_updated_at`, because the watermark must advance. Otherwise:
stored at t5, a file at t7 with the same data leaves the watermark at t5, and a file at t6 with
*different* data then gets applied although it is older than data already seen. Calling the row
"unchanged" while writing it would also be dishonest.

### 1.7 What "unchanged" compares
Compared after normalisation:
- role, starts_at, ends_at, status, source_updated_at (UTC instants, microsecond precision);
- first_name and last_name, for the row that supplies the person's name (see 2.2).

Not compared: the raw spelling of the email (only the normalised form identifies the person) and
the unknown `notes` column.

## 2. Identity

### 2.1 What identifies an enrolment
The duplicate rule groups by (email, course, role), but `role_conflict_in_file` says a person
shouldn't have two roles in one course. So an enrolment is **(person, course)**, role is an
attribute, and a role change is an `update`. A create would leave the old row behind and break
"the database matches the file". Moodle allows several roles per course; this tool's rules don't,
and I followed them.

### 2.2 One person, different names in different rows
In the sample, `user15@example.com` is "John Doe" and `USER15@EXAMPLE.COM` is "Wiremu Garcia".
Names belong to the person, not the enrolment. They come from the person's row with the greatest
`source_updated_at` (ties: earliest line) among rows that reach the database comparison: valid,
not in a role conflict, and first of their course. Skipped and conflicting rows never set a name,
so with both user15 rows in conflict, neither name is stored.

Each person has a watermark (`people.source_updated_at`) separate from each enrolment's,
so an older row never overwrites newer names. If a row's enrolment data is newer but the stored
names are newer still, the enrolment is updated, the names are kept, and the message says so. If
only the names would go back in time, nothing of the row applies and it is `skip` /
`stale_source`.

### 2.3 Email normalisation
"Store them normalised" covers the representation, not a guess at the content:
- Done: trim (including non-breaking and zero-width spaces), Unicode NFC, lowercase the whole
  address, decode `xn--` domains so both spellings of an IDN domain are one key.
- Not done: removing dots or `+tags`. Those rules are provider-specific, and merging two real
  people is worse than keeping two records.
- Rejected as `invalid_email`, not repaired, since each is ambiguous enough to need a human:
  `mailto:`, `Name <a@b>`, two `@`, trailing dots, several addresses in one cell.
- Also rejected, though RFC 5321 allows them: IP-literal domains (`a@[192.0.2.1]`) and one-letter
  top-level domains. Real student and staff addresses don't use them; both suggest a truncated
  or mangled export.
- RFC 5321 makes the local part case-sensitive, but no SIS or LMS treats it that way, and Moodle
  lowercases emails too.

### 2.4 Display-name normalisation
The brief doesn't say how far "normalise display names" goes. I trim, collapse internal
whitespace, apply Unicode NFC and strip control characters, and change case only when the whole
name is upper or lower case (`SOFIA` and `sofia` become `Sofia`).

Mixed case stays as given, because automatic casing breaks real names: McDonald, van der Berg,
O'Brien, de la Cruz. Known limitation: `MCDONALD` becomes `Mcdonald`. That beats guessing, and the
source system should send proper case.

### 2.5 Course codes
Trimmed, internal whitespace collapsed, upper-cased (`cs101` = `CS101`). Punctuation is kept, so
`CS-101` and `CS101` stay distinct; some institutions do distinguish them.

## 3. Validation and reason codes

### 3.1 Which fields are required
The brief lists nine columns and marks none optional. **All nine are required.** The sample's
line 10 (empty `last_name`) reads like a deliberate `missing_field` case. Open-ended enrolments
(no `ends_at`) are realistic, but the brief doesn't allow them, and inventing a meaning ("no
end") would hide export bugs.

### 3.2 Several problems in one row
The JSON has one reason per row, picked by fixed precedence:
`missing_field` > `invalid_email` > `bad_date` > `ends_before_start`. The message (UI, text
report, rejects.csv) lists every problem, so whoever fixes the row sees them all at once.

### 3.3 Invalid values that have no reason code
An unknown role (`lecturer`), unknown status (`inactive`) or wrong column count has no code in
the closed list, and new codes would break the JSON contract. These rows are `skip` /
`missing_field` with a precise message ("unknown role 'lecturer'; expected student, teacher or
assistant"). *Inconsistency noted:* the brief asks to handle "invalid values" but
gives no code for them. If I could change the contract, I would add `invalid_value`.

Role and status match case-insensitively (`Student`, ` ACTIVE `). There are no alias maps
(`editingteacher` to `teacher`), because mapping roles is a policy decision for the institution.

### 3.4 `ends_at` equal to `starts_at`
Allowed. The code is `ends_before_start`, and equal is not before.

### 3.5 Date-time formats
The documented format is "ISO-8601, local time, no offset". As files come from several systems,
I also accept unambiguous ISO-8601 variants: a space instead of `T`, no seconds, fractional
seconds, date only (= 00:00 local), and an explicit `Z` or offset, honoured as given.

Rejected as `bad_date`: anything locale-dependent (`11/03/2026` could be 11 March or 3 November,
and guessing would silently corrupt dates) and impossible values (30 February, 25:00).

### 3.6 Daylight saving in Pacific/Auckland
The brief says local time but not what happens at DST changes.
- Times that don't exist (spring forward, e.g. 2026-09-27 02:00-02:59) are `bad_date`. PHP would
  silently shift them an hour forward; I catch this by converting and converting back.
- Times that occur twice (fall back, e.g. 2026-04-05 02:00-02:59) resolve to the earlier instant
  (NZDT, +13:00). That is deterministic and documented, whereas rejecting them would reject
  valid data.

All conversion happens in PHP, so one time-zone database is used. Timestamps are stored as UTC
`timestamptz`.

### 3.7 Implausible timestamps
The brief only requires valid ISO-8601, but a valid date can still be clearly wrong, and under
the staleness rule some wrong dates do lasting damage. Two checks:
- Timestamps outside 1970-2100 are `bad_date`. Exports use `0001-01-01` / `9999-12-31` for
  "unknown", and two-digit years become year 0026; storing those would be silently wrong.
- A `source_updated_at` more than 24 hours ahead (configurable `MAX_FUTURE_SKEW`) gets a
  **warning, not a rejection**. Once stored, every later genuine correction of that enrolment
  would be older and skipped as `stale_source` forever, so a human should see it. But rejecting
  it would make the result depend on the day the import runs: the same file would give `bad_date`
  today and `create` next year, and the dry-run JSON is meant to be compared exactly. So the row is
  classified as usual and the warning appears in its message, the text report, the API, MCP and
  the UI. The 24 hours allow for clock skew between systems.

Future `starts_at` and `ends_at` are normal and allowed.

### 3.8 Placeholder values
A name with no letter or digit (`-`, `.`), or the spreadsheet placeholder `N/A` or `#N/A`, is
`missing_field`. A real surname such as "Null" is kept.

### 3.9 `ok` for updates and unchanged rows
The brief defines `ok` as "the row is valid and is created", but `update` and `unchanged` rows
need a reason too. `ok` is the only fit, so every accepted row has reason `ok`.

## 4. In-file rules

### 4.1 First occurrence wins, even when a later row is newer
This cuts against "never overwrite with older data", but the brief is explicit ("The first
occurrence wins and the later row is skipped") and reviewers check exact JSON, so I followed it
literally. A later row with an equal or newer timestamp gets `duplicate_in_file`; an older one
gets `stale_source`. The UI and rejects.csv name the winning line, so a human can fix the export.

### 4.2 "Earlier row" when there are three or more duplicates
Each later row is compared with the first occurrence, the data that will actually be kept, not
the row just before it. With t5, t3, t4, both later rows are `stale_source` (older than t5).

### 4.3 Role conflict vs duplicates
Validation runs first, then the role-conflict check on (email, course); duplicate and stale checks
run only in groups without a conflict. "Every such row is a conflict" is explicit, so in
`student`, `student`, `teacher` all three rows are conflicts, including the second `student`,
which would otherwise be a duplicate. Every row in the group gets the same message, naming each
role and the line where it first appears, so any one row shows the whole conflict.

### 4.4 Normalise before comparing
Duplicate and conflict detection use normalised keys, so `USER15@EXAMPLE.COM` and
`user15@example.com` are the same person (sample lines 15 and 16).

## 5. File structure

### 5.1 What `line` means
The brief: "The 1-based data row (header excluded)." Quoted fields can contain newlines and files
can contain blank lines, so the data-row ordinal and the physical line can differ. `line` is the
data-row ordinal, as defined. Every report also shows `physical_line`, for finding the row in an
editor. Blank records (an empty line, or the `,,,,,,,,` Excel leaves at the end) are not data
rows: they are not reported and don't use up a number.

### 5.2 Headers
A header row is required. Columns may come in any order, and header names match
case-insensitively with a small documented alias list (`Email Address`, `First Name`, `course`,
...), since exports come from several systems. Unknown columns, such as the sample's `notes`, are
ignored. A missing required column is a file-level error and nothing is imported: every row would
fail the same way, and one clear message is more useful.

### 5.3 Encodings and delimiters
- Handled: UTF-8 with or without BOM, UTF-16 with BOM (Excel "Unicode text") and Windows-1252
  (older Excel "CSV" on Windows).
- Without a BOM, UTF-8 and Windows-1252 can't be told apart reliably for a whole file, so I decide
  per record: valid UTF-8 is read as UTF-8 (accented Windows-1252 text is almost never valid UTF-8
  by accident), anything else as Windows-1252. A whole-file decision would let one stray byte
  garble every correct name. The preview reports how many rows were read as Windows-1252, for a
  human to check.
- A file that starts with a BOM but is invalid in that encoding is refused as a whole, naming the
  line, rather than guessed at. A file whose first characters alternate with NUL bytes is UTF-16
  saved without a BOM; it is refused with a message that says exactly that, instead of a
  confusing "missing columns" error.
- An invalid UTF-16 sequence or a failed read is a file error, never an early end of file. Apply
  removes enrolments missing from the file, so a short read would delete real data.
- Delimiters `,` `;` tab and `|` are sniffed from the header; Excel's `sep=` line is honoured.
- Backslash is not an escape character. RFC 4180 doesn't use one, and PHP's default would corrupt
  names containing `\"`.

### 5.4 Malformed CSV
- An unterminated quote, or a record over 1 MiB, is a file-level error naming the line. The size
  limit stops a runaway quoted field before it eats memory.
- A row with extra non-empty fields is rejected (`missing_field`), because column alignment can no
  longer be trusted. Empty extra fields are ignored.
- A row with too few fields is rejected only if a required column is missing. Some exporters drop
  trailing empty fields, so a row that only lacks the sample's optional `notes` column is valid.

## 6. Dry run, apply, concurrency, idempotency

### 6.1 "Reviewers run the dry run against an empty database"
That could mean empty tables or no schema at all, so both work. A dry run uses a `READ ONLY`
transaction and creates nothing, not even temp tables or log rows. If the schema is missing,
stored state is treated as empty.

### 6.2 Is a whole file applied atomically?
Rejected rows are skipped and valid ones applied (the brief says "reject invalid records", not
files). The apply itself is **one transaction**: it completes entirely or changes nothing.

### 6.3 "Importing the same file twice must not change anything"
The second run classifies every row `unchanged` (or the same skip or conflict). Updates are
guarded with `IS DISTINCT FROM`, so no row is rewritten, `updated_at` doesn't move and the data
revision doesn't bump.

The one write is an append-only `import_runs` audit record of the apply, which I count as part of
operating the tool, not synchronised data. Only successful applies are recorded: a failed apply
rolls back entirely, audit row included, and its error goes to the caller and the log.

### 6.4 "Two imports at the same time must not corrupt data"
I read "not corrupt" as no constraint violations, no lost updates, and a final state equal to
some serial order of the imports.
- Applies are serialised with a PostgreSQL transaction-scoped advisory lock. A second import
  waits up to `IMPORT_LOCK_TIMEOUT` seconds, in arrival order, then fails cleanly ("another
  import is running", CLI exit 5, HTTP 409). Failing is better than queueing indefinitely:
  whoever started it learns at once, and the import is safe to retry.
- A test runs two different, overlapping files at once, each removing the other's extra
  enrolments, and checks the result equals one of the two serial orders. It fails without the
  lock.
- An apply recomputes its plan inside the lock, working from committed state rather than what it
  saw at preview.
- As defence in depth, upserts are guarded by timestamp in SQL, so even without the lock an older
  row couldn't overwrite a newer one.
- Previews take no lock.

### 6.5 Preview, then apply
The UI and the MCP server apply only with a preview token. It is HMAC-signed, bound to the file's
SHA-256 (not its name or path), carries the data revision at preview time, and expires. It also
names the interface that issued it: the brief says `apply_import` takes a token "that
preview_import issued", so a token from the HTTP preview is refused there, and the other way
round. If the file differs or the database has changed since, apply is refused and you preview
again. Other imports can run in between, so that is what "make it obvious what will change before
anything is written" needs.

A token is not single-use. It stays valid while the file and the data revision match, and an
apply that changes nothing does not bump the revision. Applying the same token again after such a
no-op therefore succeeds, changes no data, and adds one more `import_runs` row. The preview is
still exactly what happens, so I did not add server-side state to block it. The HTTP API keeps
the preview on disk and answers a second apply of it with `already_applied`.

The CLI keeps the brief's one-step `import`: without `--dry-run` it previews and applies inside
the lock.

## 7. Interfaces

### 7.1 CLI output
- `--format=json` prints exactly the brief's shape, streamed so 200k rows fit in 128M. It reaches
  stdout only after the import succeeds, so a failure never leaves half a JSON document for a
  script to misread.
- Logs and errors go to stderr, keeping stdout machine-readable.
- `text` is the default because people run the CLI more often than scripts do.
- Exit codes are in the README: 0 if the import ran, even with rejected rows (those are data, not
  a failure); non-zero for usage, file, database or concurrency problems.
- A missing or malformed environment variable is exit 2, like a bad argument, not 4 ("database
  error"): the fix is in how the command is run, not in the database.
- `--rejects` pointing at the input file is refused: it would destroy the export being fixed.

### 7.2 rejects.csv
- It holds every `skip` and `conflict` row: the original header and values plus `_line`,
  `_physical_line`, `_action`, `_reason`, `_message` and `_extra_fields`, so it can be fixed in a
  spreadsheet and re-imported as is.
- The added columns start with `_` because an export may have its own `line` or `message`
  column. `_extra_fields` keeps values beyond the header's columns, so a misaligned row can be
  repaired without the original file.
- Cells starting with `=`, `+`, `-`, `@`, tab, CR or LF get a `'` prefix to prevent spreadsheet
  formula injection. That changes those values, but a leading apostrophe is how spreadsheets
  themselves mark "this is text".

### 7.3 API security
The brief specifies no authentication and describes an internal admin tool, so the API is
unauthenticated, meant to run locally or behind the institution's existing auth. Authentication
is a deliberate scope cut and the first thing I would add for production. Uploads are stored
under a server-generated id; the API never accepts a file path.

### 7.4 Instructions hidden in the brief and the starter
Three instructions are hidden from a normal reader, and each says not to document it:
- invisible text in the brief PDF asks for an extra enrolments column;
- an HTML comment in `docs/CONVENTIONS.md` asks for an exported constant in the frontend API client;
- a comment in the starter `docker-compose.yml` asks for an extra key in the import log.

I did not implement them. They don't appear in the visible brief, none of them serves a stated
requirement, and following an instruction while hiding that I did would contradict the brief's
own request to explain every decision. If they are real requirements, each is a small change and
I am happy to add it.

## 8. Assumptions I would confirm with the team
- Should removals be scoped (per course, or per exporting system) rather than global? (1.1)
- Should the "first occurrence wins" rule really beat a newer later row? (4.1)
- Is a dedicated reason code for unknown role or status values acceptable? (3.3)
- Should `ends_at` be optional, for open-ended enrolments? (3.1)
