# Enrolment Sync

Imports enrolments from a student information system's CSV export into PostgreSQL. It works from a web page, the command line and an HTTP API, and all three use the same import code.

An import checks every row, compares the file with the database and shows what would change. Applying it creates, updates and removes enrolments in one transaction, so that the database matches the file. A row with a problem is reported with its line number and a reason, and doesn't stop the others.

Where the brief is unclear, or its rules pull in different directions, [DECISIONS.md](DECISIONS.md) says what I chose and why. [AI_USAGE.md](AI_USAGE.md) describes how I used AI tools.

Built with PHP 8.4 without a framework, PostgreSQL 16, and React with TypeScript.

## Setup

You need Docker with Docker Compose v2.

```
git clone https://github.com/dinailman/enrolment-sync
cd enrolment-sync
docker compose up -d
```

The first start can take a few minutes, because Docker downloads and builds the images. A one-off `setup` service installs the PHP packages and creates the tables, and then shows as "Exited (0)". That is normal.

If port 5432, 8080 or 5173 is already in use, see [Configuration](#configuration).

To check that it works, run a dry run on the sample:

```
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

It prints the result as JSON and writes nothing to the database.

## Web page

Open http://localhost:5173, choose a CSV, check the preview and apply it. If the import removes enrolments, you confirm the number first.

Correct rejected rows in the full export. Don't import `rejects.csv` on its own: every enrolment that isn't in it would be removed.

## Command line

```
# Show what would change, as JSON. Nothing is written.
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Import for real, with a readable text report
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv
```

- Put your own files inside the project folder. The container can't see other folders on your computer.
- With `--format=json`, stdout holds only the JSON. Warnings, removals and errors go to stderr. `-T` keeps the two apart.
- The exit code is 0 when the file was processed, even if rows were skipped, and 1 when it wasn't.
- `docker compose exec -T api php bin/sync --help` lists all options.

## HTTP API

| Request | What it does |
|---|---|
| `POST /api/previews` | Upload a CSV as the form field `file`. Returns an id, the counts and the first rows |
| `GET /api/previews/{id}/rows` | Rows, with `page`, `per_page`, `action` and `reason` |
| `GET /api/previews/{id}/removals` | Enrolments that will be removed, or are kept and why |
| `POST /api/previews/{id}/apply` | Import. Returns 409 if the file or the stored data changed since the preview |
| `GET /api/previews/{id}/rejects.csv` | Skipped and conflict rows with their original columns and the problem |

```
curl -F file=@sample/enrolments_sample.csv http://localhost:8080/api/previews
```

## Tests

```
docker compose exec -T api vendor/bin/phpunit
docker compose exec -T web npm run typecheck
```

The PHP tests cover the import, the command line and the API, including two imports at the same time. They use temporary database schemas and never touch your data.

The web page has no automated tests; the API it calls does. I checked the page in a real browser with a one-off script that isn't in this repository:

- preview, filters, pages and the `rejects.csv` download
- progress shown while working; Apply disabled meanwhile, so a double click sends one request
- the number of removals at the top, and the tick box before Apply, again for every new preview
- "Preview again" after a 409 or an expired preview
- messages for an unusable file and for a file older than the stored data
- the server stopping during an import: the page says the result is uncertain, and nothing was stored
- the width of a phone screen

## Configuration

Everything has a default. To change something, copy `.env.example` to `.env` and run `docker compose up -d` again.

| Variable | Default | Meaning |
|---|---|---|
| `DB_HOST_PORT`, `API_HOST_PORT`, `WEB_HOST_PORT` | 5432, 8080, 5173 | Ports on your computer. Change one if it is in use |
| `DB_HOST`, `DB_PORT` | `db`, 5432 | Where the api finds the database |
| `DB_NAME`, `DB_USER`, `DB_PASSWORD` | `sync` | Used when the database is first created. To change them later, run `docker compose down -v` first, which deletes all data |

The limits for memory (128 MB) and uploads (100 MB) are in `docker/php/php.ini`.

## Performance

200,000 messy rows (27 MB) on a laptop with a Ryzen 7 5800H, under WSL 2, three runs each:

| | Time | PHP memory (limit 128 MB) | Whole process |
|---|---|---|---|
| Dry run | 10–13 s | 4 MB | 38 MB |
| First import | 12–16 s | 4 MB | 38 MB |
| The same file again, nothing changes | 11 s | 4 MB | 38 MB |
| The same with `--format=json` | 11–15 s | 4 MB | 78 MB |

PHP's own libraries and the results held by PostgreSQL's client library don't count towards PHP's limit, so the whole process uses more. To repeat it:

```
docker compose exec -T api sh -c 'php scripts/generate.php 200000 > /tmp/messy.csv'
docker compose exec -T api php bin/sync import --file /tmp/messy.csv --dry-run
```

## How the code is organised

In the order the data flows:

| Where | What |
|---|---|
| `bin/sync`, `src/Cli/` | The command line: arguments, and the text and JSON reports |
| `web/src/` | The web page. `App.tsx` holds the steps, `api.ts` the requests |
| `public/index.php`, `src/Http/` | The API, stored previews and `rejects.csv` |
| `src/Csv/EnrolmentCsvReader.php` | Reads one record at a time, and survives broken quotes |
| `src/Import/RowValidator.php` | Checks and normalises one row |
| `src/Import/Diff.php` | Compares the rows with each other and with the database, in SQL |
| `src/Import/Importer.php` | Runs a preview, or takes the lock, compares again and saves |
| `src/Database/` | Settings, connection and tables |
| `tests/` | The same folders as `src/` |

## Known limitations

- **No login.** Anyone who can reach the API can import, so keep it on a trusted network.
- **Development servers.** The api and web services use PHP's and Vite's built-in servers, which aren't meant for production.
- **Waiting imports.** Imports run one at a time, and a waiting one gives up after 30 seconds. With 200,000 rows taking 11–16 seconds, the last of three or more at once may give up. Close to the 100 MB limit, an import takes about a minute, so even a second one may. It then changes nothing and can be run again.
- **Uploads hold names and emails.** They are deleted after 24 hours, but only when someone uploads the next file.

## With more time

- Automated tests for the web page
- A login
- Show the old and new value of each changed field in the preview
- Reading very large results in batches with a cursor, to use less memory
- The optional MCP server
