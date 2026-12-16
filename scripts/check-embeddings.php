<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/database/connection.php';
try {
    $pdo = database_connection();
    $row = $pdo->query("SELECT COUNT(*) AS assets,
        COUNT(text_embedding) AS text_vectors, COUNT(multimodal_embedding) AS multimodal_vectors,
        COUNT(*) FILTER (WHERE text_embedding IS NOT NULL AND vector_dims(text_embedding) <> 768) AS invalid_text,
        COUNT(*) FILTER (WHERE multimodal_embedding IS NOT NULL AND vector_dims(multimodal_embedding) <> 1408) AS invalid_multimodal
        FROM assets")->fetch();
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    exit((int) $row['invalid_text'] === 0 && (int) $row['invalid_multimodal'] === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Embedding check failed. Verify the PostgreSQL connection and migration 006.\n"); exit(1);
}
