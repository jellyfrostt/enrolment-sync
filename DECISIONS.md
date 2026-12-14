# Decisions

Every place where the brief left room for two reasonable implementations, what I chose, and
why. The resulting rules are specified precisely in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md);
this file is the reasoning. Where the brief is inconsistent, I say so.

Guiding principle: **when in doubt, never lose or overwrite data silently, and make every
decision visible in the preview.** A row that is rejected is cheap to fix and re-import; a
wrong write is expensive to notice.

---

## 1. Source of truth, staleness and removals

### 1.1 Enrolments in the database that are missing from the file
*Brief:* "after an import, the database must match the file."
*Ambiguity:* delete them, keep them, or mark them? The JSON shape `{"rows":[...]}` has no place
for them, because they have no line.
*Decision:* **they are deleted on apply**, which is the literal reading of the rule. Because deletion
is the riskiest thing the tool does, it is guarded:
- An enrolment is protected if **any** row in the file, valid or not, normalises to its
  (email, course) key. A bad date, role or name in a row must not delete the enrolment that row
  was meant to update. The limit: if the email or course code itself is garbled (`mailto:` in
  front, a typo in the address), the row names a different enrolment and cannot protect the
  stored one. Guessing which stored record a garbled key "meant" would be worse, so such removals
  are simply listed in the preview for a human to see.
- Apply refuses to run when **no row can be applied**: invalid rows and rows in a role conflict
  do not count. A broken export, or one where every row conflicts, must not wipe the database.
- Removals are listed in the text report, the API preview and the UI before anything is written.
  They are intentionally **not** in the CLI JSON, whose shape is fixed by the brief.
*Inconsistency noted:* "files come from several exporting systems" suggests files might be
partial (one system per file). If that is the case, a per-system scope (for example a `source`
column, or pruning only courses that appear in the file) would be needed. The brief gives no way
to tell systems apart, so I did not invent one.

### 1.2 "File is the source of truth" vs "never overwrite with older data"
These conflict when a file row is older than the stored row. The staleness rule is the more
specific one, so it wins: the row is `skip` / `stale_source` and the stored data is kept. So
"the database matches the file" holds except for rows the preview explicitly marks as stale.

### 1.3 `stale_source` is defined only within the file
The brief defines `stale_source` for a later duplicate in the same file. The reason list is closed,
so I **reuse `stale_source` for "older than the stored record"** (action `skip`). It has the same
meaning (this data is older than data we already trust), and a reviewer reading the JSON will
understand it.

### 1.4 Equal `source_updated_at`, different data
"Older" means strictly older. With equal timestamps the file wins (`update`), because the file is
the source of truth. Importing the same file twice still changes nothing.

### 1.5 Older timestamp but identical data
Classified as `unchanged`, not `stale_source`. Nothing would be written either way, and
"unchanged" is the less alarming, more accurate description. `stale_source` is kept for rows
whose data differs from what is stored and loses to it, because those are the rows a human
should look at.

### 1.6 Same data, newer timestamp
Classified as **`update`** (its only change is `source_updated_at`). The stored watermark must
advance. Otherwise this sequence goes wrong: stored at t5, then a file at t7 with the same data
(watermark not advanced), then a file at t6 with *different* data would be applied even though
it is older than data we have already seen. Calling it "unchanged" while writing would also be
dishonest.

### 1.7 What "unchanged" compares
These are compared after normalisation:
- role, starts_at, ends_at, status, source_updated_at (UTC instants, microsecond precision);
- first_name and last_name, for the row that supplies the person's name (see 2.2).

These are not compared: raw spelling of the email (only its normalised form identifies the
person) and the unknown `notes` column.

## 2. Identity

