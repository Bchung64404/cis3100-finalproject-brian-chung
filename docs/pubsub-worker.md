# Connect the local worker to Pub/Sub

After verifying this pipeline, follow [Vertex AI image tagging](vertex-image-tags.md)
for the next section of the original project document.

The Storage adapter and bucket notifications are already working. This section
adds a separate pull subscription and a worker identity, then starts the consumer
on your Windows computer. Cloud Run and AI analysis remain later sections.

**1. Create the subscription and worker account — Cloud Shell, Bash**

Run this before uploading the files you want the worker to process:

```bash
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud services enable pubsub.googleapis.com iamcredentials.googleapis.com

gcloud pubsub subscriptions create asset-processing \
  --topic=asset-uploaded \
  --ack-deadline=180 \
  --message-retention-duration=7d \
  --min-retry-delay=5s \
  --max-retry-delay=60s

gcloud iam service-accounts create asset-worker \
  --display-name="Smart Asset Worker"
```

If either resource already exists, keep it and continue with the permission
commands. Resolve any other error before continuing. This subscription is
separate from `asset-uploaded-review`; manual pulls on the review subscription
do not consume the worker's copy.

```bash
gcloud storage buckets add-iam-policy-binding \
  gs://project-d4e834ce-bfc0-4d01-9d9-smart-assets \
  --member="serviceAccount:asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="roles/storage.objectViewer"

gcloud pubsub subscriptions add-iam-policy-binding asset-processing \
  --member="serviceAccount:asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="roles/pubsub.subscriber"

gcloud iam service-accounts add-iam-policy-binding \
  asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com \
  --member="user:$(gcloud config get-value account)" \
  --role="roles/iam.serviceAccountTokenCreator"
```

The worker can read bucket objects and consume this subscription. It cannot
upload/delete originals, publish messages, or administer the bucket/subscription.
Its PostgreSQL login is still restricted to asset inspection and event completion.

**2. Sign in as the worker locally — Windows PowerShell**

Use a separate Google CLI configuration directory to preserve the web account's
existing credentials. Run this whole block, completing the browser prompts with
the same Google user used in step 1:

```powershell
$assetPreviousGoogleConfig = $env:CLOUDSDK_CONFIG
$assetWorkerGoogleConfig = Join-Path $env:APPDATA 'gcloud-asset-worker'
try {
    $env:CLOUDSDK_CONFIG = $assetWorkerGoogleConfig
    gcloud auth login
    gcloud config set project project-d4e834ce-bfc0-4d01-9d9
    gcloud auth application-default login --impersonate-service-account=asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com
} finally {
    $env:CLOUDSDK_CONFIG = $assetPreviousGoogleConfig
}
$assetWorkerAdc = Join-Path $assetWorkerGoogleConfig 'application_default_credentials.json'
Test-Path -LiteralPath $assetWorkerAdc
$assetWorkerAdc.Replace('\', '/')
```

Expected: `True` and the worker credential-file path. Copy the path, not its
contents. If any login command failed, resolve that failure before continuing.
No service-account JSON key download is required.

**3. Add the worker settings to `.env`**

Keep your existing web credentials and database/email settings. Add:

```dotenv
PUBSUB_SUBSCRIPTION=asset-processing
GOOGLE_WORKER_ADC_FILE=C:/Users/Bchun/AppData/Roaming/gcloud-asset-worker/application_default_credentials.json
```

Use the actual path printed in step 2 if it differs. `GOOGLE_ADC_FILE` remains
the web application's credential file; `GOOGLE_WORKER_ADC_FILE` is the worker's.
Both files stay outside the repository and are mounted read-only.

**4. Start the consumer — Windows PowerShell**

From the project folder with Docker Desktop running:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait

docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml logs --tail=30 pubsub-worker
```

Use all three files for this mode. The original `ai-worker` still handles local
records; the new `pubsub-worker` handles cloud notifications. The web application
continues to use its own identity. `pubsub_worker_started` indicates startup;
the service becomes healthy after successful polling. Inspect any
`pubsub_infrastructure_error` entries if startup does not become healthy.

Common causes are a missing/unreadable worker ADC file, expired developer login,
missing Subscriber/Viewer/Token Creator grants, or a subscription created in the
wrong project. Do not post credential contents when reporting errors.

**5. Test a fresh upload — browser**

1. Open `http://localhost:8081/dashboard.php` and sign in.
2. Upload a small PNG, PDF, or WAV **after creating the new subscription**.
3. Click **Refresh status**. Normally processing finishes within seconds, but
   notification delivery and network requests can take longer.
4. Expand **File details** and confirm a checksum and image dimensions, PDF page
   count, or audio information appear.
5. Download the original and check that it still opens correctly.

Logs should show `processing`, `completed`, and `notification_completed` with
asset/event IDs. Completion still means file inspection; Vertex AI has not been
added. The same inspection code handles local files and downloaded cloud files.

The new subscription does not automatically receive old, already-published
notifications. Earlier cloud uploads may remain queued. Re-upload an earlier
test file to create a new asset and notification; the old original stays
downloadable. Historical replay is not implemented in this milestone.

**6. Test queuing and recovery — Windows PowerShell and browser**

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml stop pubsub-worker
```

Upload another file and confirm it stays queued. Then:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml start pubsub-worker
```

Refresh the dashboard and confirm it completes. Avoid manually pulling with
`--auto-ack` from `asset-processing`: that would consume the worker's message
without processing it. Continue using `asset-uploaded-review` for manual checks.

For a one-poll diagnostic while the service is stopped:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml run --rm --no-deps pubsub-worker php /app/worker/pubsub-run.php --once
```

This can process one real delivery. A successful empty poll also exits zero; it
does not prove a particular upload has completed. Check the dashboard/results.

When these tests pass, local Pub/Sub-driven cloud inspection is ready to review.
See [the implementation walkthrough](pubsub-worker-design.md) for message
matching, transaction boundaries, retries, and duplicate handling.
