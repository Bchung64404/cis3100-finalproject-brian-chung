# Cloud Storage implementation details

For setup commands, follow [the Cloud Storage checklist](cloud-storage.md).

## File interactions and guarantees

- `composer.json` and `composer.lock` install the official Storage SDK into both
  PHP and worker images through build stages. Composer and credentials are not
  required inside the runtime image. `vendor/` and `.secrets/` are ignored by Git
  and excluded from the Docker build context.
- `www/asset_service.php` validates the actual PHP upload, then selects storage
  from `ENV_MODE`. Local mode returns a local reference; cloud mode uploads with
  `ifGenerationMatch=0`, preventing replacement of an existing object.
- `www/gcs_storage.php` returns the bucket, `assets/<key>` object name, and server
  generation. `asset_service.php` inserts those values with the queued asset;
  migration 005's trigger creates a version-2 event with the same reference.
  Local events remain version 1, including existing history.
- `scripts/migrate-postgres.php` verifies the reference constraint, fields, and
  unique index, and rejects worker roles that can mutate storage references.
  PostgreSQL rejects cloud rows with missing generations or inconsistent object
  names and local rows carrying cloud metadata.
- `www/download.php` retains its authentication, ownership, size validation, and
  attachment headers. `asset_storage_for_record()` selects from the stored
  backend, bucket, object, and generation, never from the latest upload setting.
  The GCS adapter downloads that generation into a private temporary file,
  limits the response to 10 MiB, and removes the temporary file when closed.
- `worker/processor.php` can inspect a materialized file through the interface.
  The adapter's `finally` cleanup runs even if inspection throws. The current
  `worker/run.php` remains a local polling worker; its claims explicitly exclude
  GCS assets, preserving pending events for the Pub/Sub integration.
- A failed database insert rolls back its event and tries to delete only the
  object generation just uploaded. A failed create does not delete an existing
  object. Raw SDK exceptions are not exposed to browsers or normal logs.

Cloud Storage and PostgreSQL cannot share an atomic transaction. A process crash,
an ambiguous upload response, or failed cleanup can leave an unreferenced cloud
object. Generation-specific cleanup prevents accidental replacement deletion;
orphan reconciliation remains a later recovery task. GCS notifications can arrive
before the asset transaction commits. The next consumer milestone must retry
that race and handle duplicate deliveries; the existing DB event does not itself
publish a Pub/Sub message.

SDK references: [upload options](https://docs.cloud.google.com/php/docs/reference/cloud-storage/latest/Bucket),
[object generations and reads](https://docs.cloud.google.com/php/docs/reference/cloud-storage/latest/StorageObject).

## Validation status

The local regression suites cover migration preservation and rollback, uploads,
owner-only downloads, worker retries/concurrency, events, and non-root runtime
restrictions. A separate 29-check GCS suite uses real PHP multipart requests and
the official SDK with controlled HTTP responses. It verifies create-only request
preconditions, persisted references, generation-pinned reads, private temporary
files, exception cleanup, failed-insert deletion, safe errors, and pending cloud
events. The GCS Compose override also passed cloud-mode sign-in/2FA, controlled
failure with invalid ADC, and existing local downloads while cloud uploads are
selected. These local harnesses remain in the repository's ignored `tests/` folder.

A live dashboard upload/download to the user's bucket has not been performed:
this workspace has no local Google Cloud CLI/ADC login yet. Complete the identity
and login steps above, then run the supplied connection checks before enabling
cloud uploads for normal use. The successful Cloud Shell notification test is
separate evidence of the bucket-to-topic path.

