# AI usage

I used AI heavily: Claude Code (Anthropic's coding agent) throughout, as a pair programmer and to
run several sub-agents in parallel, each with a narrow written brief.

## How the work was split

| stage | what AI did | what I did / how it was checked |
|---|---|---|
| Reading the brief | Listed every ambiguity and requirement in the brief and sample file | I decided each one (reasons in `DECISIONS.md`) |
| Design | An analysis agent reviewed my first design before any code was written | I wrote `docs/ARCHITECTURE.md`, the contract every later agent had to follow |
| Implementation | Separate agents built the core, web UI, HTTP API and MCP server against that contract, each with its own test database | Agents worked test-first. After every merge I re-ran the full suite, PHPStan and PHPCS, and checked the sample output by hand |
| Review | Two independent agents attacked the finished core: one read the code (white-box), one only ran the CLI and API with hostile files (black-box) | Neither saw the authors' reasoning. Every finding needed a reproduction |
| Fixes | Two fix agents; each fix has a test that failed before it, as `docs/CONVENTIONS.md` asks | I re-verified the results and updated the docs to match the final code |

Where the brief is ambiguous, the rule in `DECISIONS.md` is a choice I made and can defend. AI made
sure no ambiguity was missed and every rule was tested.

## Keeping a human in the loop

AI did most of the typing. These checkpoints stayed with me, and work did not move past one
without me:

| checkpoint | what I did | why it stays human |
|---|---|---|
| Rules | Decided each ambiguity in the brief and wrote the contract (`docs/ARCHITECTURE.md`) before any implementation started | Whether to delete, reject or warn is a product decision. An agent picks something plausible and moves on |
| Briefs | Gave each agent a narrow brief: the goal, the contract, what it must not touch, and how to prove the result | A tight brief is the cheapest control over what comes back |
| Stop and ask | Agents had to ask instead of choose when something fell outside the contract. Two examples: timestamps in the future (I chose to warn, not reject) and instructions hidden in the brief (I chose to note them in `DECISIONS.md` 7.4, not follow them) | Those answers change behaviour that a reviewer will judge |
| Merge | Nothing was merged on an agent's word that tests passed. The full suite, PHPStan and PHPCS were re-run on my stack after every merge | "All tests pass" from an agent is a claim until it is re-run |
| Hands-on | I ran the sample through the CLI and checked the output against the brief, used the UI in a real browser, and drove the MCP server from a real MCP client | Tests check what their author thought of. These runs found the problems in case 4 below that the tests missed |
| Outward actions | Publishing the repository and anything outside my machine needed my explicit go-ahead | These cannot be undone |

## Evaluation rubric

Every piece of AI output, whether code, test or document, was judged on the same five questions.
A "no" on any of them sent it back.

| # | question | how it was checked | an output it rejected |
|---|---|---|---|
| 1 | Does it do what the brief and `ARCHITECTURE.md` say? | A test named after the rule, and the sample's CLI output compared by hand with the brief's example | The first concurrency test, which passed with the lock removed (case 4 below) |
| 2 | Is it proven, not just claimed? | A fix needs a test that failed before it. Results re-run by me, not taken from the agent's report | The 200,000-row test that measured an easy file shape (case 2 below) |
| 3 | Can it lose or overwrite data that the preview did not show? | Asked of every change to reading, planning or apply, and attacked by the black-box tester | The UTF-16 reader that deleted 547 enrolments (case 3 below) |
| 4 | Does it work the way a user meets it? | A clean clone with `docker compose up`, a real browser and a real MCP client, not only unit tests | The slow first start and the raw field name in the UI (case 4 below) |
| 5 | Can I explain it without the agent's notes? | If not, it was simplified or removed | The extra `ANALYZE` that changed nothing (case 4 below) |

## Where AI was wrong, and how it was noticed

### 1. The first design could not work for the dry run

My first plan, AI-assisted, loaded the CSV into a PostgreSQL temporary staging table and
classified rows in SQL. The independent analysis agent pointed out that the dry run must use a
`READ ONLY` transaction, where PostgreSQL refuses `CREATE TEMP TABLE`, so the plan would either
fail or quietly lose the read-only guarantee. The design became a two-pass streaming planner in
PHP (`src/Import/Planner.php`).

*Noticed by:* asking a second agent to look for flaws in the plan before any code existed.

### 2. A passing performance test that measured the wrong thing

The core agent's 200,000-row memory test passed: 47 MiB peak, apply in 56 seconds. The black-box
tester generated a more realistic file (66,667 people with 3 courses each), and its apply took 27
minutes.

`EXPLAIN (ANALYZE)` on the apply's own connection showed why. Rows were written chunk by chunk in
one open transaction, and PostgreSQL's planner statistics cannot see uncommitted rows, so it
planned as if the tables were empty: sequential scans for foreign-key checks, and a hash join
estimated at 21 million rows per chunk. Now everything is planned first from committed data, then
written in phases with one `ANALYZE` at the end. The same file applies in 54 seconds, and the
memory suite includes that file shape.

*Noticed by:* the black-box tester choosing its own data instead of reusing the author's
generator.

### 3. A bad UTF-16 byte silently deleted enrolments

The reader treated a failed read as end-of-file. One invalid byte sequence in a UTF-16 file
stopped the decoder, so a 2,000-row file was read as 1,453 rows, and applying it **removed the 547
enrolments it no longer "contained"**. Both reviewers found it independently; the black-box tester
reproduced the data loss end to end. Invalid UTF-16 is now a file error, and any failed read is an
error instead of end-of-file.

*Noticed by:* the reviewers asking "what happens if the file is shorter than it looks?", given
that apply deletes whatever is missing.

### 4. Smaller things AI got wrong

- The first concurrency test imported the same file twice, so it would have passed without any
  lock. Its replacement did fail without the lock, but because of a `CREATE TABLE` race, not the
  state check. The test now uses two different overlapping files and fails 3 out of 3 times with
  the lock removed.
- Every test passed, yet `docker compose up` from a fresh clone never started the UI: the first
  `composer install` outlasted the API's healthcheck. Over HTTP, a 200,000-row preview hit PHP's
  30-second limit. Neither was visible locally, because my stack already had `vendor/` and the
  memory tests only exercised the CLI. A final requirements audit that started from a clean clone
  found both. A last clean-clone run on the deadline day, made while another test was loading the
  disk, found a third: unzipping one package into the bind-mounted `vendor/` passed Composer's
  300-second process timeout and stopped the API. That timeout is now off in compose.
- An agent added an extra `ANALYZE` between write phases on a theory about cached foreign-key
  plans. It made no measurable difference (51.7 s vs 52.8 s) and was removed.
- While writing the failing test for "`--rejects` may overwrite the input file", an agent pointed
  it at `sample/enrolments_sample.csv` and overwrote the sample: the very bug it was fixing.
  `git status` showed it; the file was restored, the test now uses a temporary copy, and I
  checked the sample's hash against the original starter.
- One commit message says existing databases keep the dropped `import_runs` columns harmlessly.
  They do not: those columns are `NOT NULL` without a default. Git history is not rewritten, so
  the correction is here.
- A tester's bug report ("an update hides its change") did not reproduce as described.
  Investigating it turned up a related real gap, now fixed: the person's watermark was written but
  not listed. The UI was not updated to match. Until a browser walkthrough on the last day it
  showed that row as the raw field name with a UTC time; it now has a label and Auckland time. The
  same walkthrough found that Vite in compose never reloaded edits made on a Windows host, because
  the bind mount sends no file events; it now polls.
- Two PHP behaviours were assumed at first: PHP resolves the repeated hour at the end of daylight
  saving to the *later* instant (our rule is the earlier one), and `iconv`'s Windows-1252 filter
  silently drops byte `0x81`. Probing PHP directly caught both before any code relied on them.

## What I would do differently

The most valuable AI use was independent agents reviewing other agents' work without access to
the author's reasoning. That is how cases 1 to 3 were found; the authors' own tests missed them.
Next time I would start the black-box tester as soon as the CLI worked, not after the core was
finished.
