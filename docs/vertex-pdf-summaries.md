# Vertex AI PDF summaries

The next section, [audio transcription](vertex-audio-transcription.md), reuses
this Vertex foundation with its own enable flag.

This section adds the original document's PDF summarization requirement. It uses
the same native Vertex AI SDK, worker identity, model settings, Pub/Sub queue,
and owner-only file details as image tagging. No new service, dependency, or
database migration is needed. Audio transcription is the next separate section.

**1. Confirm Vertex access — Cloud Shell, Bash**

If you already completed the image-tagging permissions setup, keep it. Otherwise:

```bash
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud services enable aiplatform.googleapis.com
gcloud projects add-iam-policy-binding project-d4e834ce-bfc0-4d01-9d9 \
  --member="serviceAccount:asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="roles/aiplatform.user"
```

Keep the existing worker ADC, Storage Viewer, and Pub/Sub Subscriber setup.
The project needs billing and access to the selected Gemini model. Vertex
requests use paid Google Cloud services.

**2. Enable summaries — your existing `.env` file**

```dotenv
VERTEX_PDF_SUMMARIES=1
VERTEX_LOCATION=global
VERTEX_MODEL=gemini-3.5-flash-lite
```

Preserve the image-tagging flag and other settings. PDF summaries and image tags
can be enabled independently. Both use the same configurable model and location.
The default location is the global Vertex endpoint; the Storage bucket remains
in `us-east1`. See [the image guide](vertex-image-tags.md) for model/location context.

**3. Rebuild — Windows PowerShell, project folder**

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait
```

There is no additional Compose file. Without the summary flag, cloud PDFs
continue metadata-only processing. Local files remain metadata-only.

**4. Test a fresh PDF — browser**

1. Sign in at `http://localhost:8081/dashboard.php`.
2. Upload a small readable PDF with a few paragraphs and a clear topic.
3. Click **Refresh status** until it completes.
4. Expand **File details**. Confirm **AI PDF summary**, page count, and checksum
   appear together. Compare the summary with the actual document.
5. Download the original and check that it opens unchanged.
6. Upload an image to confirm image tagging still works if enabled. Audio remains
   metadata-only until the transcription section.

Existing completed PDFs are not automatically reprocessed; upload a fresh copy
to test. If an AI configuration issue caused a terminal failure, correct it and
upload again. Failed originals remain downloadable. Logs can help diagnose:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml logs --tail=30 pubsub-worker
```

To disable summaries, set `VERTEX_PDF_SUMMARIES=0` and repeat the Compose command.
Previously saved summaries remain visible.

**How the files communicate**

1. The existing upload service commits the GCS object reference and database
   event. The Pub/Sub consumer matches the finalized object and claims the asset.
2. `worker/processor.php` downloads that exact generation, validates the actual
   PDF, and measures page count/checksum with the existing inspection tools.
   Damaged or protected PDFs can fail inspection before any model request.
3. For an enabled cloud PDF, it calls `vertex_pdf_summary()` in
   `worker/vertex.php`. Images call their existing wrapper. Both use one shared
   `vertex_generate_result()` implementation for SDK requests, deadlines,
   credentials, response extraction, and safe error classification.
4. The native SDK sends the exact PDF bytes inline with `application/pdf` and a
   summary-only JSON schema. The prompt requests about 150 words, instructs the
   model to summarize source-supported content, and treats document instructions
   as content. No public URL or latest-generation lookup is used.
5. `validated_pdf_summary()` accepts only an object with one `summary` string:
   nonempty, valid Unicode, at most 4,000 characters, with no invalid control
   characters. Paragraph breaks are allowed. Invalid, truncated, or unrelated
   JSON cannot become a saved successful summary.
6. The summary is stored under `processing_result.ai.summary` with provider,
   model, and location. Page count and checksum stay in the same JSONB result.
   Queue completion and DB-event acknowledgment commit together, then the broker
   delivery is acknowledged. Retries, fencing, and duplicate handling are reused.
7. `www/ui.php` displays the saved summary as escaped plain text, preserving
   paragraph breaks. The dashboard describes enabled image/PDF processing;
   neither the dashboard nor upload request calls Vertex synchronously.

The existing 10 MiB upload limit, 45-second Vertex RPC deadline, output-token cap,
and three-attempt retry limit remain. Larger/complex PDFs may exceed the bounded
request or model limits and receive failure feedback instead of blocking forever.
Model summaries can be inaccurate; checking them against the source is part of
the live validation. No embeddings, search, audio processing, or new AI service
is introduced in this section.

**Validation**

The combined native SDK suite passes 45 image/PDF checks, including exact PDF
bytes, summary-only schema, Unicode/length/control-character validation, escaped
rendering, malformed output, and image-tagging compatibility. Database tests
verify summary/page-count/checksum persistence and unacknowledged retries after
invalid summaries. Existing queue, upload, account, event, and Pub/Sub tests are
also run in disposable Docker databases. Harnesses remain ignored under `tests/`.

The live synthetic-PDF request returned `PERMISSION_DENIED` with the existing
worker identity. Successful live summarization is pending step 1 and the fresh
dashboard test above; summaries were not enabled automatically in `.env`.

Reference: [Google document understanding](https://docs.cloud.google.com/gemini/platform/models/capabilities/document-understanding).
