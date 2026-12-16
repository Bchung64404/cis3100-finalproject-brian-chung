# Deploy the final project to Cloud Run

This section deploys the final-project web service and authenticated HTTP worker
in `us-east1`. The MySQL lab service, its build trigger, and the local Docker
application remain separate. Merge-triggered final-project CI/CD is the next
section; this section provides a repeatable manual deployment.

Deployed application: [open the cloud account portal](https://smart-asset-web-faj2arthhq-ue.a.run.app).

## Services and identities

| Resource | Identity | Responsibility |
| --- | --- | --- |
| `smart-asset-web` | `asset-web` | Public login/dashboard, GCS uploads/downloads, query embeddings |
| `smart-asset-worker` | `asset-worker` | Private HTTP processing, Vertex analysis/embeddings, DB results |
| `smart-asset-migrate` job | `asset-migrator` | Apply schema changes before services start |
| Pub/Sub authenticated caller | `asset-push-invoker` | Invoke only the worker service |
| Cloud image build | `asset-builder` | Read staged source, write final image repository, write build logs |

All identities belong to `project-d4e834ce-bfc0-4d01-9d9`. Runtime identities use
Cloud Run credentials from the metadata server; no ADC JSON keys are copied into
the images. Database and SMTP values come from Secret Manager. Only the web
identity can read SMTP credentials, and neither runtime can read migration credentials.

Cloud event resources are isolated from local development:

- Bucket: `project-d4e834ce-bfc0-4d01-9d9-smart-assets-cloud`, private, `us-east1`.
- Topic: `asset-uploaded-cloud`, finalized objects under `assets/` only.
- Push subscription: `asset-processing-cloud`, 300-second acknowledgment deadline.
- Images: `us-east1-docker.pkg.dev/project-d4e834ce-bfc0-4d01-9d9/smart-asset-images/`.

Both services have zero minimum instances and at most two instances per revision.
The web service accepts two concurrent requests per instance; the worker accepts
one. Each has one vCPU and 512 MiB. Request deadlines are 90 seconds for the web
service and 300 seconds for the worker. These limits keep the small Cloud SQL
instance's connection count bounded. Cloud SQL retains its own running charges;
Cloud Run services can scale to zero.

## Review the deployed application

1. Open the **Web application** URL printed by the deployment script. Register
   a new cloud account, verify its email, and connect an authenticator. Local
   accounts were not imported. Mail uses the existing SMTP settings.
   Deployment tests temporarily created and removed accounts 1 and 2; PostgreSQL
   does not reuse consumed identity values, so the first real account can be #3.
   Gaps in account IDs are normal and do not mean local accounts were copied.
2. Upload a small image, PDF, or short audio file. Upload returns after storing
   the original and its queued DB record; it does not wait for Vertex processing.
3. Refresh status until Completed. Check tags/summary/transcript, embedding
   readiness, and the original download.
4. Upload several distinct files and test text search and a JPEG/PNG image query.
   Only files owned by the signed-in account can appear.
5. Sign out and sign back in. Sessions are stored in PostgreSQL, so container
   replacement does not discard login/2FA progress. Cookies are Secure, HttpOnly,
   and SameSite=Lax. Session IDs rotate after 2FA and password changes.
6. Open the worker URL without an identity token. Cloud Run should reject the
   request before PHP runs. The Pub/Sub invoker has access only to that service.

The public password page now supports authenticated password changes only. It
requires the current password and CSRF token and always targets the session's
account. The old email-only reset was unsafe for public deployment and has been
removed; this section does not add an email-based password recovery flow.

For the first cloud administrator, register through `adminRegister.php` and verify
the email. Then start the authenticated maintenance proxy and an interactive SQL
client from the project folder:

```powershell
docker compose -f docker-compose.cloudsql.yml up -d cloudsql-proxy
docker run --rm -it --network smart-asset-cloudsql-tools_default --env-file .secrets/cloudsql-migration.env postgres:17 psql
```

Replace the example email below with your verified administrator-request email,
then paste this SQL. The update succeeds only when no administrator exists:

```sql
BEGIN;
LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE;
UPDATE users SET role = 'admin'
WHERE lower(email) = lower('you@example.com')
  AND role = 'admin_pending' AND emailverified = 1
  AND NOT EXISTS (SELECT 1 FROM users WHERE role = 'admin');
COMMIT;
```

Expect `UPDATE 1`. Exit with `\q`, then sign in again. The fresh cloud database
has no administrator by default; existing administrators approve subsequent
requests through `admin.php`. Stop the local proxy with
`docker compose -f docker-compose.cloudsql.yml down` after maintenance.

## Build and deploy again

Run from the repository root in Windows PowerShell. Use a fresh tag for each
source revision; do not push `.env`, `.secrets`, backups, or local database files.
The new `.gcloudignore` excludes them from build uploads.

Only the root `/vendor/` directory is excluded: Composer installs those PHP
dependencies during the build. The separate `www/assets/vendor/` directory
contains Bootstrap and must be uploaded with the application. The web image
build checks that Bootstrap CSS/JavaScript and the application stylesheet are
present, so a missing UI dependency fails the build before deployment.

```powershell
$imageTag = "deploy-$(Get-Date -Format yyyyMMdd-HHmmss)"
gcloud.cmd builds submit --project=project-d4e834ce-bfc0-4d01-9d9 --config=cloudbuild.cloudrun-images.yaml --service-account=projects/project-d4e834ce-bfc0-4d01-9d9/serviceAccounts/asset-builder@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com --substitutions="_IMAGE_TAG=$imageTag"
if ($LASTEXITCODE -ne 0) { throw 'Image build failed' }
./scripts/deploy-cloudrun.ps1 -ImageTag $imageTag
```

The script deploys and executes the migration job first. A migration failure
stops deployment. It then deploys the private worker, grants its single invoker,
creates/updates authenticated Pub/Sub delivery, deploys the web app, and sets the
correct `APP_URL` for verification links. Public configuration is in
`deployment/cloudrun-*.env.yaml`; secret bindings name version 1 in Secret Manager.
Rotate a secret by creating a new version and updating its deployment binding.

The one-time infrastructure and IAM setup has already been performed for this
project. Reusing this configuration in another project requires its own service
accounts, bucket, notification topic/subscription, SQL setup, secret values, and
role bindings. Do not point two database environments at the same subscription.

## How the application fits together

`docker/cloudrun/Dockerfile` has shared dependency/extension stages and separate
web/worker targets. Composer and compilers stay in build stages. Both services
run Apache on port 8080 as UID 33. Only the worker image includes FFmpeg/Poppler.
Startup scripts check schema access before accepting traffic. Cloud SQL is
attached through `/cloudsql/<instance-connection-name>`; the existing PDO adapter
already accepts this Unix socket path.

Migration 008 adds `web_sessions`. `database/sessions.php` implements PHP's
session and timestamp interfaces. It stores binary-safe session data with an
expiry, locks an ID across requests using a database advisory lock, and deletes
the old ID on logout/rotation. The web role can access sessions; the worker cannot.
`www/db.php` selects this backend only when configured. Local/MySQL development
continues using file sessions. `verify_2fa.php` now uses that shared initialization
instead of opening a file session itself.

Cloud Storage publishes the finalized object reference. Pub/Sub signs an OIDC
token as `asset-push-invoker`; Cloud Run verifies it and checks `run.invoker`
before forwarding to the worker. The Pub/Sub service agent may mint tokens only
for that invoker identity. `worker/http/index.php` bounds the HTTP body and calls
`worker/push.php`, which validates the wrapped subscription/message before
reusing the existing notification matching, lease, inspector, and fenced commit.

HTTP 204 acknowledges a terminal/ignored delivery. HTTP 503 asks Pub/Sub to retry
pending or transient work, including the upload-commit race. Inspection failures
retain the existing three-attempt policy. Duplicates after a DB commit are
acknowledged without repeating AI calls. A crash before commit can repeat
inference; execution/billing is not exactly once. Worker logs go to stderr for
HTTP requests so they cannot accidentally send HTTP 200 before the final status.

The worker still calls Vertex through the native PHP SDK, then writes analysis
JSON and both vectors in the same transaction as DB completion/event acknowledgment.
The dashboard and search use their existing owner-scoped queries and downloads.
Cloud Run changes the hosting and delivery mechanism, not these application rules.

## Operations

```powershell
gcloud.cmd run services list --project=project-d4e834ce-bfc0-4d01-9d9 --region=us-east1
gcloud.cmd run services logs read smart-asset-worker --project=project-d4e834ce-bfc0-4d01-9d9 --region=us-east1 --limit=20
gcloud.cmd run jobs executions list --job=smart-asset-migrate --project=project-d4e834ce-bfc0-4d01-9d9 --region=us-east1
```

## Verification performed

The deployed migration job succeeded. Generated PNG, readable PDF, and synthesized
speech uploads returned in about 0.5-1.1 seconds and were processed through the
real authenticated Pub/Sub push path. All three saved AI output and 768/1408
vectors in Cloud SQL. Text search, image-to-document search, owner downloads,
and rejection of another account's download passed. A duplicate broker message
left attempts/results/vectors unchanged. An anonymous worker call returned 403.

Login survived replacement of the actual web revision; logout invalidated the
session afterward. Local tests also passed 13 session lifecycle/locking checks,
29 cross-container authentication/password checks, and existing application and
notification regressions. One live text search returned a transient provider
failure and passed on retry; no permanent configuration change was needed.

Only generated test media/accounts were used for these checks and were removed
afterward. SMTP authentication also passed from the deployed web image/identity
without sending an email. Automated deployment tests did not send verification
emails; create your account to review that flow. Local user and asset fingerprints were unchanged after
migration 008; a pre-deployment backup remains in the ignored `backups/` folder.

References: [Cloud Run container contract](https://docs.cloud.google.com/run/docs/container-contract),
[authenticated Pub/Sub push](https://docs.cloud.google.com/pubsub/docs/authenticate-push-subscriptions).
