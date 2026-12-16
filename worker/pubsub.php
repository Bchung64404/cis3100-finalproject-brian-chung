<?php
require_once __DIR__ . '/notifications.php';

function asset_pubsub_subscription(): Google\Cloud\PubSub\Subscription
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $project = getenv('GOOGLE_CLOUD_PROJECT') ?: '';
    $name = getenv('PUBSUB_SUBSCRIPTION') ?: '';
    if (!preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $project)
        || !preg_match('/^[A-Za-z][A-Za-z0-9._~+%-]{2,254}$/D', $name)) {
        throw new RuntimeException('A valid project and PUBSUB_SUBSCRIPTION ID are required.');
    }
    // Explicit REST transport: the non-root image does not require a gRPC extension.
    $client = new Google\Cloud\PubSub\PubSubClient([
        'projectId' => $project, 'transport' => 'rest', 'logger' => false,
        // GAPIC resolves ADC before its generated client supplies default scopes.
        // Impersonated ADC must request scopes when minting the service-account token.
        'credentialsConfig' => ['scopes' => ['https://www.googleapis.com/auth/cloud-platform']],
    ]);
    return $client->subscription($name);
}

/** One in-flight delivery per process, with no acknowledgment before committed results. */
function consume_pubsub_once(PDO $pdo, object $subscription, string $bucket, ?callable $inspect = null): bool
{
    $options = ['retrySettings' => ['retriesEnabled' => false, 'noRetriesRpcTimeoutMillis' => 20000]];
    try { $messages = $subscription->pull(['maxMessages' => 1] + $options); }
    catch (Google\Cloud\Core\Exception\DeadlineExceededException $e) { return false; }
    foreach ($messages as $message) {
        $subscription->modifyAckDeadline($message, 300, $options);
        $published = $message->publishTime();
        $outcome = handle_storage_notification($pdo, $message->attributes(), (string) $message->data(),
            $published instanceof DateTimeInterface ? $published->format(DateTimeInterface::RFC3339_EXTENDED) : '', $bucket, $inspect);
        if ($outcome['action'] === 'ack') { $subscription->acknowledge($message, $options); }
        else { $subscription->modifyAckDeadline($message, $outcome['delay'], $options); }
        worker_log('notification_' . $outcome['reason'], $outcome['asset_id'] ?? null, null,
            $outcome['event_id'] ?? null, $message->id());
    }
    return count($messages) > 0;
}