### 2.1 What identifies an enrolment
The duplicate rule groups by (email, course, role), but `role_conflict_in_file` says one person
should not have two roles in one course. So an enrolment is identified by **(person, course)**
and role is an attribute. A file that changes someone's role is an `update`, not a create plus a
leftover old row, which would break "the database matches the file". (Moodle itself allows several
roles per course; this tool's rules do not, so I followed the rules.)

### 2.2 One person, different names in different rows
The sample has this case: `user15@example.com` is "John Doe" and `USER15@EXAMPLE.COM` is
"Wiremu Garcia". Names belong to the person, not to the enrolment. The name is taken from the
person's row with the **greatest `source_updated_at`** (ties: earliest line) among the rows that
reach the database comparison: valid, not in a role conflict, and first of their course. Skipped
and conflicting rows never set a name. In the sample both user15 rows are conflicts, so neither
name is stored.

The person has **its own watermark** (`people.source_updated_at`), separate from each
enrolment's, so newer names are never overwritten by an older row. When a row's enrolment data
is newer but the stored names are newer still, the enrolment is updated and the names are kept;
the row's message says so. When only the names would go back in time, the row is
`skip` / `stale_source`, because nothing of it is applied.

### 2.3 Email normalisation
"Store them normalised" covers the representation, not a guess at the content:
- Done: trim (including non-breaking and zero-width spaces), Unicode NFC, lowercase the whole
  address, decode `xn--` domains so both spellings of an IDN domain are one key.
- Not done: removing dots or `+tags`. These are provider-specific, and merging two real people
  is worse than keeping two records.
- Rejected as `invalid_email`, not repaired: `mailto:`, `Name <a@b>`, two `@`, trailing dots,
  several addresses in one cell. Each is ambiguous enough that a human should look.
- Also rejected, although RFC 5321 allows them: IP-literal domains (`a@[192.0.2.1]`) and
  one-letter top-level domains. Neither occurs in real student or staff addresses, and both are
  typical of a truncated or mangled export.
- Strictly, the local part of an address is case-sensitive (RFC 5321). In practice no SIS or
  LMS treats it that way, and Moodle lowercases emails too.

### 2.4 Display-name normalisation
"Normalise display names" doesn't say how far to go. I do:
- trim, collapse internal whitespace, Unicode NFC, strip control characters;
- change case **only when the whole name is upper case or lower case** (`SOFIA` and `sofia`
  become `Sofia`).

Mixed-case input is kept as given, because automatic casing breaks real names: McDonald,
van der Berg, O'Brien, de la Cruz. Known limitation: `MCDONALD` becomes `Mcdonald`. That is
better than guessing, and the source system should send proper case.

### 2.5 Course codes
Trimmed, internal whitespace collapsed, upper-cased (`cs101` = `CS101`). Punctuation is kept:
`CS-101` stays different from `CS101`, because some institutions really do distinguish them.

## 3. Validation and reason codes

### 3.1 Which fields are required
The brief lists nine columns and doesn't say which are optional. **All nine are required.** The
sample's line 10 (empty `last_name`) reads like a deliberate `missing_field` case. An open-ended
enrolment (no `ends_at`) is realistic, but nothing in the brief allows it, and inventing a meaning
("no end") would hide export bugs.

### 3.2 Several problems in one row
JSON allows one reason per row. I pick it by a fixed precedence,
`missing_field` > `invalid_email` > `bad_date` > `ends_before_start`, and list **every** problem
in the message (UI, text report, rejects.csv), so the person fixing the row sees them all at once.

### 3.3 Invalid values that have no reason code
An unknown role (`lecturer`), an unknown status (`inactive`), or a row with the wrong number of
columns has no matching code, and the list is closed. Inventing codes would break the JSON
contract, so these rows are `skip` / `missing_field`, with a precise message ("unknown role
'lecturer'; expected student, teacher or assistant"). *Inconsistency noted:* the brief asks to
handle "invalid values" but gives no code for them. If I could change the contract, I would add
`invalid_value`.

Role and status are matched case-insensitively (`Student`, ` ACTIVE `). I did not add alias maps
(`editingteacher` to `teacher`), because guessing a role mapping is a policy decision for the
institution.

### 3.4 `ends_at` equal to `starts_at`
Allowed. The code is `ends_before_start`, and equal is not before.

### 3.5 Date-time formats
"ISO-8601, local time, no offset" is the documented format. Files come from several systems, so
I accept the unambiguous ISO-8601 variants:
- a space instead of `T`;
- no seconds;
- fractional seconds;
- date only (= 00:00 local);
- an explicit `Z` or offset, which is honoured as given, because it is unambiguous.

Rejected as `bad_date`: anything locale-dependent (`11/03/2026` could be either 11 March or
3 November; guessing would silently corrupt dates) and impossible values (30 February, 25:00).

### 3.6 Daylight saving in Pacific/Auckland
The brief says local time but does not say what happens at DST changes:
- **Times that do not exist** (spring forward, e.g. 2026-09-27 02:00-02:59) are `bad_date`. PHP
  would silently move them an hour forward; I detect this by converting and converting back.
- **Times that occur twice** (fall back, e.g. 2026-04-05 02:00-02:59) resolve to the **earlier**
  instant (NZDT, +13:00). This is deterministic and documented; the alternative, rejecting them,
  would reject valid data.

All conversion happens in PHP, so one time-zone database is used. Timestamps are stored as UTC
`timestamptz`.

### 3.7 Implausible timestamps
The brief only requires valid ISO-8601. A syntactically valid date can still be clearly wrong, and
with the staleness rule some wrong dates do lasting damage. Two limits, both `bad_date`:
- Timestamps outside 1970-2100 are rejected. Exports use `0001-01-01` / `9999-12-31` as "unknown",
  and two-digit years turn into year 0026. Storing those would be silently wrong.
- `source_updated_at` more than 24 hours in the future (configurable `MAX_FUTURE_SKEW`) is rejected.
  If it were stored, every later, genuine correction of that enrolment would be older than it and
  be skipped as `stale_source` forever. The 24-hour allowance covers clock skew between systems.
`starts_at` and `ends_at` in the future are of course normal and allowed.

### 3.8 Placeholder values
A name made only of punctuation (`-`, `.`, `N/A`-style) is `missing_field`. A real surname such as
"Null" is kept.

### 3.9 `ok` for updates and unchanged rows
The brief defines `ok` as "the row is valid and is created", but `update` and `unchanged` rows
need a reason too. `ok` is the only fitting code, so every accepted row has reason `ok`.

## 4. In-file rules

### 4.1 First occurrence wins, even when a later row is newer
This conflicts with the spirit of "never overwrite with older data". The brief is explicit,
though ("The first occurrence wins and the later row is skipped"), and reviewers check exact
JSON, so I followed it literally. A later row with an equal or newer timestamp gets
`duplicate_in_file`; an older one gets `stale_source`. The UI and rejects.csv say which line won,
so a human can fix the export.

### 4.2 "Earlier row" when there are three or more duplicates
Each later row is compared with the **first occurrence**, the row that wins, not with the row just
before it. Example: t5, t3, t4: both later rows are `stale_source` (older than t5). The
classification describes each row's relation to the data that will actually be kept.

### 4.3 Role conflict vs duplicates
Validation runs first. Then role conflict, on (email, course). Duplicate and stale checks run only
inside groups without a conflict. "Every such row is a conflict" is explicit, so in `student`,
`student`, `teacher` all three rows are conflicts. That includes the second `student`, which would
otherwise be a duplicate. Every row of the group gets the same message, naming each role and the
line where it first appears, so the person fixing the export sees the whole conflict from any
one of its rows.

### 4.4 Normalise before comparing
Duplicate and conflict detection use normalised keys, so `USER15@EXAMPLE.COM` and
`user15@example.com` are the same person (sample lines 15 and 16).

## 5. File structure

### 5.1 What `line` means
"The 1-based data row (header excluded)." A quoted field can contain newlines, and files can
contain blank lines, so the data-row ordinal and the physical line can differ.
- `line` is the data-row ordinal, as the brief defines it.
- Every report also shows `physical_line`, so a human can find the row in an editor.
- Blank records (an empty line, or `,,,,,,,,` as Excel leaves at the end) are not data rows. They
  are not reported and do not use up a number.

### 5.2 Headers
- A header row is required.
- Columns may come in any order, and header names are matched case-insensitively with a small
  documented alias list (`Email Address`, `First Name`, `course`, ...), because exports come from
  several systems.
- Unknown columns, such as the sample's `notes`, are ignored.
- A missing required column is a **file-level** error: nothing is imported, because every row
  would fail the same way and a single clear message is more useful.

### 5.3 Encodings and delimiters
- Handled: UTF-8 with or without BOM, UTF-16 with BOM (Excel "Unicode text"), and Windows-1252
  (older Excel "CSV" on Windows).
- Without a BOM there is no reliable way to tell UTF-8 from Windows-1252 for a whole file, so the
  decision is made **per record**: a record that is valid UTF-8 is UTF-8 (a Windows-1252 text
  with accents is almost never valid UTF-8 by accident), anything else is read as Windows-1252.
  Deciding for the whole file would let one stray byte garble every correct name in it. The
  preview says how many rows were read this way, so a human can check them.
- A BOM is a promise. A file that starts with one but is not valid in that encoding is refused
  as a whole, with the line, rather than guessed at.
- **Corrupt input is never shorter input.** An invalid UTF-16 sequence or a failed read is a file
  error, not the end of the file. Because apply removes enrolments missing from the file, reading
  a file short would delete real data.
- Delimiters `,` `;` tab and `|`, sniffed from the header. Excel's `sep=` line is honoured.
- Backslash is not treated as an escape character, because RFC 4180 doesn't use one and PHP's
  default would corrupt names that contain `\"`.

### 5.4 Malformed CSV
- File-level errors that name the line: an unterminated quote, or a record over 1 MiB, which
  catches a runaway quoted field before it eats memory.
- A row with too few fields, or with extra non-empty fields, is rejected (`missing_field`):
  column alignment can no longer be trusted. Extra fields that are empty are ignored.

## 6. Dry run, apply, concurrency, idempotency

### 6.1 "Reviewers run the dry run against an empty database"
This could mean empty tables or no schema at all, so both work. A dry run runs in a
`READ ONLY` transaction and never creates anything, not even temp tables or log rows. If the schema
is missing, stored state is treated as empty.

### 6.2 Is a whole file applied atomically?
Rejected *rows* are skipped and the valid ones are applied ("reject invalid records", not files).
The apply itself is **one transaction**: it either completes entirely or changes nothing.

### 6.3 "Importing the same file twice must not change anything"
- The second run classifies every row `unchanged` (or the same skip or conflict).
- Updates are guarded with `IS DISTINCT FROM`, so no row is rewritten, `updated_at` doesn't move,
  and the data revision doesn't bump.
- The one thing written is an append-only `import_runs` audit record of the apply. I consider an
  audit trail part of operating the tool, not part of the synchronised data. Only successful
  applies are recorded: a failed apply rolls back as a whole, audit row included, and its error
  goes to the caller and the log instead.

### 6.4 "Two imports at the same time must not corrupt data"
I read "not corrupt" as: no constraint violations, no lost updates, and a final state equal to
some serial order of the imports.
- Applies are serialised with a PostgreSQL transaction-scoped advisory lock. The second import
  waits up to `IMPORT_LOCK_TIMEOUT` seconds, in arrival order, then fails cleanly ("another
  import is running", CLI exit 5, HTTP 409). Failing is better than queueing indefinitely: the
  person who started it learns at once, and the import is safe to retry.
- The test for this runs two **different**, overlapping files at the same time, each removing
  the other's extra enrolments, and checks that the result equals one of the two serial orders.
  It fails when the lock is removed.
- An apply recomputes its plan **inside** the lock, so it works from committed state, not from
  the state it saw when previewing.
- As defence in depth, the upserts are guarded by timestamp in SQL, so even without the lock an
  older row could not overwrite a newer one.
- Previews take no lock.

### 6.5 Preview, then apply
The UI and the MCP server apply only with a **preview token**:
- it is HMAC-signed;
- it is bound to the file's SHA-256 (not its name or path);
- it carries the data revision at preview time, and it expires.

If the file differs, or the database changed since the preview, apply is refused and you must
preview again. That is what "make it obvious what will change before anything is written" needs
when other imports can happen in between.

The CLI keeps the brief's one-step `import` (without `--dry-run` it previews and applies inside
the lock).

## 7. Interfaces

### 7.1 CLI output
- `--format=json` prints exactly the brief's shape, streamed, so 200k rows fit in 128M. The report
  reaches stdout only after the import succeeded, so a failure never leaves half a JSON document
  for a script to misread.
- Logs and errors go to stderr, so stdout stays machine-readable.
- `text` is the default because a human runs the CLI more often than a script does.
- Exit codes are documented in the README:
  - 0: the import ran, even if some rows were rejected; rejected rows are data, not a failure;
  - non-zero: usage, file, database or concurrency problems.
- A missing or malformed environment variable is exit 2, like a bad argument, not 4 ("database
  error"): it is fixed by changing how the command is run, not by looking at the database.
- `--rejects` pointing at the input file is refused. Writing the rejects there would destroy the
  export the user is trying to fix.

### 7.2 rejects.csv
- Contains every `skip` and `conflict` row, with the original header and values plus `_line`,
  `_physical_line`, `_action`, `_reason`, `_message` and `_extra_fields`, so it can be fixed in a
  spreadsheet and re-imported as it is.
- The added columns start with `_` because an export may have its own `line` or `message`
  column. `_extra_fields` keeps values beyond the header's columns, so a misaligned row can be
  repaired without going back to the original file.
- Cells that begin with `=`, `+`, `-`, `@`, tab, CR or LF are prefixed with `'` to prevent
  spreadsheet formula injection. This changes those values; a leading apostrophe is the
  convention spreadsheets themselves use for "this is text".

### 7.3 API security
The brief specifies no authentication, and the tool is described as an internal admin tool, so
the API is unauthenticated and meant to run locally or behind the institution's existing auth.
That is a deliberate scope cut and the first thing I would add for production. Uploads are stored
under a server-generated id. The API never accepts a file path.

## 8. Assumptions I would confirm with the team
- Should removals be scoped (per course, or per exporting system) rather than global? (1.1)
- Should the "first occurrence wins" rule really beat a newer later row? (4.1)
- Is a dedicated reason code for unknown role or status values acceptable? (3.3)
- Should `ends_at` be optional, for open-ended enrolments? (3.1)
