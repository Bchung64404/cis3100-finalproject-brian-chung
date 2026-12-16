# Phase 1, first milestone: PostgreSQL account portal

This milestone runs the existing account portal on PostgreSQL before adding asset
uploads. Registration, email verification, authenticator setup and sign-in,
dashboard access, and administrator approval/revocation use the existing pages.
The next completed milestones add [private local uploads](local-uploads.md) and
[background file inspection](local-worker.md), followed by
[non-root container runtimes](container-runtime.md). Phase 2 begins with the
[storage interface and durable local events](storage-events.md), followed by the
[GCS storage adapter and local authentication setup](cloud-storage.md) and the
[local Pub/Sub consumer](pubsub-worker.md). The first AI section adds
[Vertex image tagging](vertex-image-tags.md), followed by
[PDF summaries](vertex-pdf-summaries.md) and
[audio transcription](vertex-audio-transcription.md). The next database section
adds the [pgvector storage foundation](pgvector-foundation.md) and
[Vertex embedding generation](vertex-embeddings.md), followed by
[HNSW indexes and text/image search](vector-search.md), then the
[Cloud SQL database setup](cloud-sql.md) and [Cloud Run deployment](cloud-run.md).
Final-project CI/CD remains a later group. Live AI acceptance
tests require the documented Vertex permissions and model access.

## How the services start

`docker-compose.final.yml` is a standalone Compose file. It has its own project
name, network, and PostgreSQL named volume, and serves the portal on localhost
port 8081 by default. The existing MySQL Compose file still serves the lab setup.

1. `postgres-db` initializes a fresh PostgreSQL 17 database and creates a separate
   application login through `docker/postgres/010-app-role.sh`.
2. Once PostgreSQL is healthy, `migrate` runs the PostgreSQL migrations with the
   privileged migration account.
3. The migration runner grants the application account CRUD access to `users`,
   use of its identity sequence, and read access to migration history. The upload
   milestone also grants SELECT/INSERT on assets and use of its identity sequence.
4. PHP uses the application login to check the schema before starting PHP-FPM.
5. Non-root Nginx starts after PHP is healthy, listens on internal port 8080,
   and forwards PHP requests to `php-app:9000`. Host port 8081 is unchanged.
6. `ai-worker` starts with its own restricted database login and reads committed
   uploads through a read-only mount of the shared upload volume.

No database port is published to the host. The local migration account is the
PostgreSQL image's bootstrap superuser; it is supplied only to the database and
migration service. The web application receives an ordinary database login.
Cloud IAM/database provisioning will be handled in the cloud phase.

## Configure and start

From the repository root, add the PostgreSQL entries from `.env.example` to your
existing `.env`. Use distinct application and migration usernames and passwords.
Keep the existing MySQL and SMTP settings. Do not replace a populated `.env` with
the example or commit real passwords.

```dotenv
PGDATABASE=smart_assets
PGUSER=asset_app
PGPASSWORD=<unique-application-password>
PG_MIGRATION_USER=asset_migrator
PG_MIGRATION_PASSWORD=<different-migration-password>
PG_WORKER_USER=asset_worker
PG_WORKER_PASSWORD=<different-worker-password-at-least-16-characters>
FINAL_HTTP_PORT=8081
FINAL_APP_URL=http://localhost:8081
```

`FINAL_APP_URL` controls the verification links in outgoing email. If you change
the port or hostname, change both settings consistently. Existing SMTP settings
are reused; without valid SMTP settings, the account is created and the page
reports that delivery failed.

```powershell
docker compose -f docker-compose.final.yml config --quiet
docker compose -f docker-compose.final.yml up -d --build
docker compose -f docker-compose.final.yml ps -a
```

Open `http://localhost:8081/register.php` or
`http://localhost:8081/adminRegister.php`. Follow the normal verification and
authenticator flow. Provisioning the first trusted administrator is documented
in [admin-access.md](admin-access.md); subsequent applicants use approval controls.

Use these commands to inspect startup and check the schema:

```powershell
docker compose -f docker-compose.final.yml logs migrate php-app
docker compose -f docker-compose.final.yml exec php-app php /var/www/scripts/migrate.php --check
```

To apply a future committed migration while managing application traffic:

```powershell
docker compose -f docker-compose.final.yml run --rm migrate
```

To stop this stack while keeping its database:

```powershell
docker compose -f docker-compose.final.yml down
```

The PostgreSQL image only runs initialization scripts on an empty data directory.
Changing `.env` after initialization does not change existing database passwords
or create renamed roles. Update an existing installation through a trusted
database connection and keep its configuration in sync. Do not delete volumes
to resolve credential or migration errors.

## Compatibility and migration behavior

`DB_DRIVER` defaults to `mysql`. The final-project Compose file explicitly sets
`DB_DRIVER=pgsql` and supplies `PGHOST`, `PGPORT`, `PGDATABASE`, `PGUSER`, and
`PGPASSWORD`. `PGSSLMODE` is supported; this local private Docker network uses
`disable`. Cloud configuration must choose appropriate TLS settings later.

The common `scripts/migrate.php` entry point dispatches to the PostgreSQL runner
when selected. PostgreSQL migrations are stored in `database/postgres/migrations`;
the original MySQL migrations and their checksums are unchanged. PostgreSQL uses
transactions so failed DDL and its migration-history writes roll back together.
An advisory lock serializes runners. Checks reject changed migration checksums,
unknown history, pending migrations, and required account-schema drift.
`--check` does not apply SQL or grant permissions.

`database/users.php` builds allowlisted, explicit SELECT aliases so the pages
continue receiving keys such as `FirstName` and `Role` on both engines. The
database columns use ordinary unquoted identifiers. Email lookup and PostgreSQL's
unique index both ignore case. Name/password fields and existing role values,
including `admin_pending`, retain their application behavior. SELECT existence
checks use `fetchColumn()` rather than driver-dependent row counts.

The PostgreSQL database starts empty. Existing MySQL accounts are not copied or
modified. Importing them is a separate operation that must preserve IDs, password
hashes, roles, verification state, and authenticator secrets, then advance the
PostgreSQL identity sequence. The runner refuses automatic adoption of an
existing users table without migration history. It does not support `--baseline`.

This first milestone introduces PostgreSQL. The linked later milestones add
asset storage, pgvector, embedding generation, and text/image vector search.
The existing Cloud Run Dockerfile/pipeline still targets the MySQL lab application.

## Validation

The local test scripts remain ignored by the existing `/tests/` Git policy:

- `tests/unit/run.php`: existing pure account, authenticator, and escaping tests.
- `tests/postgres-foundation.php`: fresh initialization, repeat migrations,
  restricted application privileges, checksum/schema drift, failed-DDL rollback,
  and configuration rejection. Requires a fresh disposable PostgreSQL database
  named `admin_workflow_test` and the fixture roles/passwords in that script.
- `tests/admin-workflow.php`: real HTTP registration, verification, first-time and
  returning-user 2FA, access checks, administrator changes, and concurrency on
  both engines. With `WORKFLOW_SCHEMA_READY=1`, uses the initialized empty schema.
- `tests/database-setup.php`: existing MySQL migration/baseline regression suite.

These suites use disposable test databases, temporary fixture credentials, and no
real SMTP delivery. Actual Compose startup is also checked separately through
Nginx/PHP with a fresh PostgreSQL volume.

Reference behavior: [PostgreSQL identifiers](https://www.postgresql.org/docs/17/sql-syntax-lexical.html)
and [PDO SELECT row counts](https://www.php.net/manual/en/pdostatement.rowcount.php).
