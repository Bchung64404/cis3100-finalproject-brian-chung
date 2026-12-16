<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/asset_service.php';
$profile = require_login();
if (!assets_enabled()) { http_response_code(404); exit('Not found.'); }
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD'); http_response_code(405); exit('Method not allowed.');
}
$id = is_string($_GET['id'] ?? null) ? filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
if ($id === false) { http_response_code(404); exit('File not found.'); }
try {
    $asset = owned_asset($pdo, (int) $profile['userID'], $id);
    if (!$asset) { http_response_code(404); exit('File not found.'); }
    $extensions = asset_extensions();
    if (!isset($extensions[$asset['mime_type']])) {
        throw new RuntimeException('Stored asset metadata does not match the file.');
    }
    $stream = asset_storage_for_record($asset)->openRead($asset['storage_key']);
    $information = fstat($stream);
    if ($information === false || $information['size'] !== (int) $asset['size_bytes']) {
        fclose($stream);
        throw new RuntimeException('Stored asset metadata does not match the file.');
    }
} catch (Throwable $e) {
    error_log('Asset download failed: ' . $e->getMessage());
    http_response_code(503); exit('This file is temporarily unavailable. Please try again later.');
}
session_write_close();
header('Content-Type: ' . $asset['mime_type']);
header('Content-Length: ' . $asset['size_bytes']);
header('Content-Disposition: attachment; filename="asset-' . $id . '.' . $extensions[$asset['mime_type']][0] . '"; filename*=UTF-8\'\'' . rawurlencode($asset['original_name']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] === 'GET') { fpassthru($stream); }
fclose($stream);
