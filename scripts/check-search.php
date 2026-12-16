<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root . (is_dir($root . '/html') ? '/html' : '/www') . '/asset_search.php';
require_once dirname(__DIR__) . '/database/connection.php';
try {
    $vector = asset_query_embedding('text', 'A small green square.', null);
    $pdo = database_connection();
    $indexes = $pdo->query("SELECT indexname FROM pg_indexes WHERE schemaname = 'public'
        AND indexname IN ('assets_text_embedding_hnsw', 'assets_multimodal_embedding_hnsw') ORDER BY indexname")->fetchAll(PDO::FETCH_COLUMN);
    if (count($indexes) !== 2) { throw new RuntimeException('Search indexes are missing.'); }
    echo json_encode(['vertex_query' => 'passed', 'text_dimensions' => count($vector), 'indexes' => $indexes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Search check failed. Check migration 007, web Vertex permissions, model access, and region.\n"); exit(1);
}
