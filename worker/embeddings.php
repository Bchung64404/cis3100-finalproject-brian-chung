<?php
require_once __DIR__ . '/processor.php';

require_once dirname(__DIR__) . '/www/embedding_client.php';

/** Build vectors from the AI result and the generation-pinned original, never from a public/latest URL. */
function vertex_asset_embeddings(array $asset, string $path, array $result, ?object $client = null): array
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $project = getenv('GOOGLE_CLOUD_PROJECT') ?: '';
    $location = getenv('VERTEX_EMBEDDING_LOCATION') ?: 'us-east1';
    if (!preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $project) || !preg_match('/^[a-z]+-[a-z]+[0-9]$/D', $location)) {
        throw new PermanentProcessingFailure('Embeddings require a valid project and regional Vertex location.');
    }
    $image = str_starts_with($asset['mime_type'], 'image/');
    $audio = in_array($asset['mime_type'], ['audio/mpeg', 'audio/wav'], true);
    $ai = $result['ai'] ?? [];
    if ($image && is_array($ai['tags'] ?? null)) { $text = implode(', ', $ai['tags']); $source = 'image_tags'; }
    elseif ($asset['mime_type'] === 'application/pdf' && is_string($ai['summary'] ?? null)) { $text = $ai['summary']; $source = 'pdf_summary'; }
    elseif ($audio && is_string($ai['transcript'] ?? null)) { $text = $ai['transcript']; $source = 'audio_transcript'; }
    else { throw new PermanentProcessingFailure('Enable the matching AI analysis before generating embeddings for this file.'); }
    $text = trim($text);
    $metadata = ['version' => 1, 'location' => $location, 'text_model' => TEXT_EMBEDDING_MODEL,
        'multimodal_model' => MULTIMODAL_EMBEDDING_MODEL, 'source' => $source];
    if ($audio && $text === '') {
        return ['metadata' => $metadata + ['state' => 'no_speech'], 'text' => null, 'multimodal' => null];
    }
    if ($text === '') { throw new PermanentProcessingFailure('No AI text is available for embedding generation.'); }
    $owned = $client === null; $prepared = null;
    try {
        $client = $client ?? embedding_client($location);
        $prediction = embedding_prediction($client, $project, $location, TEXT_EMBEDDING_MODEL,
            ['content' => $text, 'task_type' => 'RETRIEVAL_DOCUMENT'], ['outputDimensionality' => 768, 'autoTruncate' => true]);
        $textVector = validated_embedding($prediction['embeddings']['values'] ?? null, 768);
        $truncated = $prediction['embeddings']['statistics']['truncated'] ?? null;
        if (!is_bool($truncated)) { throw new RetryableProcessingFailure('The embedding service omitted text processing statistics.'); }
        if ($image) {
            $prepared = tempnam(sys_get_temp_dir(), 'asset-vector-');
            if ($prepared === false) { throw new RetryableProcessingFailure('Temporary image storage is unavailable.'); }
            processor_command(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-protocol_whitelist', 'file', '-threads', '1',
                '-i', $path, '-frames:v', '1', '-vf', 'scale=512:512:force_original_aspect_ratio=decrease',
                '-q:v', '3', '-f', 'image2', '-update', '1', '-c:v', 'mjpeg', '-threads', '1', $prepared]);
            $bytes = file_get_contents($prepared, false, null, 0, 1048577);
            if ($bytes === false || strlen($bytes) < 1 || strlen($bytes) > 1048576 || @getimagesize($prepared) === false) {
                throw new PermanentProcessingFailure('The image could not be prepared for embedding generation.');
            }
            $instance = ['image' => ['bytesBase64Encoded' => base64_encode($bytes), 'mimeType' => 'image/jpeg']];
            $field = 'imageEmbedding'; $multimodalSource = 'image_pixels';
        } else {
            // This legacy shared image/text model has a short text window. Keep
            // a bounded prefix and disclose its scope instead of claiming full-document coverage.
            $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
            $prefix = implode(' ', array_slice($words, 0, 32));
            preg_match('/\A[\s\S]{1,256}/u', $prefix, $match);
            $instance = ['text' => $match[0]]; $field = 'textEmbedding'; $multimodalSource = 'short_text_prefix';
        }
        $prediction = embedding_prediction($client, $project, $location, MULTIMODAL_EMBEDDING_MODEL, $instance, ['dimension' => 1408]);
        return ['text' => $textVector, 'multimodal' => validated_embedding($prediction[$field] ?? null, 1408),
            'metadata' => $metadata + ['state' => 'generated', 'text_dimensions' => 768, 'multimodal_dimensions' => 1408,
                'text_truncated' => $truncated, 'multimodal_source' => $multimodalSource]];
    } finally {
        if (is_string($prepared) && is_file($prepared)) { unlink($prepared); }
        if ($owned && $client !== null) { $client->close(); }
    }
}
