# Phase 1, fourth milestone: container builds and non-root runtimes

The final-project web server, PHP-FPM, worker, and migration command now run as
unprivileged Linux users. PHP and worker extensions are built in separate Docker
stages; the runtime stages receive the compiled modules and runtime libraries.
The Nginx image uses the Alpine base. Runtime PHP/worker compiler tools are removed.

## Build and start

The public address and command remain the same:

```powershell
docker compose -f docker-compose.final.yml up -d --build --wait
docker compose -f docker-compose.final.yml ps -a
```

Open `http://localhost:8081`. Container recreation may require signing in again:
PHP sessions and temporary upload bytes live in `/tmp`, which is intentionally
ephemeral. Account records, asset metadata, and completed upload bytes remain in
the existing PostgreSQL/upload named volumes. No schema migration was added in
this milestone.

## How files and services work together

| File | Responsibility |
| --- | --- |
| `docker/php/Dockerfile` | Compile PDO MySQL/PostgreSQL extensions in the builder stage, copy modules into the runtime stage, provision UID 33 upload storage, and select `USER www-data`. |
| `docker/php/fpm.conf` | Start PHP-FPM in the foreground without root-only user switching; keep its PID in `/tmp`, retain Docker environment settings, and send errors to container logs. |
| `docker/nginx/Dockerfile` | Build an Alpine-based static/FastCGI server, copy configuration and public files, and select `USER nginx`. |
| `nginx/nginx.conf` | Configure logs, the Nginx PID, and buffering/cache temporary paths for an unprivileged read-only runtime. |
| `nginx/final.conf` | Listen on container port 8080 and forward PHP requests to `php-app:9000`; retain the 12 MiB request cap. |
| `docker/worker/Dockerfile` | Keep media tools and compiled extensions while removing compiler/build executables from its runtime. |
| `docker-compose.final.yml` | Publish host port 8081 to Nginx port 8080, apply read-only roots and bounded tmpfs mounts, drop capabilities, and disable privilege escalation. |

Request flow is now:

```text
Browser localhost:8081
  -> Nginx container port 8080, UID 101
  -> PHP-FPM container port 9000, UID 33
  -> PostgreSQL / private upload volume

Worker UID 33 -> restricted database login + read-only upload volume
```

Container port 8080 is inside the final-project network; it does not take over
host port 8080 used by the original MySQL lab configuration. Both can still run
together. Static CSS/JS files are served by Nginx; PHP scripts are executed by
PHP-FPM. Both images include public application files, so they also run without
the development source-code bind mounts.

## Permissions and writable storage

| Service | Runtime identity | Writable locations |
| --- | --- | --- |
| Nginx | UID 101 (`nginx`) | `/tmp`, bounded to 64 MiB |
| PHP-FPM | UID 33 (`www-data`) | `/tmp` up to 128 MiB, plus the existing private upload volume |
| Worker | UID 33 (`www-data`) | `/tmp` up to 64 MiB; uploaded files are mounted read-only |
| Migration command | UID 33 (`www-data`) | `/tmp` up to 32 MiB; schema changes use its separate database role |

All four application services have read-only root filesystems, all Linux
capabilities dropped, and `no-new-privileges`. Source/configuration mounts remain
read-only. PHP/worker use the same numeric UID so existing uploads with mode
`0600` remain readable without changing their ownership or permissions.

Linux identity and SQL permissions are independent: the migration process runs
without Linux root while its database login still has the privileges needed for
schema/role provisioning. The web and worker database grants are unchanged.
The PostgreSQL service keeps its official initialization and persistent volume.

`clear_env = no` is required in this FPM pool so configured database and SMTP
variables reach the PHP request workers. PHP continues using sessions and upload
temporary files under `/tmp`; FPM itself also writes its PID there. Nginx uses
its own `/tmp` for request buffers and PID rather than modifying `/var/cache`
or `/var/run`. Its static configuration needs no root-time entrypoint scripts.

Build-time package installation and directory ownership setup still run as root
inside the image build. The final `USER` directive controls the running service.
Removing tools inherited from a base image removes them from the effective
filesystem, but parent image layers still contain their bytes; this is not a
claim that deleting base packages alone produces a much smaller download.

## Health and validation

Nginx now checks an HTTP request to its own port 8080, exercising PHP/database
availability. PHP retains its schema-before-start and FastCGI socket check; the
worker retains its successful-loop heartbeat. An unhealthy Docker status reports
a problem; it does not itself cause an automatic restart.

Disposable tests verified normal registration, email verification, initial and
returning-user 2FA, session regeneration, uploads above 1 MiB, request limits,
background image/PDF/audio processing, downloads, logout, and static assets.
After container recreation, reauthentication and original-file downloads still
worked. Built images were also tested without source bind mounts.

Runtime inspection confirmed nonzero UIDs, read-only roots, capability removal,
no privilege escalation, allowed/denied write paths, and absence of `gcc`, `make`,
and `pg_config`. The existing MySQL account and migration suites passed using the
shared non-root PHP image. Test scripts remain ignored under the existing policy.

The original lab Nginx and Cloud Run Apache Dockerfile are not changed by this
local milestone; the final-project cloud runtime belongs to the cloud phase.

References: [Docker multi-stage builds](https://docs.docker.com/build/building/multi-stage/),
[PHP-FPM configuration](https://www.php.net/manual/en/install.fpm.configuration.php),
and [unprivileged Nginx runtime paths](https://github.com/nginx/docker-nginx-unprivileged/blob/main/README.md).
