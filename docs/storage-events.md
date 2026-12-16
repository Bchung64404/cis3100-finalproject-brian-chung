# Phase 2, first milestone: storage interface and durable local events

For the current GCS implementation and authentication steps, see
[private Google Cloud Storage](cloud-storage.md). This page describes the first
milestone's local event foundation.

This milestone prepares the existing local application for cloud storage and
event delivery. Uploads still use the private Docker volume; processing events
now live in PostgreSQL. Google Cloud Storage, Pub/Sub, cloud mode, and Vertex AI
are subsequent milestones and are not configured by these changes.

## Review locally

For an existing installation, stop the old worker before applying migration 004.
That worker does not know how to acknowledge the new events. Keep a database
backup and keep the existing named volumes.

```powershell
docker compose -f docker-compose.final.yml stop ai-worker
docker compose -f docker-compose.final.yml run --rm migrate
docker compose -f docker-compose.final.yml up -d --build --wait
```

Visit `http://localhost:8081/dashboard.php`. Upload a file, use **Refresh status**,
expand its details, and download the original. The visible workflow is unchanged.
To observe queuing, stop the worker, upload, and start it again. Events persist
across worker stops; polling still runs every two seconds.

```powershell
docker compose -f docker-compose.final.yml logs --tail=30 ai-worker
```

Processing logs include both `asset_id` and `event_id` so retries and completion
can be followed without logging names, original file contents, or credentials.

## How the files communicate

1. `www/upload.php` checks sign-in, POST, and CSRF, then calls `create_asset()` in
   `www/asset_service.php`. That function still validates actual uploaded bytes,
   MIME, extension, and the 10 MiB size limit.
2. `asset_service.php` gets an `AssetStorage` implementation from
   `www/asset_storage.php`. `LocalAssetStorage` reserves a random key exclusively,
   moves the upload outside the public directory, and applies private permissions.
   An existing key cannot be overwritten. Storage operations reject invalid keys
   and unexpected symlinks.
3. In the same database transaction, the application inserts the queued asset,
   including its `storage_backend`. Migration 004 installs an `AFTER INSERT`
   trigger that creates its `asset.uploaded` event. Other connections see both
   rows only after commit. A failed trigger rolls back the asset insert too.
   Normal upload failures remove the newly stored file.
4. `worker/run.php` calls `worker/queue.php`, which joins unacknowledged events to
   eligible assets. The claim uses row locks with `SKIP LOCKED`, an attempt count,
   a two-minute lease, and a fresh token. Concurrent workers cannot claim the same
   active asset. An optional event UUID can target a claim for later delivery
   adapters; the current CLI continues polling locally.
5. The queue verifies that the versioned event payload matches the committed
   asset ID, backend, and key. `worker/processor.php` asks the storage adapter for
   a local file and runs the existing inspection. The local adapter uses the
   volume file directly; a later remote adapter will own temporary downloads
   and their cleanup.
6. `finish_asset()` updates the result and acknowledges the event in one database
   transaction. If acknowledgment fails, the result update rolls back. A retry
   keeps the event pending and retains the existing delay/three-attempt limit.
   Permanent failures and exhausted leases acknowledge their events. Tokens
   prevent stale workers from saving results; already acknowledged events cannot
   be claimed again.
7. `www/dashboard.php` reads asset status/results through `list_assets()` and
   renders them through `www/ui.php`. It does not need access to the queue.
   `www/download.php` first checks ownership, then asks the record's storage
   adapter for a readable stream, verifies its size, and serves the original
   with the existing private attachment headers.

## Event contract and permissions

Each asset has one UUID event. Its JSON payload contains `version: 1`, `asset_id`
as a string, `storage_backend`, and the opaque `storage_key`. Filenames, user
credentials, and original file bytes are not message payload fields.
`acknowledged_at` means local processing reached a terminal state, including
failure; it does not mean a Pub/Sub publish occurred.

The web database login can insert assets but cannot read or directly mutate
events. The fixed, schema-qualified trigger runs with migration-owner privileges
and a fixed search path. The worker can read events and update only their
acknowledgment column; it cannot insert/delete messages or edit their payloads.
It retains its restricted processing-column access on assets and has no account
access. The migration runner verifies the event schema and active trigger and
rejects worker logins with unexpected privileges.

Existing records receive `storage_backend=local`. Migration 004 creates pending
events for queued/processing assets and acknowledged historical events for
completed/failed assets, preserving inspection results and storage keys. Earlier
migrations and their checksums remain unchanged.

## Scope and recovery limits

The supported backend remains `local`; unsupported backends or upload modes fail
closed. Reads use each record's backend so a future environment switch does not
reinterpret old files. No cloud credentials, billing resources, or SDK are needed
for this milestone.

The database transaction covers the asset and event, not the filesystem. An
abrupt web-process termination after storing bytes but before committing may
leave an unreferenced private file. Normal exceptions clean up; crash-time orphan
reconciliation is not implemented. Back up the database and upload volume together.
Acknowledged events are retained; no retention/purge job is included yet.

## Validation

Disposable Docker databases passed 26 migration checks, 127 upload/download
checks, 51 worker checks, and 28 storage/event checks. Coverage includes old-data
backfill, concurrent claims, lease recovery, retries, duplicate delivery, event
permission boundaries, and completion rollback after an acknowledgment failure.
The non-root Compose stack also passed registration, email verification, TOTP,
stopped-worker uploads, background processing, protected original downloads, and
container restriction checks. These existing/local harnesses live under the
repository's ignored `tests/` directory and are not included by normal commits.

The next section connects this storage/event boundary to Google Cloud Storage
and Pub/Sub, with cloud configuration and live validation handled separately.
