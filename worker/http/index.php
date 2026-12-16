<?php
require_once dirname(__DIR__, 2) . '/database/connection.php';
require_once dirname(__DIR__) . '/push.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); http_response_code(405); exit; }
$subscription = getenv('PUBSUB_PUSH_SUBSCRIPTION') ?: '';
$bucket = getenv('GCS_BUCKET') ?: '';
if (getenv('ENV_MODE') !== 'cloud' || database_driver() !== 'pgsql'
    || !preg_match('#^projects/[a-z0-9-]+/subscriptions/[A-Za-z][A-Za-z0-9._~+%-]{2,254}$#D', $subscription)
    || $bucket === '') { http_response_code(503); exit; }
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 131072) { http_response_code(204); exit; }
try {
    $body = file_get_contents('php://input', false, null, 0, 131073);
    if ($body === false) { throw new RuntimeException('Push body unavailable.'); }
    $pdo = database_connection();
    $pdo->exec("SET statement_timeout='10s'; SET lock_timeout='5s'");
    http_response_code(handle_push_request($pdo, $body, $subscription, $bucket));
} catch (Throwable $e) {
    worker_log('push_infrastructure_error', null, $e instanceof PDOException ? (string) $e->getCode() : get_class($e));
    http_response_code(503);
}
