# Phase 1, second milestone: private local uploads

The current upload/download implementation uses the shared storage interface
and transactional processing events described in [storage and events](storage-events.md).
Files remain in the same private local volume.

Signed-in users can upload JPEG, PNG, WebP, PDF, MP3, and WAV files up to 10 MiB
each, see their own uploads, and download the original bytes. New records are
`queued`. The subsequent [worker milestone](local-worker.md) now inspects these
uploads; they remain queued while that separate service is stopped.

## Apply the update

Using the existing final-project `.env`, run from the repository root:

```powershell
docker compose -f docker-compose.final.yml up -d --build
docker compose -f docker-compose.final.yml ps -a
docker compose -f docker-compose.final.yml exec php-app php /var/www/scripts/migrate.php --check
```

The new image/configuration recreates the migration and application services.
Migration `002_create_assets.sql` follows the unchanged account migration and
preserves existing users, IDs, roles, hashes, and authenticator secrets. Sign in
at `http://localhost:8081/dashboard.php` and use **Your files**.

The PostgreSQL and upload named volumes survive container recreation and ordinary
`docker compose down`. Backups must include the database and matching upload
volume: the database stores metadata, not file contents. Keep both volumes when
stopping or updating the project.

## Files and responsibilities

| File | Responsibility |
| --- | --- |
| `database/postgres/migrations/002_create_assets.sql` | Asset IDs, owner references, display names, storage keys, MIME types, byte sizes, states, timestamps, and indexes. |
| `scripts/migrate-postgres.php` | Apply/check the schema; grant the web application SELECT/INSERT access to assets and use of the ID sequence. |
| `www/dashboard.php` | Upload form, feedback, and paginated owner-only list; cards on small screens and a table on larger ones. |
| `www/upload.php` | Require login and POST, validate CSRF, call the service, and redirect after success. |
| `www/asset_service.php` | Upload validation, private storage, transactional record creation, owner-scoped queries, and pagination. |
| `www/download.php` | Find an asset belonging to the signed-in account and stream it as an attachment. |
| `docker-compose.final.yml` | Persistent upload volume, local-storage settings, and upload-capable Nginx configuration. |
| `docker/php/Dockerfile`, `docker/php/uploads.ini` | Provision storage for the PHP worker user; set 10 MiB file and 12 MiB request limits. |
| `nginx/final.conf` | Accept requests up to 12 MiB and forward PHP requests to PHP-FPM. |
| `.gitignore`, `.dockerignore` | Exclude any repository-local storage directory from Git and image build context. |

## Follow an upload

1. The dashboard uses the existing session/database flow to identify the account,
   creates an upload CSRF token, and lists records scoped to that account ID.
2. The browser sends a multipart POST to `upload.php`. Nginx forwards it to
   PHP-FPM, which receives the bytes in a temporary upload file.
3. The endpoint requires an authenticated account, POST, an acceptable request
   size, and the matching session CSRF token.
4. The service checks PHP upload errors, actual HTTP-upload provenance, filename
   validity, measured size, and MIME detected by Fileinfo. Contents and extension
   must match the allowlist. Images must also have readable image metadata.
5. The service generates a random 64-character storage key and reserves a new
   private file. The original filename is display metadata and never determines
   that path. It starts a transaction, moves the bytes, sets `0600` permissions,
   inserts an owner-linked row, and commits. Ordinary failures roll back the
   record and remove any uncommitted file.
6. The owner comes from the authenticated account. Submitted owner IDs, storage
   keys, and processing states are ignored. The database defaults to `queued`.
7. A 303 redirect returns to the dashboard. It HTML-escapes names and lists up to
   20 uploads, newest first, with cursor navigation to older files.

The filesystem and database are separate resources. A crash between moving the
file and committing its record can leave an unreferenced file; crash reconciliation
is not implemented yet. Type/size validation is not malware scanning or full
document/audio decoding.

## Follow a download

`download.php?id=...` requires login and queries both asset ID and current owner
ID. Other accounts receive the same 404 as an unknown asset, including admins.
No personal-file administrator bypass exists.

The handler resolves only the stored random key beneath the private directory,
checks the file and size, releases the session lock, and streams an attachment
with a safe filename, `nosniff`, and private/no-store caching. It never accepts a
filesystem path from the URL. Missing bytes produce controlled owner feedback.

## Storage and scope

The final-project Compose file supplies `ENV_MODE=local` and
`ASSET_UPLOAD_DIR=/var/www/storage/uploads`. Its `final-uploads` named volume
mounts there. The directory is owned by `www-data` with mode `0700`, outside
Nginx's `/var/www/html` public root, and is not mounted in Nginx. PHP refuses a
storage configuration inside a public directory.

Uploads are enabled for the PostgreSQL local stack. The original MySQL dashboard
does not query assets. The local worker is documented separately. AI, cloud storage/event delivery, previews,
search, deletion, and total storage quotas are later work.

## Validation

The ignored `tests/asset-workflow.php` suite checks upgrade from migration 001,
existing account preservation, forged input, CSRF, MIME mismatches, boundaries,
escaping, ownership, pagination, missing files, unwritable storage, and database
failure cleanup. Existing migration, account/administrator, and unit suites run
as regressions.

`tests/compose-assets-smoke.php` checks Nginx/PHP-FPM uploads, permissions,
request limits, private paths, and persistence after container recreation.
`tests/capture-assets-ui.ps1` checks desktop/mobile layout with synthetic accounts.
Local screenshots/results are in ignored `docs/evidence/asset-uploads/`.

References: [PHP upload limits](https://www.php.net/manual/en/features.file-upload.common-pitfalls.php)
and [HTTP-upload move behavior](https://www.php.net/manual/en/function.move-uploaded-file.php).
