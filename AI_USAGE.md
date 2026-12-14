# AI usage

I used AI heavily on this project, and I want to be specific about how. I used **Claude Code**
(Anthropic's coding agent) throughout: as a pair programmer, and to run several sub-agents in
parallel, each with a narrow written brief.

## How the work was split

| stage | what AI did | what I did / how it was checked |
|---|---|---|
| Reading the brief | Listed every ambiguity and requirement in the brief and the sample file | Decided each one; the decisions and reasons are in `DECISIONS.md` |
| Design | An analysis agent reviewed my first design before any code was written | I wrote `docs/ARCHITECTURE.md` as the contract that every later agent had to follow |
| Implementation | Separate agents built the core, the web UI, the HTTP API and the MCP server against that contract, each with its own test database | Each agent worked test-first; I re-ran the full suite, PHPStan and PHPCS myself after every merge, and checked the sample output by hand |
| Review | Two independent agents attacked the finished core. One read the code (white-box); the other only ran the CLI and API with hostile files (black-box) | Neither saw the authors' reasoning, only the code or the running tool. Every finding had to come with a reproduction |
| Fixes | Two fix agents. Each fix comes with a test that failed before it, as `docs/CONVENTIONS.md` asks | I re-verified the results and updated the docs to match the final code |

AI did not decide the product behaviour on its own. Where the brief is ambiguous, the rule in
`DECISIONS.md` is a choice I made and can defend; AI's part was making sure no ambiguity was
missed and that every rule was tested.

## Where AI was wrong, and how it was noticed

### 1. The first design could not work for the dry run

My first plan was AI-assisted. It loaded the CSV into a PostgreSQL temporary staging table and
classified rows in SQL. The independent analysis agent pointed out that the dry run must run in a
`READ ONLY` transaction, and PostgreSQL refuses `CREATE TEMP TABLE` there. The plan would
either have failed or quietly given up the read-only guarantee. The design changed to a two-pass
streaming planner in PHP, which is what is in `src/Import/Planner.php`.

*Noticed by:* asking a second agent to look for flaws in the plan before any code existed.

### 2. A passing performance test that measured the wrong thing

The core agent's 200,000-row memory test passed: 47 MiB peak, apply in 56 seconds. But the
black-box tester generated a more realistic file (66,667 people with 3 courses each), and **the
apply took 27 minutes**. The generated test data had hidden the problem.

The root cause, found with `EXPLAIN (ANALYZE)` on the apply's own connection: rows were written
chunk by chunk inside one open transaction. PostgreSQL's planner statistics cannot see
uncommitted rows, so it kept planning as if the tables were empty. It used sequential scans for
foreign-key checks and a hash join that estimated 21 million rows per chunk. The fix was to plan
everything first (reading only committed data), then write in phases and run `ANALYZE` once at
the end. The same file now applies in 54 seconds, and the memory suite includes that file shape.

*Noticed by:* the black-box tester choosing its own data instead of reusing the author's
generator.

### 3. A bad UTF-16 byte silently deleted enrolments

The reader treated a failed read as end-of-file. In a UTF-16 file, one invalid byte sequence
made the decoder stop, so a 2,000-row file was read as 1,453 rows. Applying it then **removed
the 547 enrolments it no longer "contained"**. Both reviewers found this independently, and the
black-box tester reproduced the data loss end to end. Invalid UTF-16 is now a file error, and
any failed read is an error rather than the end of the file.

*Noticed by:* the reviewers asking "what happens if the file is shorter than it looks?", given
that apply deletes whatever is missing.

### 4. Smaller things AI got wrong

- **A concurrency test that proved nothing.** The first version imported the same file twice,
  so it would have passed without any lock. Its replacement "failed without the lock", but only
  because of a `CREATE TABLE` race, not because of the state check. It now uses two different
  overlapping files and fails 3 out of 3 times when the lock is removed.
- **An optimisation built on a theory.** An agent added an extra `ANALYZE` between write phases
  to fix cached foreign-key plans. Measured, it made no difference (51.7 s vs 52.8 s), so it
  was removed.
- **Reproducing a bug by triggering it on real data.** While writing the failing test for
  "`--rejects` may overwrite the input file", an agent pointed the test at the repository's
  `sample/enrolments_sample.csv` and overwrote it with rejects output: exactly the bug it was
  about to fix. `git status` showed the change, the file was restored, and the test now uses a
  temporary copy. I checked the sample's hash against the original starter afterwards.
- **A wrong commit message.** One commit says existing databases keep the dropped
  `import_runs` columns harmlessly. That is false: those columns are `NOT NULL` without a
  default. Git history is not rewritten, so the correction is here.
- **A wrong bug report.** One tester finding ("an update hides its change") did not reproduce as
  described. Investigating it found a related real gap (the person's watermark was written but
  not listed), which is fixed.
- **PHP behaviour assumed rather than checked.** PHP resolves the repeated hour at the end of
  daylight saving to the *later* instant; the documented rule is the earlier one. `iconv`'s
  Windows-1252 filter silently drops byte `0x81`. Both were caught by probing PHP directly
  before relying on it.

## What I would do differently

The most valuable AI use was not writing code. It was **independent agents trying to break
code written by other agents**, each without access to the author's reasoning. Every serious
bug above was found that way, not by the tests the authors wrote. Next time I would start the
black-box tester earlier, as soon as the CLI worked.
