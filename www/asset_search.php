<?php
require_once __DIR__ . '/asset_service.php';
require_once __DIR__ . '/embedding_client.php';

function asset_search_enabled(): bool
{
    return assets_enabled() && getenv('ENV_MODE') === 'cloud' && getenv('ASSET_SEARCH_ENABLED') === '1';
}

/** Query bytes remain in PHP's temporary upload; never create an asset or a GCS object. */
function validate_search_image(array $file): array
{
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Choose a JPEG or PNG query image, up to 1 MiB.');
    }
    $size = filesize($file['tmp_name']);
    if ($size === false || $size < 1 || $size > 1048576) {
        throw new InvalidArgumentException('Query images must be 1 MiB or smaller.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $info = @getimagesize($file['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png'], true) || !$info || ($info['mime'] ?? '') !== $mime
        || $info[0] < 1 || $info[1] < 1 || $info[0] > 4096 || $info[1] > 4096) {
        throw new InvalidArgumentException('Use a readable JPEG or PNG no larger than 4096 pixels on either side.');
    }
    $bytes = file_get_contents($file['tmp_name'], false, null, 0, 1048577);
    if ($bytes === false || strlen($bytes) !== $size) { throw new RuntimeException('The query image could not be read.'); }
    return ['image' => ['bytesBase64Encoded' => base64_encode($bytes), 'mimeType' => $mime]];
}

/** The query model/task must match the stored vector space. */
function asset_query_embedding(string $mode, string $text, ?array $image, ?object $client = null): array
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $project = getenv('GOOGLE_CLOUD_PROJECT') ?: '';
    $location = getenv('VERTEX_EMBEDDING_LOCATION') ?: 'us-east1';
    if (!preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $project) || !preg_match('/^[a-z]+-[a-z]+[0-9]$/D', $location)) {
        throw new RuntimeException('Search configuration is unavailable.');
    }
    if ($mode === 'text') {
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $text)) {
            throw new InvalidArgumentException('Enter a search description containing readable text.');
        }
        $text = trim($text);
        $length = preg_match_all('/./us', $text);
        if ($length === false || $length < 1 || $length > 1000) {
            throw new InvalidArgumentException('Enter a search description of 1 to 1000 characters.');
        }
        $model = TEXT_EMBEDDING_MODEL;
        $instance = ['content' => $text, 'task_type' => 'RETRIEVAL_QUERY'];
        $parameters = ['outputDimensionality' => 768, 'autoTruncate' => false];
    } elseif ($mode === 'image' && isset($image['image']['bytesBase64Encoded'], $image['image']['mimeType'])) {
        $model = MULTIMODAL_EMBEDDING_MODEL; $instance = $image; $parameters = ['dimension' => 1408];
    } else { throw new InvalidArgumentException('Choose a text or image search.'); }
    $owned = $client === null;
    try {
        $client = $client ?? embedding_client($location);
        $prediction = embedding_prediction($client, $project, $location, $model, $instance, $parameters);
        return validated_embedding($mode === 'text' ? ($prediction['embeddings']['values'] ?? null) : ($prediction['imageEmbedding'] ?? null),
            $mode === 'text' ? 768 : 1408);
    } finally { if ($owned && $client !== null) { $client->close(); } }
}

/** Owner and model checks are inside the nearest-neighbor query, before LIMIT. */
function search_owned_assets(PDO $pdo, int $ownerId, string $mode, array $vector): array
{
    if (!in_array($mode, ['text', 'image'], true) || $ownerId < 1) { throw new InvalidArgumentException('Invalid search.'); }
    $column = $mode === 'text' ? 'text_embedding' : 'multimodal_embedding';
    $modelKey = $mode === 'text' ? 'text_model' : 'multimodal_model';
    $model = $mode === 'text' ? TEXT_EMBEDDING_MODEL : MULTIMODAL_EMBEDDING_MODEL;
    $encoded = json_encode(validated_embedding($vector, $mode === 'text' ? 768 : 1408), JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();
    try {
        $pdo->exec("SET LOCAL statement_timeout = '3s'");
        $pdo->exec("SET LOCAL hnsw.iterative_scan = strict_order");
        $pdo->exec('SET LOCAL hnsw.ef_search = 100');
        $pdo->exec('SET LOCAL hnsw.max_scan_tuples = 20000');
        $stmt = $pdo->prepare("SELECT id, original_name, mime_type, status, processing_result,
            $column <=> CAST(? AS public.vector) AS distance FROM assets
            WHERE owner_id = ? AND status = 'completed' AND $column IS NOT NULL
            AND processing_result->'embeddings'->>'state' = 'generated'
            AND processing_result->'embeddings'->>'version' = '1'
            AND processing_result->'embeddings'->>'$modelKey' = ?
            ORDER BY $column <=> CAST(? AS public.vector) LIMIT 10");
        $stmt->execute([$encoded, $ownerId, $model, $encoded]);
        $rows = $stmt->fetchAll(); $pdo->commit(); return $rows;
    } catch (Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
}
