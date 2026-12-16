<?php
require_once __DIR__ . '/notifications.php';

/** Cloud Run IAM authenticates the caller before this bounded Pub/Sub envelope parser. */
function parse_push_notification(string $body, string $subscription): array
{
    if (strlen($body) > 131072) { throw new LengthException('Push envelope is too large.'); }
    $envelope = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($envelope) || ($envelope['subscription'] ?? null) !== $subscription) {
        throw new InvalidArgumentException('Unexpected push subscription.');
    }
    $message = $envelope['message'] ?? null;
    if (!is_array($message) || !is_string($message['data'] ?? null) || strlen($message['data']) > 87384
        || !is_array($message['attributes'] ?? null) || count($message['attributes']) > 100
        || !is_string($message['publishTime'] ?? null) || strlen($message['publishTime']) > 64) {
        throw new InvalidArgumentException('Invalid push message.');
    }
    foreach ($message['attributes'] as $key => $value) {
        if (!is_string($key) || !is_string($value) || strlen($key) > 256 || strlen($value) > 1024) {
            throw new InvalidArgumentException('Invalid push attributes.');
        }
    }
    $data = base64_decode($message['data'], true);
    if ($data === false || strlen($data) > 65536) { throw new InvalidArgumentException('Invalid push data.'); }
    return ['attributes' => $message['attributes'], 'data' => $data, 'publishTime' => $message['publishTime']];
}

function handle_push_request(PDO $pdo, string $body, string $subscription, string $bucket, ?callable $inspect = null): int
{
    try { $message = parse_push_notification($body, $subscription); }
    catch (InvalidArgumentException|JsonException|LengthException $e) {
        // Only IAM-authorized callers reach here. Malformed deliveries cannot become valid on retry.
        worker_log('push_ignored', null, get_class($e)); return 204;
    }
    $result = handle_storage_notification($pdo, $message['attributes'], $message['data'], $message['publishTime'], $bucket, $inspect);
    worker_log('push_' . $result['reason'], $result['asset_id'] ?? null, null, $result['event_id'] ?? null);
    return $result['action'] === 'ack' ? 204 : 503;
}
