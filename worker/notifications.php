<?php
require_once __DIR__ . '/queue.php';

const NOTIFICATION_COMMIT_GRACE_SECONDS = 900;

/** Validate Storage's attributes and JSON; never trust notification-supplied paths. */
function storage_notification_reference(array $attributes, string $data, string $bucket): ?array
{
    if (($attributes['eventType'] ?? null) !== 'OBJECT_FINALIZE'
        || ($attributes['bucketId'] ?? null) !== $bucket
        || ($attributes['payloadFormat'] ?? null) !== 'JSON_API_V1'
        || !is_string($attributes['objectId'] ?? null)
        || !preg_match('/^assets\/[a-f0-9]{64}$/D', $attributes['objectId'])
        || !is_string($attributes['objectGeneration'] ?? null)
        || !preg_match('/^[1-9][0-9]{0,19}$/D', $attributes['objectGeneration'])
        || strlen($data) > 65536) { return null; }
    try { $payload = json_decode($data, true, 16, JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { return null; }
    if (!is_array($payload) || ($payload['bucket'] ?? null) !== $bucket
        || ($payload['name'] ?? null) !== $attributes['objectId']
        || ($payload['generation'] ?? null) !== $attributes['objectGeneration']) { return null; }
    return ['bucket' => $bucket, 'object' => $attributes['objectId'], 'generation' => $attributes['objectGeneration']];
}

function notification_asset(PDO $pdo, array $reference): ?array
{
    $q = $pdo->prepare("SELECT a.*, e.id AS event_id, e.payload AS event_payload, e.acknowledged_at
        FROM assets a JOIN asset_events e ON e.asset_id = a.id
        WHERE a.storage_backend = 'gcs' AND a.storage_bucket = ? AND a.storage_object = ? AND a.storage_generation = ?");
    $q->execute([$reference['bucket'], $reference['object'], $reference['generation']]);
    return $q->fetch() ?: null;
}

/** Only terminal DB state permits a broker acknowledgment for an actual asset. */
function notification_is_finished(array $asset): bool
{
    return in_array($asset['status'], ['completed', 'failed'], true) && $asset['acknowledged_at'] !== null;
}

/** Return a broker disposition; the caller performs ACK or deadline deferral. */
function handle_storage_notification(PDO $pdo, array $attributes, string $data, string $publishTime, string $bucket, ?callable $inspect = null): array
{
    $reference = storage_notification_reference($attributes, $data, $bucket);
    if ($reference === null) { return ['action' => 'ack', 'reason' => 'ignored', 'delay' => 0]; }
    try { $published = new DateTimeImmutable($publishTime); }
    catch (Exception $e) { return ['action' => 'ack', 'reason' => 'invalid_time', 'delay' => 0]; }
    if ($publishTime === '' || $published->getTimestamp() > time() + 300) {
        return ['action' => 'ack', 'reason' => 'invalid_time', 'delay' => 0];
    }
    $asset = notification_asset($pdo, $reference);
    if ($asset === null) {
        // GCS can publish before the web transaction commits. Orphan notifications expire.
        $recent = time() - $published->getTimestamp() < NOTIFICATION_COMMIT_GRACE_SECONDS;
        return ['action' => $recent ? 'retry' : 'ack', 'reason' => $recent ? 'awaiting_commit' : 'unmatched_expired', 'delay' => $recent ? 10 : 0];
    }
    $context = ['asset_id' => (int) $asset['id'], 'event_id' => $asset['event_id']];
    if (notification_is_finished($asset)) { return $context + ['action' => 'ack', 'reason' => 'already_finished', 'delay' => 0]; }
    $claimed = claim_asset($pdo, $asset['event_id'], 'gcs');
    if ($claimed === null) {
        $latest = notification_asset($pdo, $reference);
        if ($latest !== null && notification_is_finished($latest)) {
            return $context + ['action' => 'ack', 'reason' => 'already_finished', 'delay' => 0];
        }
        return $context + ['action' => 'retry', 'reason' => 'claim_not_ready', 'delay' => 10];
    }
    process_claimed_asset($pdo, $claimed, $inspect);
    $latest = notification_asset($pdo, $reference);
    if ($latest !== null && notification_is_finished($latest)) {
        return $context + ['action' => 'ack', 'reason' => $latest['status'], 'delay' => 0];
    }
    return $context + ['action' => 'retry', 'reason' => 'processing_pending', 'delay' => 10];
}
