# Phase 2, second milestone: private Google Cloud Storage

The web application can now switch uploads between the private local volume and
Google Cloud Storage. Existing local files stay in place. Owner-only downloads
support both record types. Cloud inspection remains queued until the next
Pub/Sub-consumer milestone; the local polling worker skips cloud records.

The user's successful Cloud Shell test already established the bucket-to-topic
notification path. That test used the Cloud Shell identity. The Docker application
needs its own local Application Default Credentials (ADC) before a live app test.

## Project resources

| Setting | Value |
| --- | --- |
| Project ID | `project-d4e834ce-bfc0-4d01-9d9` |
| Region | `us-east1` |
| Private bucket | `project-d4e834ce-bfc0-4d01-9d9-smart-assets` |
| Existing upload notification topic | `asset-uploaded` |
| Existing manual review subscription | `asset-uploaded-review` |
| Proposed web service account | `asset-web@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com` |

## 1. Prepare the web identity in Cloud Shell (Bash)

These are setup commands for a project administrator. If `asset-web` was already
created, skip its creation. The grants can be applied to an existing account.
Use the same Google user for this setup and the local login below.

```bash
export PROJECT_ID="project-d4e834ce-bfc0-4d01-9d9"
export BUCKET="${PROJECT_ID}-smart-assets"
export WEB_SA="asset-web@${PROJECT_ID}.iam.gserviceaccount.com"
gcloud config set project "$PROJECT_ID"
gcloud services enable iamcredentials.googleapis.com

gcloud iam service-accounts create asset-web \
  --display-name="Smart Asset Web"

gcloud storage buckets add-iam-policy-binding "gs://$BUCKET" \
  --member="serviceAccount:$WEB_SA" \
  --role="roles/storage.objectUser"

export DEVELOPER_EMAIL="$(gcloud config get-value account)"
gcloud iam service-accounts add-iam-policy-binding "$WEB_SA" \
  --member="user:$DEVELOPER_EMAIL" \
  --role="roles/iam.serviceAccountTokenCreator"
```

Object User permits object creation, reading, and failed-upload deletion within
this bucket. It does not grant bucket administration. Token Creator permits the
specified developer to impersonate this service account. No service-account key
download is needed. Keep CI/CD identities separate from runtime identities.

References: [Storage roles](https://docs.cloud.google.com/storage/docs/access-control/iam-roles),
[local ADC and impersonation](https://docs.cloud.google.com/docs/authentication/set-up-adc-local-dev-environment).

## 2. Authenticate on Windows (PowerShell)

Install the [Google Cloud CLI](https://docs.cloud.google.com/sdk/docs/install)
locally if `gcloud` is unavailable, then open a new PowerShell window in this
repository. A Cloud Shell login does not create credentials on Windows.

```powershell
gcloud auth login
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud auth application-default login --impersonate-service-account=asset-web@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com

$assetAdcPath = Join-Path $env:APPDATA 'gcloud/application_default_credentials.json'
Test-Path -LiteralPath $assetAdcPath
```

The last command should return `True`. Do not print or share the file's contents.
The locked Google Auth PHP library supports impersonated ADC. It exchanges your
local user credential for short-lived service-account tokens. Your user account
must retain permission to impersonate the service account.

Add/update these entries in your existing ignored `.env`, keeping all database
and SMTP settings. Use the actual absolute Windows path from `$assetAdcPath`,
with forward slashes. If a custom `CLOUDSDK_CONFIG` is configured, use the ADC file
from that configuration instead of the default path.

```dotenv
GOOGLE_CLOUD_PROJECT=project-d4e834ce-bfc0-4d01-9d9
GCS_BUCKET=project-d4e834ce-bfc0-4d01-9d9-smart-assets
GOOGLE_ADC_FILE=C:/Users/Bchun/AppData/Roaming/gcloud/application_default_credentials.json
```

`GOOGLE_ADC_FILE` is a host path, consumed by Compose. The override mounts that
one file read-only at `/run/secrets/google-adc.json` and sets the container's
`GOOGLE_APPLICATION_CREDENTIALS` to that internal path. Credentials never enter
the image, web directory, or source control. An absent host file fails mounting
rather than silently creating a directory. Cloud Run will later use attached
service-account ADC instead of this local file override.

## 3. Apply the migration and enable the override

Back up the PostgreSQL database and local upload volume before upgrading a
populated installation. Migration 005 is additive; it preserves existing local
records, storage keys, accounts, and results. Earlier migrations are unchanged.

From PowerShell in the repository:

```powershell
docker compose -f docker-compose.final.yml run --rm migrate
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml up -d --build --wait
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml exec php-app php /var/www/scripts/check-gcs.php
```

The last command makes a read-only object-list request to verify authentication
and bucket access. It does not require Storage Admin or bucket metadata access.
To test creation, generation-pinned reading, and cleanup as the application:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml exec php-app php /var/www/scripts/check-gcs.php --write-test
```

This explicitly writes a small random `connection-tests/app-*.txt` object, reads
it, and deletes that exact generation. It produces a Storage notification but no
application asset row. A future consumer must ignore non-asset object names.

## 4. Review the actual application

1. Sign in at `http://localhost:8081/dashboard.php`.
2. Upload a supported file. The dashboard explains that cloud inspection is not
   available yet; the file remains queued.
3. Find `assets/<random-64-character-key>` in the private bucket. The original
   display name is retained in PostgreSQL, not used as the object name.
4. Download through the dashboard and compare the original bytes.
5. Confirm an existing local upload still downloads. The web container retains
   the local volume, and each record selects its own storage adapter.
6. Optionally pull the manual review subscription in Cloud Shell to observe the
   notification. This does not complete application processing.

Cloud original downloads continue to require Google credentials even if new
uploads are switched back to local. Running only the base Compose file removes
the credential override; cloud records will return controlled unavailable
feedback until access is configured again. Local originals remain accessible.

To return the application to local uploads:

```powershell
docker compose -f docker-compose.final.yml up -d --build --wait
```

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
