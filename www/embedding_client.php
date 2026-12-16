<?php
require_once __DIR__ . '/processing_errors.php';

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

