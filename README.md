# Smart Asset Management Platform

A PHP application for private file uploads, asynchronous AI analysis, and
semantic text/image search, running locally with Docker and on Google Cloud.

[Open the deployed application](https://smart-asset-web-faj2arthhq-ue.a.run.app).

## Cloud Run deployment configuration

The three YAML files in [deployment/](deployment/) contain public configuration only.
Database and SMTP passwords are bound from Secret Manager at deployment time.
The existing MySQL lab Dockerfile and `cloudbuild.yaml` remain separate.

The final-project web and worker use `docker/cloudrun/Dockerfile`, with the
`web` and `worker` targets. Both run Apache on port 8080 as UID 33, install
Composer dependencies in a separate stage, and copy compiled PHP extensions
without runtime compilers. The worker target additionally includes FFmpeg and
Poppler. Cloud Run provides the writable temporary directory.

Cloud image builds use `cloudbuild.cloudrun-images.yaml`, the `asset-builder`
identity, and the `smart-asset-images` Artifact Registry repository in `us-east1`.
The build identity can read staged sources, write that repository, and emit logs;
it has no runtime database credentials or Cloud Run deployment role.

Deployment order is: build/push images, execute the migration job, deploy the
private worker, configure its authenticated push subscription, and deploy the
public web service. Both services use Cloud SQL socket mounts and their separate
runtime identities. Only the web service is publicly invokable.

The cloud bucket/topic/subscription names end in `-cloud`, separating the cloud
database's notifications from the existing local development consumer. Keep the
local Compose configuration pointed at its original bucket/subscription.

The web service sets `SESSION_BACKEND=pgsql` and secure session cookies. Local
development keeps file sessions. Migration 008 adds the session store; the
worker has no session or account table access. No session affinity is required.

See [the deployment walkthrough](docs/cloud-run.md) for commands and review,
[local setup](docs/final-project-local.md) for Docker development, and
[Cloud SQL setup](docs/cloud-sql.md) for database configuration.
