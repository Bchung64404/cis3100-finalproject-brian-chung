<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/database/connection.php';
try {
    if (database_driver() !== 'pgsql') { throw new RuntimeException('PostgreSQL required.'); }
    $pdo = database_connection();
    $row = $pdo->query("SELECT current_database() AS database, current_user AS login,
        current_setting('server_version') AS postgres_version,
        (SELECT extversion FROM pg_extension WHERE extname = 'vector') AS vector_version,
        (SELECT COUNT(*) FROM schema_migrations) AS migrations,
        (SELECT COUNT(*) FROM pg_indexes WHERE schemaname = 'public' AND indexname IN
            ('assets_text_embedding_hnsw', 'assets_multimodal_embedding_hnsw')) AS search_indexes")->fetch();
    if (!$row['vector_version'] || (int) $row['search_indexes'] !== 2) { throw new RuntimeException('Schema incomplete.'); }
    echo json_encode($row, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Cloud SQL check failed. Check the proxy/socket, IAM, database login, and migrations.\n"); exit(1);
}
