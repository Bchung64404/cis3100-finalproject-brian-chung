# Cloud SQL PostgreSQL

This section prepares the final project's cloud database. Local Docker remains
the development database; Cloud Run will use this new database in the next
section. No local accounts or upload records are automatically copied.

## Resources

| Setting | Value |
| --- | --- |
| Project | `project-d4e834ce-bfc0-4d01-9d9` |
| Instance | `smart-asset-postgres` |
| Engine | PostgreSQL 17 |
| Region | `us-east1` |
| Edition/tier | Enterprise, `db-f1-micro`, single zone |
| Storage | 10 GiB SSD, automatic growth disabled |
| Automated backups | Disabled for this class instance |
| Database | `smart_assets` |
| Connection | `project-d4e834ce-bfc0-4d01-9d9:us-east1:smart-asset-postgres` |

This is a small class-project configuration, without high availability. It has
ongoing database/storage charges; see [Cloud SQL pricing](https://cloud.google.com/sql/pricing).
The stopped MySQL lab instance and existing lab Cloud Run service are separate.

Creation command for reference; do not repeat it for an existing instance:

```powershell
gcloud sql instances create smart-asset-postgres --project=project-d4e834ce-bfc0-4d01-9d9 --database-version=POSTGRES_17 --edition=ENTERPRISE --tier=db-f1-micro --region=us-east1 --availability-type=zonal --storage-type=SSD --storage-size=10 --no-storage-auto-increase --ssl-mode=ENCRYPTED_ONLY
```

The instance has no authorized network entries. The Auth Proxy authenticates
with IAM and encrypts its connection to Cloud SQL. The maintenance proxy has no
host port; its plaintext PostgreSQL listener is reachable only on its isolated
Docker network. `PGSSLMODE=disable` applies to that private proxy hop, not the
upstream Cloud SQL connection. Do not connect directly to the public database IP.

## Database users and secrets

Three passwords are generated independently and stored in Secret Manager:

| Database login | Secret | Purpose |
| --- | --- | --- |
| `asset_app` | `smart-asset-app-db-password` | Account pages, asset insertion/read access, search |
| `asset_worker` | `smart-asset-worker-db-password` | Asset processing and vector writes; no account access |
| `asset_migrator` | `smart-asset-migration-db-password` | Schema setup and maintenance only |

The application and worker roles are created through SQL as ordinary logins,
rather than using Cloud SQL's default administrative permissions for new built-in
users. Only the migration login is created through the Cloud SQL administration
API. The migration runner grants the same restricted permissions used locally.

Cloud IAM and SQL login permissions are different checks: `roles/cloudsql.client`
allows a service identity to establish the tunnel; its database username/password
still determines which SQL operations are allowed. Web and worker retain their
separate identities. Each runtime identity has Secret Manager access only to its
matching database password. Cloud Run will mount that secret in the next section;
neither runtime receives the migration password.

Ignored `.secrets/cloudsql-migration.env`, `cloudsql-app.env`, and
`cloudsql-worker.env` hold local maintenance settings. They are separate from
the existing `.env`, so normal local Compose commands still use PostgreSQL in
Docker. For a fresh environment, [the example](cloud-sql.env.example) documents
the migration variables. Never print passwords into logs or commit these files.

## Check the prepared database

From the project folder in Windows PowerShell:

```powershell
docker compose -f docker-compose.cloudsql.yml up -d cloudsql-proxy
docker compose -f docker-compose.cloudsql.yml run --rm db-tools /var/www/scripts/check-cloudsql.php
```

Expect the cloud database name, login, PostgreSQL/pgvector versions, migration
count, and two search indexes. The checker reads schema metadata only, not user
rows. To view safe proxy connection feedback:

```powershell
docker compose -f docker-compose.cloudsql.yml logs --tail=20 cloudsql-proxy
```

The database should initially contain no application accounts or assets. Later
cloud application testing will use newly created accounts and files. A transfer
of existing local data is a separate explicit operation.

## How setup works

`docker-compose.cloudsql.yml` is a standalone maintenance stack. It uses the
existing PHP image, read-only source mounts, a non-root proxy, and ignored cloud
database environment files. It does not replace the local Compose stack or start
a second Pub/Sub consumer against the local subscription.

`scripts/bootstrap-postgres-app.php` uses the migration connection to create the
ordinary application login, rejects administrative or inherited role privileges,
and revokes public schema creation. Repeating it validates the existing login;
it does not reset passwords. After bootstrap, the existing migration runner
applies migrations 001-007 and provisions the restricted worker role.

The setup commands, already performed for the prepared environment, are:

```powershell
docker compose -f docker-compose.cloudsql.yml run --rm db-tools /var/www/scripts/bootstrap-postgres-app.php
docker compose -f docker-compose.cloudsql.yml run --rm db-tools /var/www/scripts/migrate.php
docker compose -f docker-compose.cloudsql.yml run --rm db-tools /var/www/scripts/migrate.php --check
```

The original pgvector migration installs the managed `vector` extension. Its
available version can differ from local Docker; both vector sizes, cosine HNSW
indexes, and filtered search settings are verified against the live cloud
database. Asset processing JSON uses the same schema as local development.

Live verification on 2026-12-16 reported PostgreSQL 17.12, pgvector 0.8.7, all
seven migrations, and both search indexes. Eighteen disposable bootstrap checks
and fourteen managed-database checks passed, covering JSON parsing, HNSW plans,
repeatability, and restricted web/worker SQL operations. No local data was copied.

To stop only these local maintenance containers after checking:

```powershell
docker compose -f docker-compose.cloudsql.yml down
```

Stopping the proxy does not stop or delete the Cloud SQL instance. When the class
project is idle, the database can be stopped deliberately with
`gcloud sql instances patch smart-asset-postgres --activation-policy=NEVER
--project=project-d4e834ce-bfc0-4d01-9d9`; start it with `ALWAYS` before testing.
Storage and retained backup charges can remain while stopped.

References: [Auth Proxy connection model](https://docs.cloud.google.com/sql/docs/postgres/sql-proxy),
[managed PostgreSQL extensions](https://docs.cloud.google.com/sql/docs/postgres/extensions).
