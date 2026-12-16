# Vertex AI foundation and image tagging

After this section, [PDF summarization](vertex-pdf-summaries.md) uses the same SDK
foundation and worker identity with its own enable flag.

This section adds the document's image-tagging requirement using Google's native
Vertex AI PHP SDK (`google/cloud-ai-platform`). PDF summaries and audio
transcription are subsequent sections. Existing files keep their saved results;
enable tagging, then upload a new image to test it.

**1. Enable the API and worker permission — Cloud Shell, Bash**

```bash
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud services enable aiplatform.googleapis.com
gcloud projects add-iam-policy-binding project-d4e834ce-bfc0-4d01-9d9 \
  --member="serviceAccount:asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="roles/aiplatform.user"
```

Keep the worker's existing Storage Viewer and subscription Subscriber grants.
The web identity does not need Vertex access. Billing and model access must be
available for the project. AI requests use paid Google Cloud services.

**2. Enable tagging in `.env` — Windows**

Keep existing settings and add/update:

```dotenv
VERTEX_IMAGE_TAGGING=1
VERTEX_LOCATION=global
VERTEX_MODEL=gemini-3.5-flash-lite
```

The model/location are configurable because availability changes. Google's
current [model guide](https://docs.cloud.google.com/gemini/platform/models/guides/gemini-3-5-flash-lite)
documents this model for tagging and recommends the global endpoint. Your bucket
and other regional resources stay in `us-east1`; the AI request uses `global`.
If your project requires regional processing, select a supported model/location
in Model Garden before enabling this setting. No API key is needed; the SDK uses
the worker's existing impersonated ADC with explicit cloud-platform scopes.

**3. Rebuild using the same three Compose files — PowerShell**

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait
```

This installs the locked SDK into the images and passes the settings only to the
cloud consumer and dashboard. The local worker continues metadata-only inspection.
Tagging defaults to off when `VERTEX_IMAGE_TAGGING` is absent or `0`.

**4. Test a fresh image — browser**

1. Sign in at `http://localhost:8081/dashboard.php`.
2. Upload a small clear JPEG, PNG, or WebP image showing recognizable objects.
3. Click **Refresh status** until processing completes.
4. Expand **File details**. Confirm **AI image tags**, dimensions, and checksum
   appear together.
5. Download the original and confirm it is unchanged.
6. Upload a PDF or audio file to confirm its existing metadata inspection still
   works. Summaries and transcripts are not part of this section.

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml logs --tail=30 pubsub-worker
```

Temporary AI failures, rate limits, and invalid JSON use the existing bounded
three-attempt retry flow. Configuration/access errors and blocked images save
controlled failure feedback. A failed image remains downloadable. After fixing
a configuration issue, upload it again to create a new job. Previously completed
records are not automatically re-tagged. To disable tagging, set the flag to `0`
and rerun the Compose command; do not remove the other cloud settings.

**How the files interact**

- `worker/processor.php` downloads the recorded GCS generation through the storage
  adapter, validates its actual MIME/size, and computes the existing metadata.
  Only new cloud images call `worker/vertex.php` when tagging is enabled.
- `vertex.php` builds native SDK protobuf requests for `generateContent`. It
  supplies the exact downloaded bytes inline, so model reads cannot silently use
  a different object generation. The image is not made public. Requests include
  a JSON response schema, a 2,048-token output cap, a 45-second RPC deadline,
  explicit OAuth scopes, and no SDK retries. The queue controls retries.
- The model response must have one complete candidate and a JSON object whose
  only field is `tags`: one to ten strings, each up to 40 characters containing
  letters, numbers, spaces, or hyphens. Duplicate tags are collapsed. Malformed,
  truncated, blocked, or arbitrary extra output never becomes saved successful
  AI data. Prompt text treats instructions inside images as content, not commands.
- Validated tags plus provider/model/location are nested under `ai` in the
  existing `assets.processing_result` JSONB column. No migration is necessary.
  Dimensions and checksum are retained in the same result. Until a retry succeeds,
  no partial result is marked Completed.
- `worker/queue.php` still commits the final result and DB-event acknowledgment
  together. `worker/pubsub.php` acknowledges the broker only after observing
  terminal committed state. Existing fencing and duplicate handling are reused.
- `www/ui.php` renders tags as escaped text in the owner-scoped file details.
  `www/dashboard.php` explains that image tagging is enabled while PDFs/audio
  remain metadata-only. The web process never invokes the model.

This does not introduce semantic search, embeddings, PDF summaries, audio
transcripts, or a Cloud Run deployment. Those remain separate required sections.
The existing PostgreSQL result column is used locally; Cloud SQL deployment is
still a later project section.

SDK reference: [PredictionServiceClient](https://docs.cloud.google.com/php/docs/reference/cloud-ai-platform/latest/V1.Client.PredictionServiceClient).

**Validation performed**

The native SDK tests passed 27 checks for request serialization, exact image
bytes, structured JSON, validation, blocked/truncated responses, rate limits,
permission errors, and safe rendering. Five database integration checks confirm
tags and metadata commit together and rate limits remain queued without an event
acknowledgment. Existing migration, upload, account, worker, and Pub/Sub suites
also passed. Test harnesses remain in the repository's ignored `tests/` folder.

A live request using a synthetic image and the existing worker credentials
returned `PERMISSION_DENIED`. Complete step 1 before enabling tagging; the feature
was not enabled in the running application during implementation. A fresh
dashboard upload after setup is still required to verify successful live tagging.
