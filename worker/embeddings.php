<?php
require_once __DIR__ . '/processor.php';

const TEXT_EMBEDDING_MODEL = 'gemini-embedding-001';
const MULTIMODAL_EMBEDDING_MODEL = 'multimodalembedding@001';

/** Reject malformed, non-finite, float32-overflowing, and zero vectors; normalize for cosine retrieval. */
function validated_embedding(mixed $values, int $dimensions): array
{
    if (!is_array($values) || !array_is_list($values) || count($values) !== $dimensions) {
        throw new RetryableProcessingFailure('The embedding service returned an invalid vector.');
    }
    $sum = 0.0;
    foreach ($values as $value) {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || abs($value) > 3.402823466e38) {
            throw new RetryableProcessingFailure('The embedding service returned an invalid vector.');
        }
        $sum += $value * $value;
    }
    if ($sum <= 0 || !is_finite($sum)) { throw new RetryableProcessingFailure('The embedding service returned an invalid vector.'); }
    $norm = sqrt($sum);
    return array_map(fn($value) => $value / $norm, $values);
}

function embedding_value(array $value): Google\Protobuf\Value
{
    $result = new Google\Protobuf\Value();
    $result->mergeFromJsonString(json_encode($value, JSON_THROW_ON_ERROR));
    return $result;
}

function embedding_client(string $location): Google\Cloud\AIPlatform\V1\Client\PredictionServiceClient
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    return new Google\Cloud\AIPlatform\V1\Client\PredictionServiceClient([
        'transport' => 'rest', 'apiEndpoint' => $location . '-aiplatform.googleapis.com', 'logger' => false,
        'credentialsConfig' => ['scopes' => ['https://www.googleapis.com/auth/cloud-platform']],
    ]);
}

function embedding_prediction(object $client, string $project, string $location, string $model, array $instance, array $parameters): array
{
    try {
        $response = $client->predict(new Google\Cloud\AIPlatform\V1\PredictRequest([
            'endpoint' => "projects/$project/locations/$location/publishers/google/models/$model",
            'instances' => [embedding_value($instance)], 'parameters' => embedding_value($parameters),
        ]), ['retrySettings' => ['retriesEnabled' => false, 'noRetriesRpcTimeoutMillis' => 20000]]);
        $predictions = $response->getPredictions();
        if (count($predictions) !== 1) { throw new RetryableProcessingFailure('The embedding service returned an invalid response.'); }
        $data = json_decode($predictions[0]->serializeToJsonString(), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) { throw new RetryableProcessingFailure('The embedding service returned an invalid response.'); }
        return $data;
    } catch (Google\ApiCore\ApiException $e) {
        if (in_array((int) $e->getCode(), [3, 5, 7, 9, 16, 400, 401, 403, 404, 412], true)) {
            throw new PermanentProcessingFailure('Embeddings are unavailable. Verify the worker model access, region, and Vertex permissions.', 0, $e);
        }
        throw new RetryableProcessingFailure('Embedding generation is temporarily unavailable or rate limited.', 0, $e);
    } catch (JsonException $e) {
        throw new RetryableProcessingFailure('The embedding service returned an invalid response.');
    }
}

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
