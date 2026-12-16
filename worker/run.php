<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/database/connection.php';
require_once __DIR__ . '/queue.php';

$args = array_slice($argv, 1);
if (count($args) > 1 || ($args && !in_array($args[0], ['--once', '--drain'], true))) {
    fwrite(STDERR, "Usage: php worker/run.php [--once|--drain]\n"); exit(2);
}
if (database_driver() !== 'pgsql' || (getenv('ENV_MODE') ?: 'local') !== 'local') {
    fwrite(STDERR, "The local polling worker requires DB_DRIVER=pgsql and ENV_MODE=local. Pub/Sub consumption is not configured yet.\n"); exit(2);
}
$poll = getenv('WORKER_POLL_SECONDS') ?: '2';
if (!ctype_digit($poll) || (int) $poll < 1 || (int) $poll > 30) {
    fwrite(STDERR, "WORKER_POLL_SECONDS must be between 1 and 30.\n"); exit(2);
}
$stopping = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stopping) { $stopping = true; });
    pcntl_signal(SIGINT, function () use (&$stopping) { $stopping = true; });
}
$pdo = null;
worker_log('worker_started');
while (!$stopping) {
    try {
        if ($pdo === null) {
            $pdo = database_connection();
            $pdo->exec("SET statement_timeout TO '10s'");
            $pdo->exec("SET lock_timeout TO '5s'");
            $pdo->query('SELECT id, processing_token, processing_result FROM assets LIMIT 0');
            $pdo->query('SELECT id, asset_id, payload, acknowledged_at FROM asset_events LIMIT 0');
            asset_storage_directory();
        }
        $worked = process_next_asset($pdo);
        if (file_put_contents('/tmp/asset-worker-heartbeat', (string) time()) === false) {
            throw new RuntimeException('Worker heartbeat is unavailable.');
        }
        if (($args[0] ?? '') === '--once' || (!$worked && ($args[0] ?? '') === '--drain')) { break; }
        if (!$worked && !$stopping) { sleep((int) $poll); }
    } catch (Throwable $e) {
        worker_log('infrastructure_error', null, $e instanceof PDOException ? (string) $e->getCode() : get_class($e));
        // Dropping the connection also releases any uncommitted database work.
        $pdo = null;
        if ($args) { exit(1); }
        if (!$stopping) { sleep((int) $poll); }
    }
}
worker_log('worker_stopped');
