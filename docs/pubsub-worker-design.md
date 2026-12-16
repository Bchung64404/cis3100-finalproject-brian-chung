# Pub/Sub worker implementation

The consumer uses the official PHP Pub/Sub SDK over REST. It runs locally as a
separate non-root service. It is not an HTTP push endpoint or a Cloud Run
deployment. Configure it with [the setup checklist](pubsub-worker.md).

## Follow one uploaded file

1. `www/upload.php` calls `www/asset_service.php`. Its GCS adapter stores the file
   under `assets/<opaque-key>` and returns the bucket/object/generation reference.
   The service inserts the asset and its existing version-2 DB event together.
2. Cloud Storage sends an `OBJECT_FINALIZE` notification to `asset-uploaded`.
   Pub/Sub stores the delivery in the separate `asset-processing` subscription.
   No synchronous call from the web page to the worker is introduced.
3. `worker/pubsub-run.php` opens a worker-only database connection and creates
   the subscription client through `worker/pubsub.php`. It polls one delivery at
   a time with a 20-second RPC timeout and no SDK RPC retries. Empty polls and
   idle pull deadlines are normal. Infrastructure failures log a safe code/class
   and retry after five seconds without acknowledging the delivery.
4. Before processing, `pubsub.php` extends the broker deadline to 300 seconds.
   `worker/notifications.php` validates the event type, configured bucket, opaque
   object name, numeric generation, payload format, bounded JSON metadata, and
   agreement between attributes and JSON. Non-assets and malformed messages are
   acknowledged and ignored; message data never supplies an arbitrary local path.
5. The handler finds the exact bucket/object/generation in PostgreSQL and joins
   its internal event. It then calls `claim_asset()` in `worker/queue.php` with
   that event ID and the `gcs` backend. Cloud claims require an explicit event;
   the original local polling worker continues claiming only local assets.
6. The shared `process_claimed_asset()` verifies the internal event and invokes
   the existing inspector. `www/gcs_storage.php` downloads the recorded generation
   into a bounded private temporary file and removes it afterward. Images, PDFs,
   and audio use the same checks/tools as before. Enabled Vertex analysis and
   embedding stages run while this temporary original remains available.
7. `finish_asset()` saves terminal results/errors and acknowledges the DB event
   in one transaction, fenced by the current processing token. After observing
   committed terminal state, `pubsub.php` acknowledges the Pub/Sub delivery.
8. The dashboard reads the saved asset state through the existing owner-scoped
   query. The three-file Compose configuration enables cloud-processing feedback.
   Original downloads still require ownership and the web identity's GCS access.

## Recovery and duplicate delivery

- GCS can notify before the upload transaction commits. Unknown references are
  deferred ten seconds for up to 15 minutes from the message's publish time.
  Unmatched messages older than this grace period are acknowledged with an
  `unmatched_expired` log entry. This bounds orphan notification retries; an upload
  transaction delayed longer than the grace period needs operator replay/re-upload.
- Known assets are matched regardless of notification age. Completed or failed
  assets with acknowledged DB events are acknowledged without inspecting again.
  This also covers a broker ACK failure after a successful database commit.
- Cloud claims use a four-minute database lease (local claims remain two minutes),
  three-attempt limit,
  retry scheduling, and token fencing. Active claims and future retries are
  deferred rather than acknowledged. An expired claim can be recovered by a
  later delivery; repeated crashes become a stored terminal failure.
- Temporary inspection failures leave both the DB event and broker delivery
  pending. Permanent failures acknowledge both after saving the failure. A
  database completion/acknowledgment error rolls back and prevents broker ACK.
- DB and broker acknowledgments cannot share a transaction. Committing DB state
  first and recognizing completed duplicates closes the usual ACK-outage window.
  A redelivery can still run inspection after a crash before DB completion; only
  a current token can save a result. This is not exactly-once execution.
- Pulling one delivery avoids holding a batch while individual files process.
  The 300-second broker deadline and token fencing protect bounded current
  inspection and Vertex work. Longer-running pipelines will need renewed leases and
  broker deadlines; this consumer does not periodically extend them today.
- SIGTERM stops new polling and lets current work finish within the 240-second
  container grace period. The heartbeat advances after a successful poll/delivery,
  not after a failed authentication request. All SDK errors omit raw credential,
  object URL, ack ID, and payload details from logs.

## Files and configuration

| File | Responsibility |
| --- | --- |
| `composer.json`, `composer.lock` | Add the official Pub/Sub SDK; existing image build stages install the lockfile. |
| `worker/notifications.php` | Validate and match Storage notifications; decide acknowledge/defer from DB state. |
| `worker/pubsub.php` | REST subscription creation, one-message pull, broker deadlines, and acknowledgments. |
| `worker/pubsub-run.php` | CLI lifecycle, restricted DB connection, heartbeat, safe errors, and graceful stop. |
| `worker/queue.php` | Shared claims/inspection with backend isolation and existing transactional completion. |
| `docker-compose.pubsub.yml` | Opt-in cloud consumer with its own read-only credentials, no upload-volume mount, and non-root restrictions. |
| `.env.example` | Subscription ID and separate worker ADC host path. |
| `www/dashboard.php`, `www/upload.php` | Show queued/background processing feedback when the consumer is enabled. |

No new migration or account privileges are needed. The worker uses the SQL role
already provisioned by previous migrations; cloud IAM adds only object Viewer
on the bucket and Subscriber on its own subscription. It does not reuse the web
service account. New subscriptions cover future messages; historical replay and
dead-letter routing are not added here. Pub/Sub retention limits still apply.

## Validation

The 41-check local Pub/Sub suite uses disposable PostgreSQL data, the actual inspection
code, and the official SDK over controlled REST responses. It covers malformed
and non-asset notifications, payload/reference matching, upload-commit races,
concurrent claim deferral, lease recovery, bounded retries, permanent failure,
duplicate completion, and DB/broker acknowledgment outages. SDK request assertions
verify base64/protobuf decoding, one-message pulls, deadline extension, deferral,
and ACK IDs. Local account/upload/worker/event regressions are also run.

Live verification requires the subscription and worker ADC setup in the checklist.
The consumer is not activated on the user's running stack until those are ready.
The existing Cloud Storage application remains available in its two-file mode.

References: [Storage delivery guarantees](https://docs.cloud.google.com/storage/docs/pubsub-notifications),
[PHP subscription API](https://docs.cloud.google.com/php/docs/reference/cloud-pubsub/latest/Subscription),
[pull subscriptions](https://docs.cloud.google.com/pubsub/docs/pull).
