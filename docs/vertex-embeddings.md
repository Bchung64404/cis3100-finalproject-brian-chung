# Generate asset embeddings

This section fills the existing `vector(768)` and `vector(1408)` fields through
the native Vertex AI PHP SDK. Search controls and HNSW indexes remain the next
section, documented in [vector-search.md](vector-search.md). Existing completed
records are preserved and not automatically reprocessed.

**1. Check prerequisites**

The pgvector migration and live image tagging, PDF summaries, and transcription
should already work. The same worker ADC and `roles/aiplatform.user` permission
are used; no new service account, API key, or cloud service is introduced.
Generating embeddings makes additional paid Vertex requests.

The implementation verified both required vector sizes with live synthetic image
and text input in `us-east1`. Model access and quotas can vary by project.

**2. Configure your existing `.env`**

```dotenv
VERTEX_IMAGE_TAGGING=1
VERTEX_PDF_SUMMARIES=1
VERTEX_AUDIO_TRANSCRIPTION=1
VERTEX_EMBEDDINGS=1
VERTEX_EMBEDDING_LOCATION=us-east1
```

Keep all existing settings. Each file needs its matching AI result before it can
be embedded. Embeddings default to off on a checkout without the flag. Generation
and embedding locations are separate: the Gemini analysis model can use `global`
while these embedding requests use `us-east1`.

**3. Rebuild — Windows PowerShell**

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait
```

No migration beyond 006 or additional Compose file is needed. To disable new
embedding generation, set `VERTEX_EMBEDDINGS=0` and rerun this command. Existing
completed vectors remain stored.

**4. Test new files**

1. Sign in at `http://localhost:8081/dashboard.php` and upload a small clear image.
2. Refresh until Completed. File details should show the existing tags/metadata
   plus **Embeddings: Generated**.
3. Upload a short readable PDF and short spoken-audio recording; confirm the
   summary/transcript and embedding status appear together.
4. Music/silence with an empty transcript remains a valid completion but displays
   **Not generated: no intelligible speech**. No zero vectors are substituted.
5. Check totals with this read-only command:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml exec php-app php /var/www/scripts/check-embeddings.php
```

`text_vectors` and `multimodal_vectors` should increase for new assets with AI
content. Both `invalid_*` counts should be zero. The checker prints aggregate
counts only, not embeddings, filenames, or source text. Old completed uploads
need a fresh upload to exercise this pipeline; historical backfill is not included.

**How the files communicate**

1. `worker/processor.php` keeps the generation-pinned local file available while
   producing the existing tags, summary, or transcript. If embeddings are enabled
   for a cloud asset, it calls `worker/embeddings.php` before temporary-file cleanup.
2. `vertex_asset_embeddings()` sends AI text to `gemini-embedding-001` with
   `RETRIEVAL_DOCUMENT`, explicit 768-dimensional output, and auto-truncation.
   The result records whether the service truncated the input. Image text uses
   its tags; documents use their summaries; audio uses its transcript.
3. For the 1408-dimensional field, images use `multimodalembedding@001` with a
   temporary bounded JPEG prepared from the original pixels. The model resizes
   images to 512 pixels, so the worker prepares that size before sending it.
   This also supports WebP originals without sending an unsupported WebP request.
4. PDFs/audio use text input to the **same** multimodal model. That makes these
   vectors comparable to image vectors in later cross-modal retrieval. Its text
   window is short (32 tokens, English); the worker sends a bounded prefix of up
   to 32 words/256 characters, and the model may shorten it further. Metadata
   explicitly marks `short_text_prefix`, not full-document/audio coverage. The
   separate 768-dimensional vector covers more of the AI text. Vectors from the
   two different models must never be compared directly.
5. `validated_embedding()` accepts only finite numeric nonzero arrays of exactly
   the required dimensions, rejects float32 overflow, and L2-normalizes the vector.
   Model/location/source/dimension/truncation provenance is saved in
   `processing_result.embeddings`; raw vectors are not duplicated in that JSON.
6. `worker/queue.php` stores both vector columns, AI JSON, terminal status, and
   DB-event acknowledgment in one fenced transaction. An acknowledgment failure
   rolls everything back. Retry/failure states clear partial vectors. A stale
   processing token cannot overwrite the replacement claim's vectors.
7. The Pub/Sub consumer acknowledges only after terminal DB state is committed.
   Cloud claims now have a four-minute lease, a five-minute broker deadline, and
   matching shutdown/health allowances for the extra bounded RPCs. Local claims
   keep their two-minute lease. Each embedding RPC has a 20-second deadline and
   no SDK retries; existing queue attempts bound rate-limit/transient retries.
8. `www/ui.php` displays saved embedding readiness in owner-scoped file details.
   It does not load or display thousands of vector coordinates. The web login
   retains read-only vector access; generation/writes use the restricted worker.

Each processing attempt can repeat inference if it crashes before committing.
This is not exactly-once billing or execution. Known completed message duplicates
remain idempotent. Long or non-English texts have documented model limitations;
this section does not add chunking, translation, historical replay, or search.

**Validation**

The SDK suite verifies native Predict requests, exact dimensions, normalization,
prepared visual input, shared-space PDF/audio text, no-speech skipping, malformed
vectors, rate limits, and cleanup. Database tests cover atomic persistence,
acknowledgment rollback, stale fencing, no partial retry vectors, and provenance
without duplicated coordinate JSON. Existing application and Pub/Sub suites also
run in disposable databases. Harnesses remain ignored under `tests/`.

Live synthetic requests returned valid 768- and 1408-dimensional vectors using
the existing worker identity in `us-east1`. Fresh dashboard uploads still provide
the application-level acceptance check for the user's own assets.

References: [text embeddings](https://docs.cloud.google.com/gemini/platform/models/embeddings/get-text-embeddings),
[multimodal embeddings and limits](https://docs.cloud.google.com/gemini/platform/models/embeddings/get-multimodal-embeddings).
