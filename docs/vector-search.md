# Search your assets

This section adds HNSW cosine indexes, semantic text search, and image queries
that can retrieve related images, PDF summaries, and audio transcripts. It uses
the vectors generated in [the previous section](vertex-embeddings.md).

## 1. Allow the web identity to embed queries

The worker still generates stored asset vectors. Search runs in the web service
with its own ADC, so the web identity also needs prediction permission. Do not
copy the worker credentials into the web service.

For this project's existing `asset-web` identity, run these once in Cloud Shell
or a terminal with an authorized Google Cloud CLI login:

```bash
gcloud iam roles create assetSearchPredictor \
  --project=project-d4e834ce-bfc0-4d01-9d9 \
  --title="Asset search predictor" \
  --description="Run embedding predictions for authenticated asset searches." \
  --permissions=aiplatform.endpoints.predict \
  --stage=GA

gcloud projects add-iam-policy-binding project-d4e834ce-bfc0-4d01-9d9 \
  --member="serviceAccount:asset-web@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="projects/project-d4e834ce-bfc0-4d01-9d9/roles/assetSearchPredictor" \
  --condition=None
```

The custom role contains only `aiplatform.endpoints.predict`. If the role already
exists, inspect it with `gcloud iam roles describe assetSearchPredictor
--project=project-d4e834ce-bfc0-4d01-9d9` rather than recreating it. IAM changes can
take time to propagate. Query inference incurs Vertex charges.

## 2. Enable search and rebuild

Keep the existing embedding and AI settings. Add this setting to `.env`:

```dotenv
ASSET_SEARCH_ENABLED=1
VERTEX_EMBEDDING_LOCATION=us-east1
```

Then, from the project directory in Windows PowerShell:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait
```

Migration 007 adds both indexes without changing assets or regenerating vectors.
The migration runner also checks index validity, operator class, column, and
predicate. The normal local startup applies it automatically. Do not delete
database volumes to apply this migration. Search defaults to off on a new checkout.

## 3. Check connectivity

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml exec php-app php /var/www/scripts/check-search.php
```

Expect `vertex_query: passed`, `text_dimensions: 768`, and both index names. This
uses a synthetic sentence and prints no user data. For a failure, check the web
ADC's identity, prediction permission, model access, region, and migration 007.

## 4. Review in the application

1. Upload a few clearly different files, including an image and a PDF describing
   a related subject. Wait for **Embeddings: Generated**. Older files with NULL
   vectors cannot appear until uploaded again.
2. Open **Search your files** from the dashboard. Select **Text description**,
   describe a subject, and check the ranked results and original downloads.
3. Select **Query image** and submit a related JPEG or PNG. Query images must be
   at most 1 MiB and 4096 pixels on either side. Their pixel embeddings can match
   image vectors and text vectors from PDF summaries or audio transcripts.
4. Confirm another account cannot see these results. Even administrators search
   only their own files; downloads retain their separate ownership check.
5. Try an unsupported image or an empty description. The page should show useful
   feedback. Wait at least five seconds between valid searches.

Query images use PHP's temporary upload only. They are sent to Vertex, never
inserted as assets, never uploaded to GCS, and are removed by PHP after the
request. Queries use POST, so query text is not placed in the URL.

## How the files communicate

`www/search.php` uses the existing login/session and CSRF protection. It validates
the selected input, applies a five-second session cooldown, and calls
`www/asset_search.php`. The cooldown is a small session safeguard, not a global
quota system. Invalid CSRF or malformed inputs do not invoke Vertex.

Text searches use `gemini-embedding-001` with `RETRIEVAL_QUERY` and 768 dimensions;
stored text uses the matching `RETRIEVAL_DOCUMENT` task. Image queries use
`multimodalembedding@001` with 1408 dimensions. The two spaces are kept separate.
`www/embedding_client.php` shares the native SDK transport, model IDs, bounded
RPC, error handling, and vector validation with `worker/embeddings.php`.

The search service then queries PostgreSQL using prepared parameters. Owner,
completed status, non-NULL vector, metadata version, and matching model are all
filtered within the query before its limit of ten. The selected vector column
comes from a fixed allowlist. Raw coordinates and storage credentials are never
rendered in results. Existing UI helpers escape names and analysis text, and
existing `download.php` rechecks ownership when a result is downloaded.

Migration 007 creates one partial HNSW index per vector column, both using
`vector_cosine_ops`. Queries order directly by cosine distance (`<=>`) so
PostgreSQL can use the matching index. The planner may prefer an exact scan for
a small account/data set; tests also verify that both index paths are available.
Search enables strict iterative scans to help filtered HNSW queries return
enough owned matches, with a bounded scan budget and three-second SQL timeout.
Settings are transaction-local and do not leak into later database work.

HNSW is approximate: results are nearest candidates, not guaranteed relevant
matches or a confidence percentage. Large, heavily filtered data sets can return
fewer than ten results within the scan budget. The multimodal model's short
English text window still limits document/audio cross-modal coverage, as
documented in the embedding section. No historical backfill, chunking, or
translation is added here. Uploads remain asynchronous; only an explicit search
request waits for its single bounded query-embedding call and database lookup.

## Validation

Local ignored harnesses test SDK tasks/dimensions, invalid inputs, ordering,
ownership filtering before LIMIT, model compatibility, read-only vector access,
and HNSW query plans. HTTP checks exercise authentication, CSRF, spoofed/oversize
images, escaped output, text/image queries, cooldown, and no query-asset writes.
Existing embedding, Pub/Sub, migration, upload, and container checks cover the
shared-client refactor. Live tests use synthetic inputs and disposable databases.

References: [pgvector HNSW and filtering](https://github.com/pgvector/pgvector),
[Vertex text embedding tasks](https://docs.cloud.google.com/gemini/platform/models/embeddings/get-text-embeddings),
[prediction-only custom roles](https://docs.cloud.google.com/vertex-ai/docs/general/access-control).
