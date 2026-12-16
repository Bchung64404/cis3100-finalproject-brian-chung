# Phase 1, third milestone: background file inspection

For cloud files, the separate [Pub/Sub consumer](pubsub-worker.md) reuses this
inspector and queue. The local `ai-worker` continues processing local assets.

The current worker also uses the [Phase 2 durable event queue](storage-events.md).
Claims now join pending events to eligible assets, and terminal results and event
acknowledgments commit together. Follow that guide when upgrading an existing
installation from migration 003.

The `ai-worker` service now consumes queued uploads independently of browser
requests. It performs local file inspection, storing a SHA-256 checksum and
image dimensions, PDF page count, or audio duration/codec. It does not generate
AI tags, summaries, embeddings, or transcripts. The dashboard labels completion
as local inspection and shows results under **File details**.

## Run and review

Add distinct worker credentials to `.env` before starting an updated checkout:

```dotenv
PG_WORKER_USER=asset_worker
PG_WORKER_PASSWORD=<unique-password-at-least-16-characters>
```

The local implementation session generated missing worker credentials without
printing them or replacing existing settings. `.env` remains ignored by Git;
`.env.example` contains placeholders only.

```powershell
docker compose -f docker-compose.final.yml up -d --build
docker compose -f docker-compose.final.yml ps -a
docker compose -f docker-compose.final.yml logs --tail=50 ai-worker
```

Sign in at `http://localhost:8081/dashboard.php`, upload a file, and click
**Refresh status**. Processing may finish quickly enough that the first view is
already Completed. Expand **File details** for measured metadata. Failed files
retain their original download; correct the source and upload it again to create
a new job after a terminal failure.

To observe uploads remaining queued and then being consumed:

```powershell
docker compose -f docker-compose.final.yml stop ai-worker
# Upload a file through the dashboard and observe Queued.
docker compose -f docker-compose.final.yml start ai-worker
```

An existing worker login's password is not silently rotated by migrations.
Changing `.env` after initial provisioning requires updating that database login
through a trusted operator connection and recreating the worker with matching
configuration. Application, worker, and migration usernames must all differ.

## File interactions

| File | Responsibility |
| --- | --- |
| `database/postgres/migrations/003_add_asset_processing.sql` | Attempts, claim token, start/finish times, next eligible time, JSON results, errors, and queue indexes. |
| `scripts/migrate-postgres.php` | Verify the extended schema and provision a restricted worker login on fresh or existing databases. |
| `worker/run.php` | CLI polling loop, database reconnection, heartbeat, graceful stop, and diagnostic event logging. |
| `worker/queue.php` | Atomic job claims, leases, bounded retry scheduling, and fenced completion/failure updates. |
| `worker/processor.php` | Inspect original bytes with Fileinfo, SHA-256, image metadata, `pdfinfo`, and `ffprobe`. |
| `docker/worker/Dockerfile` | Multi-stage worker image with PostgreSQL/PCNTL extensions and runtime media tools; runs as `www-data`. |
| `docker-compose.final.yml` | Start the independent worker after migrations/PHP readiness, inject worker-only credentials, and share uploads read-only. |
| `www/asset_service.php` | Reuse canonical MIME detection and include processing data in owner-scoped listing queries. |
| `www/dashboard.php`, `www/ui.php` | Refresh control, colored statuses, safe processing feedback, and file-detail rendering. |
| `www/upload.php` | Report that the new upload has been queued for inspection; it never calls the worker. |

## Follow one job

1. The web application validates/stores an upload and commits its asset row with
   `status=queued`. It returns its normal redirect without waiting for inspection.
2. The worker polls the database every two seconds while idle. An atomic
   `FOR UPDATE SKIP LOCKED` claim takes one eligible row, marks it Processing,
   increments its attempt counter, and assigns a random token and start time.
   The claim commits before file inspection; no long database transaction holds
   a lock while a tool runs.
3. The worker reads the same named upload volume through its own private path.
   It checks the stored size/type, computes a checksum, and measures image
   dimensions, PDF pages, or audio metadata. The original file is unchanged.
4. The result is stored as JSONB and the state becomes Completed. Errors instead
   produce either a scheduled retry or a terminal Failed state. Every final
   update checks the asset ID, Processing state, and claim token.
5. The dashboard reads the updated record using the signed-in owner ID and
   renders escaped results and messages. There is no worker HTTP endpoint and
   no direct browser connection to the worker. Refreshing status makes a new
   normal dashboard request; it does not refresh the page automatically.

The refresh control submits a GET form with a newly generated `refresh_assets`
value on every rendered page, preserving the older-files cursor when present.
The changed query forces a new document request even when already at the file
section. Reusing the same URL and fragment can otherwise navigate within the
existing document and retain stale statuses. The refresh value is only a
navigation parameter; authentication and ownership checks remain in force.

Local PostgreSQL polling is this phase's queue transport. Pub/Sub and cloud
storage belong to the later event-driven phase.

## Failures and recovery

- A transient read/tool-timeout failure gets at most three claimed attempts,
  with delays of 5 and 10 seconds before the second and third attempts.
- Invalid content, size/type mismatches, damaged PDFs, and unsupported media
  inspection results fail immediately without blocking other jobs.
- A Processing claim expires after 120 seconds. Another worker can reclaim it
  with a fresh token. A late result carrying the old token is discarded.
- Three claims lost to interruptions become Failed when the last lease expires;
  a fourth processing attempt is not made.
- Database/infrastructure failures drop the connection and retry the loop. A
  claimed job whose result cannot be committed remains recoverable by its lease.
- SIGTERM/SIGINT stop after the current bounded inspection. Abrupt termination
  is handled by the same lease recovery. Local inspection is deterministic and
  safe to repeat, but this is not an exactly-once execution guarantee.

## Boundaries and permissions

The worker login can SELECT assets and UPDATE only processing-related columns.
It cannot read account records, insert/delete assets, or change ownership or
storage keys. Migrations reject a reused worker login with unexpected account,
upload, schema, or role-membership privileges. The web application still cannot
UPDATE processing state/results.

The worker image runs as UID 33 to read the existing private files. Its root
filesystem and upload-volume mount are read-only; `/tmp` is a bounded writable
tmpfs for its heartbeat. It receives no SMTP or migration credentials, drops
Linux capabilities, disallows privilege escalation, and has memory/process limits.
Media tools are invoked with argument arrays, without a shell, and have 15-second
deadlines and bounded captured output. Inspection is not malware scanning.

Health checks require a heartbeat from a successful database-processing loop
within 90 seconds. Events include Processing, Completed, retry scheduling,
failure, expired leases, stale results, and infrastructure errors. Logs use asset
IDs and safe error codes/classes rather than original filenames, passwords,
raw tool output, or document contents. Docker reports an unhealthy heartbeat;
health status itself does not automatically restart a container.

## Validation

Ignored local suites cover all six real media formats, upgrade preservation,
least privilege, duplicate/concurrent claims, locked-row skipping, retries,
lease recovery, stale tokens, bounded subprocesses, and escaped output.
Full Compose tests upload with the worker stopped, then confirm asynchronous
results, read-only storage, restart idempotence, and database reconnection.
Desktop/mobile screenshot evidence is in `docs/evidence/local-worker/`.

Existing upload, account/administrator, PostgreSQL migration, and unit suites
also run as regressions. Previous migration files and existing data are retained.

References: [PostgreSQL queue locking](https://www.postgresql.org/docs/17/sql-select.html)
and [PHP subprocess argument arrays](https://www.php.net/manual/en/function.proc-open.php).
