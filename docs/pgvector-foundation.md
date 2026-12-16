# pgvector database foundation

After reviewing storage, continue with [Vertex embedding generation](vertex-embeddings.md).

This section implements vector storage from the original document's advanced
capabilities: a 768-dimensional text vector and a 1408-dimensional multimodal
vector. It does not generate embeddings, add HNSW indexes, or expose search yet.

**What was installed**

The final-project database now uses `pgvector/pgvector:1.0.0-pg17-bookworm`.
The pgvector project supplies this PostgreSQL 17 image with the extension files
installed. It keeps the existing PostgreSQL major version, Debian Bookworm
platform, named volume, database name, and login configuration.

Migration `006_add_asset_vectors.sql` enables `vector` in the database and adds:

| Column on `assets` | PostgreSQL type | Meaning |
| --- | --- | --- |
| `text_embedding` | `vector(768)` | Space for a future text embedding. |
| `multimodal_embedding` | `vector(1408)` | Space for a future multimodal embedding. |

Both columns are nullable with no default. Existing assets retain their original
metadata and AI results and start with NULL vectors. NULL means no embedding has
been generated; no artificial zero vectors or production test embeddings are
inserted. PostgreSQL enforces the dimensions when a vector is written.

**Review the installed section — Windows PowerShell**

The implementation session backed up and upgraded this workspace's database.
From the project folder, confirm the schema:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml exec php-app php /var/www/scripts/migrate.php --check
```

Expected: migrations 001–006 are already applied, followed by
`Database schema is ready (PostgreSQL).` This read-only check also verifies the
extension and both vector types, dimensions, nullability, and lack of defaults.

Sign in at `http://localhost:8081/dashboard.php`. Existing files, AI details, and
original downloads should behave as before. There is no new search control in
this section. Normal uploads still work and leave the vector fields NULL.

**Upgrade a different existing checkout**

First back up its database and upload volume. Keep its existing `.env` settings
and named volumes. Then, from PowerShell:

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml stop web-server php-app ai-worker pubsub-worker
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml pull postgres-db
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --wait postgres-db
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml run --rm migrate
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait
```

For a local-only checkout, use just `-f docker-compose.final.yml` and omit the
`pubsub-worker` name from the stop command. Do not use `down --volumes` for an
upgrade; that deletes data. This is a same-major PostgreSQL 17 image change, not
a major-version upgrade or a data import. The migration leaves earlier SQL files
and checksums unchanged. A plain PostgreSQL image without pgvector files cannot
apply migration 006; start the new database image before running migrations.

**How the files communicate**

1. `docker-compose.final.yml` starts PostgreSQL with the pgvector library and
   existing data volume. Having the library in the image does not automatically
   enable the extension in each database.
2. `scripts/migrate.php` dispatches to `scripts/migrate-postgres.php`. It applies
   migration 006 using the migration login, inside the existing transaction and
   checksum-history flow. `CREATE EXTENSION` enables the SQL type, then
   `ALTER TABLE` adds the required columns to the existing assets.
3. `verify_postgres_vectors()` checks catalog metadata before startup can pass.
   It rejects missing fields, wrong dimensions/types, defaults, or NOT NULL
   changes. The web login can run this check without extension-admin privileges.
4. The runner grants the worker UPDATE on these two columns in addition to its
   existing processing columns. It still cannot read accounts, insert/delete
   assets, change ownership/storage references, or administer the schema.
5. The web login keeps SELECT on assets, but its former table-wide INSERT is
   replaced with INSERT on the specific upload metadata columns. It cannot
   forge initial embeddings or UPDATE embeddings. Existing upload-service
   INSERT statements use exactly those allowed metadata fields.
6. The existing worker currently saves metadata and AI JSON without writing
   vectors. The next section will generate embeddings and store them through
   the appropriate worker permissions. Later search will use owner-scoped queries
   and the document's HNSW indexes.

No Google Cloud resources, IAM grants, API calls, or paid inference are needed
for this local schema section. Cloud SQL extension provisioning remains part of
the later cloud-database setup.

**Validation**

The 22-check vector suite covers a populated pre-vector database, repeatable
migrations, preserved accounts/assets/events/AI results, NULL defaults, valid
768/1408-dimensional writes, wrong dimensions, non-finite values, restricted
web/worker privileges, and schema-drift rejection. Existing migration, upload,
worker, event, and authentication checks also run on the new database image.

A separate disposable-volume test confirms the old PostgreSQL 17 image rejects
the unavailable extension without advancing migration history, then the same
volume starts with the pgvector image and upgrades without losing its records.
On this workspace both images reported PostgreSQL 17.12. The real database was
backed up under ignored `backups/`; pre/post-upgrade fingerprints verify all user
records and all original asset fields remained unchanged before services resumed.
Local harnesses remain ignored under `tests/`.

Reference: [pgvector installation and vector storage](https://github.com/pgvector/pgvector).
