# Enrolment Sync

Loads enrolment CSV exports from the student information system into PostgreSQL. You can import
a file from a web UI, a CLI, an HTTP API or an MCP server, and all four run the same import core.
Every import follows the same steps: **upload, parse, validate, preview what would change, apply.**

- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md): the exact rules the code follows (input format,
  validation, classification, concurrency, schema, interfaces).
- [`DECISIONS.md`](DECISIONS.md): every point where the brief was ambiguous, what I chose and why.
- [`AI_USAGE.md`](AI_USAGE.md): where AI tools helped, and where they were wrong.

## Quick start

Requirements: Docker with Compose v2. Nothing else is needed on the host.

```sh
docker compose up
```

This starts three services:

| service | what it is | URL |
|---|---|---|
| `db` | PostgreSQL 16 (databases `sync`, plus `sync_test` for the tests) | `localhost:5432` |
| `api` | PHP 8.4 HTTP API. It runs `composer install` and `create-schema` on start | <http://localhost:8080/api/health> |
| `web` | React + TypeScript UI (Vite dev server, proxies `/api` to `api`) | <http://localhost:5173> |

The first start installs dependencies and takes a minute or two. Open <http://localhost:5173>,
upload `sample/enrolments_sample.csv`, review the preview, and apply it.

Settings come from environment variables. To change one, copy `.env.example` to `.env` and edit
it (see [Configuration](#configuration)).

## Using the CLI

The CLI runs inside the `api` container, where PHP is configured with `memory_limit=128M`:

```sh
# Create the schema (idempotent; the api service already does this on start)
docker compose exec api php bin/sync create-schema

# Dry run: classify every row, write nothing
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Human-readable report, plus a CSV of the rejected rows to fix and re-import
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --rejects var/rejects.csv

# Apply
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv
```

Paths are relative to the repository root, which is mounted at `/app` in the container.

`--format=json` prints exactly the brief's shape, one object per data row in file order:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,"action":"create","reason":"ok"}]}
```

`--format=text` (the default) prints a summary, then every row that needs attention with its
message, then the enrolments that applying would remove. Reports go to stdout; errors and warnings
go to stderr.

`--rejects` writes every skipped and conflicting row with its original values, plus `_line`,
`_reason`, `_message` and similar columns, so the rows can be fixed in a spreadsheet and the file
imported again.

| exit code | meaning |
|---|---|
| 0 | the import ran (rejected rows are reported, they are not a failure) |
| 2 | invalid arguments or configuration |
| 3 | file problem: missing, unreadable, empty, malformed CSV, missing column, or nothing that can be applied |
| 4 | database error |
| 5 | another import is running, or (API/MCP) the preview is outdated |
| 1 | unexpected error |

## HTTP API

The UI uses these endpoints. Request and response types are in
[ARCHITECTURE §9](docs/ARCHITECTURE.md#9-http-api-json-api-prefix).

| method and path | purpose |
|---|---|
| `GET /api/health` | liveness and database check |
| `POST /api/imports` (multipart field `file`) | upload and preview; returns counts, removals and a preview token |
| `GET /api/imports/{id}` | the preview again |
| `GET /api/imports/{id}/rows?action=&reason=&q=&offset=&limit=` | classified rows, filtered and paged |
| `GET /api/imports/{id}/removals?offset=&limit=` | stored enrolments that applying would remove |
| `GET /api/imports/{id}/rejects.csv` | rejected rows as CSV |
| `POST /api/imports/{id}/apply` with `{"token": "..."}` | apply the previewed file |

```sh
curl -F file=@sample/enrolments_sample.csv http://localhost:8080/api/imports
```

Apply needs the token from the preview. It is refused (409) if the database changed after the
preview, so what you reviewed is what gets written. The API has no authentication: it is meant for
local or trusted use (see DECISIONS.md 7.3).

## MCP server (optional part of the brief)

`bin/mcp` is an MCP server over stdio with two tools:

- `preview_import {file_path}`: counts, removals, the rows that need attention, and a token;
- `apply_import {file_path, token}`: applies only with a token from `preview_import` for the
  same file content, while the database is unchanged since the preview.

The server reads files only inside `MCP_FILE_ROOT` (the repository root in the container).
To use it from an MCP client such as Claude Code, add this to `.mcp.json`:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "-f", "/path/to/enrolment-sync/docker-compose.yml",
               "run", "--rm", "-T", "api", "php", "bin/mcp"]
    }
  }
}
```

To run it on a host with PHP 8.4 instead:

```sh
DB_HOST=127.0.0.1 DB_NAME=sync DB_USER=sync DB_PASSWORD=sync APP_SECRET=change-me \
  MCP_FILE_ROOT="$PWD" php bin/mcp
```

## Tests and checks

```sh
# PHP: unit and integration tests (integration tests use the sync_test database)
docker compose exec api composer test
docker compose exec api composer analyse   # PHPStan, level max
docker compose exec api composer lint      # PHP_CodeSniffer, PSR-12

# 200,000-row files at memory_limit=128M (takes about 6 minutes)
docker compose exec api composer test:memory

# Web UI
docker compose exec web npm run lint
docker compose exec web npm run typecheck
docker compose exec web npm test
```

`.github/workflows/ci.yml` runs all of these, plus the production build of the UI, on every push
and pull request.

The tests cover each rule in the brief and the cases around it:
- validation and normalisation of every field, including Pacific/Auckland daylight saving;
- in-file duplicates and role conflicts;
- staleness against the database;
- idempotency (a second import changes nothing);
- two concurrent imports of different files;
- a failed apply rolling back completely;
- encodings and malformed CSV;
- CLI exit codes and the exact JSON;
- the HTTP API and the MCP server end to end, and that the API's preview equals the CLI's dry run
  for the same file.

## Configuration

| variable | default | meaning |
|---|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | compose: `db`, `5432`, `sync`, `sync`, `sync` | PostgreSQL connection. Required outside compose |
| `APP_SECRET` | compose: a development value | signs preview tokens. **Set your own outside development** |
| `PREVIEW_TOKEN_TTL` | `1800` | seconds a preview token stays valid |
| `IMPORT_LOCK_TIMEOUT` | `10` | seconds an apply waits for another running import (0 = do not wait) |
| `MAX_FUTURE_SKEW` | `86400` | how far `source_updated_at` may be in the future before the row is rejected |
| `STORAGE_DIR` | `var` | uploaded files and preview results for the HTTP API |
| `MCP_FILE_ROOT` | current directory | the only directory the MCP server reads from |
| `API_PORT`, `WEB_PORT` | `8080`, `5173` | host ports published by compose |

## How it works, in short

- **Streaming, two passes.** Pass 1 builds a compact index of the file: fixed-size hashes of
  each key, plus which line wins each duplicate group. Pass 2 classifies rows in file order and
  looks up stored state in batches of 500. No step keeps the whole file in memory: 200k rows peak
  at about 50 MiB under the 128M limit.
- **Preview is read-only.** A dry run runs in a read-only transaction and never writes, not even
  a log row. It works against an empty database or one without a schema.
- **Apply is one transaction** under a PostgreSQL advisory lock:
  - the plan is recomputed inside the lock from committed data;
  - writes are guarded in SQL so an older row can never overwrite a newer one;
  - the second of two concurrent imports waits, then fails cleanly;
  - re-applying the same file changes nothing.
- **The file is the source of truth.** Stored enrolments that the file no longer contains are
  removed on apply. The preview lists them first. An enrolment is never removed because of a
  rejected row: a row that still names the same person and course protects it. A file with
  nothing that can be applied is refused rather than allowed to empty the database.

## Known limitations

- The HTTP API has no authentication (DECISIONS.md 7.3). Put it behind the institution's own
  auth before exposing it beyond a trusted network.
- Removals are global: a file is assumed to describe all enrolments. Files that each cover only
  one exporting system would need a scope column (DECISIONS.md 1.1).
- Uploaded files and preview results under `var/imports/` are not cleaned up automatically.
- The web UI runs on the Vite dev server, which is fine for this exercise. For production, build it
  (`npm run build`) and serve it as static files.

## Repository layout

```
bin/sync, bin/mcp       CLI and MCP entry points
public/index.php        HTTP entry point
src/Csv                 reading: encodings, delimiters, quoting, column mapping
src/Validation          per-row normalisation and validation (dates, emails, names)
src/Import              the core: planner, classification, apply, preview tokens
src/Report              JSON, text, NDJSON and rejects.csv writers
src/Cli, src/Http, src/Mcp   thin adapters over Import\ImportService
web/                    React + TypeScript UI
tests/Unit, tests/Integration, tests/Memory
docker/                 PHP image (memory_limit=128M) and database init
```
