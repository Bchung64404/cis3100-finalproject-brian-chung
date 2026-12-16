<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/database/connection.php';
require_once __DIR__ . '/pubsub.php';
$args = array_slice($argv, 1);
if (count($args) > 1 || ($args && $args[0] !== '--once')) {
    fwrite(STDERR, "Usage: php worker/pubsub-run.php [--once]\n"); exit(2);
}
$bucket = getenv('GCS_BUCKET') ?: '';
if (database_driver() !== 'pgsql' || (getenv('ENV_MODE') ?: 'local') !== 'cloud'
    || !preg_match('/^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$/D', $bucket)) {
    fwrite(STDERR, "Pub/Sub worker requires PostgreSQL, ENV_MODE=cloud, and GCS_BUCKET.\n"); exit(2);
}
$stopping = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stopping) { $stopping = true; });
    pcntl_signal(SIGINT, function () use (&$stopping) { $stopping = true; });
}
$pdo = null; $subscription = null;
worker_log('pubsub_worker_started');
while (!$stopping) {
    try {
        if ($pdo === null) {
            $pdo = database_connection();
            $pdo->exec("SET statement_timeout TO '10s'"); $pdo->exec("SET lock_timeout TO '5s'");
            $pdo->query('SELECT id, storage_generation, processing_token FROM assets LIMIT 0');
            $pdo->query('SELECT id, payload, acknowledged_at FROM asset_events LIMIT 0');
        }
        $subscription = $subscription ?? asset_pubsub_subscription();
        $worked = consume_pubsub_once($pdo, $subscription, $bucket);
        if (file_put_contents('/tmp/pubsub-worker-heartbeat', (string) time()) === false) {
            throw new RuntimeException('Pub/Sub heartbeat is unavailable.');
        }
        if ($args) { break; }
        if (!$worked && !$stopping) { sleep(2); }
    } catch (Throwable $e) {
        // Never log credentials, ack IDs, notification bodies, or raw SDK errors.
        $code = $e instanceof PDOException ? (string) $e->getCode()
            : ($e instanceof Google\Cloud\Core\Exception\ServiceException ? 'cloud_' . $e->getCode() : get_class($e));
        worker_log('pubsub_infrastructure_error', null, $code);
        $pdo = null; $subscription = null;
        if ($args) { exit(1); }
        if (!$stopping) { sleep(5); }
    }
}
worker_log('pubsub_worker_stopped');
