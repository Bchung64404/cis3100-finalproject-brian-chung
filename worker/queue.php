<?php
require_once __DIR__ . '/processor.php';

const WORKER_MAX_ATTEMPTS = 3;
const WORKER_LEASE_SECONDS = 120;
const WORKER_CLOUD_LEASE_SECONDS = 240;

/** One atomic claim; locked jobs are skipped and expired claims can be recovered. */
function claim_asset(PDO $pdo, ?string $eventId = null, string $backend = 'local'): ?array
{
    if (!in_array($backend, ['local', 'gcs'], true) || ($backend === 'gcs' && $eventId === null)) {
        throw new InvalidArgumentException('Cloud claims require a matched notification event.');
    }
    if ($eventId !== null && !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $eventId)) {
        throw new InvalidArgumentException('Invalid asset event ID.');
    }
    $eventFilter = $eventId === null ? '' : ' AND e.id = CAST(? AS uuid)';
    $parameters = $eventId === null ? [$backend] : [$backend, $eventId];
    $token = bin2hex(random_bytes(32));
    $max = WORKER_MAX_ATTEMPTS;
    $stmt = $pdo->prepare("WITH candidate AS (
        SELECT a.id FROM assets a JOIN asset_events e ON e.asset_id = a.id
        WHERE e.acknowledged_at IS NULL AND a.storage_backend = ? $eventFilter AND (
           (a.status = 'queued' AND a.next_attempt_at <= CURRENT_TIMESTAMP)
           OR (a.status = 'processing' AND a.processing_started_at <= CURRENT_TIMESTAMP - CAST(? AS interval)))
        ORDER BY a.next_attempt_at, a.id FOR UPDATE OF a SKIP LOCKED LIMIT 1
    ), claimed AS (UPDATE assets a SET
        status = CASE WHEN a.processing_attempts >= $max THEN 'failed' ELSE 'processing' END,
        processing_attempts = CASE WHEN a.processing_attempts >= $max THEN a.processing_attempts ELSE a.processing_attempts + 1 END,
        processing_token = CASE WHEN a.processing_attempts >= $max THEN NULL ELSE ? END,
        processing_started_at = CASE WHEN a.processing_attempts >= $max THEN a.processing_started_at ELSE CURRENT_TIMESTAMP END,
        processed_at = CASE WHEN a.processing_attempts >= $max THEN CURRENT_TIMESTAMP ELSE NULL END,
        processing_result = NULL,
        text_embedding = NULL, multimodal_embedding = NULL,
        processing_error = CASE WHEN a.processing_attempts >= $max THEN 'Processing stopped after repeated interruptions.' ELSE NULL END
        FROM candidate c WHERE a.id = c.id RETURNING a.*),
    acknowledged AS (
        UPDATE asset_events e SET acknowledged_at = CURRENT_TIMESTAMP FROM claimed c
        WHERE e.asset_id = c.id AND c.status = 'failed' AND e.acknowledged_at IS NULL RETURNING e.id
    ) SELECT c.*, e.id AS event_id, e.payload AS event_payload FROM claimed c JOIN asset_events e ON e.asset_id = c.id");
    $parameters[] = ($backend === 'gcs' ? WORKER_CLOUD_LEASE_SECONDS : WORKER_LEASE_SECONDS) . ' seconds'; $parameters[] = $token;
    $stmt->execute($parameters);
    return $stmt->fetch() ?: null;
}

/** The token fences out a worker whose lease was reclaimed by another process. */
function finish_asset(PDO $pdo, array $asset, ?array $result, ?string $error = null, bool $retryable = false): bool
{
    $vectors = $result['_vectors'] ?? ['text' => null, 'multimodal' => null];
    if (!is_array($vectors) || count($vectors) !== 2 || array_diff(['text', 'multimodal'], array_keys($vectors))) {
        throw new InvalidArgumentException('Invalid internal embedding result.');
    }
    if ($vectors['text'] !== null || $vectors['multimodal'] !== null) {
        require_once __DIR__ . '/embeddings.php';
        if ($vectors['text'] !== null) { $vectors['text'] = validated_embedding($vectors['text'], 768); }
        if ($vectors['multimodal'] !== null) { $vectors['multimodal'] = validated_embedding($vectors['multimodal'], 1408); }
    }
    if ($result !== null) { unset($result['_vectors']); }
    $textVector = $vectors['text'] === null ? null : json_encode($vectors['text'], JSON_THROW_ON_ERROR);
    $multimodalVector = $vectors['multimodal'] === null ? null : json_encode($vectors['multimodal'], JSON_THROW_ON_ERROR);
    $retry = $result === null && $retryable && (int) $asset['processing_attempts'] < WORKER_MAX_ATTEMPTS;
    $status = $result !== null ? 'completed' : ($retry ? 'queued' : 'failed');
    $delay = $retry ? 5 * (2 ** ((int) $asset['processing_attempts'] - 1)) : 0;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE assets SET status = ?, processing_result = CAST(? AS jsonb), processing_error = ?,
            text_embedding = CAST(? AS public.vector), multimodal_embedding = CAST(? AS public.vector),
            processing_token = NULL, processed_at = CASE WHEN ? = 'queued' THEN NULL ELSE CURRENT_TIMESTAMP END,
            next_attempt_at = CURRENT_TIMESTAMP + CAST(? AS interval)
            WHERE id = ? AND status = 'processing' AND processing_token = ?");
        $stmt->execute([$status, $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR), $error, $textVector, $multimodalVector, $status,
            $delay . ' seconds', $asset['id'], $asset['processing_token']]);
        if ($stmt->rowCount() !== 1) { $pdo->rollBack(); return false; }
        if ($status !== 'queued') {
            $ack = $pdo->prepare('UPDATE asset_events SET acknowledged_at = CURRENT_TIMESTAMP WHERE asset_id = ? AND acknowledged_at IS NULL');
            $ack->execute([$asset['id']]);
            if ($ack->rowCount() !== 1) { throw new RuntimeException('The pending asset event is missing.'); }
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

function worker_log(string $event, ?int $assetId = null, ?string $errorCode = null, ?string $eventId = null, ?string $messageId = null): void
{
    $line = json_encode(['time' => gmdate('c'), 'event' => $event, 'asset_id' => $assetId, 'error_code' => $errorCode, 'event_id' => $eventId, 'message_id' => $messageId], JSON_THROW_ON_ERROR);
    if (PHP_SAPI === 'cli') { echo $line . "\n"; }
    else { error_log($line); }
}

function process_next_asset(PDO $pdo): bool
{
    $asset = claim_asset($pdo);
    if (!$asset) { return false; }
    process_claimed_asset($pdo, $asset);
    return true;
}

/** Shared by local polling and notification delivery; completion remains fenced. */
function process_claimed_asset(PDO $pdo, array $asset, ?callable $inspect = null): void
{
    $id = (int) $asset['id'];
    if ($asset['status'] === 'failed') { worker_log('lease_attempts_exhausted', $id, null, $asset['event_id']); return; }
    worker_log('processing', $id, null, $asset['event_id']);
    try {
        validate_asset_event($asset);
        $result = ($inspect ?? 'inspect_local_asset')($asset);
    } catch (PermanentProcessingFailure $e) {
        $saved = finish_asset($pdo, $asset, null, $e->getMessage());
        worker_log($saved ? 'failed' : 'stale_result_discarded', $id, null, $asset['event_id']);
        return;
    } catch (RetryableProcessingFailure $e) {
        $saved = finish_asset($pdo, $asset, null, $e->getMessage(), true);
        worker_log(!$saved ? 'stale_result_discarded' : ((int) $asset['processing_attempts'] < WORKER_MAX_ATTEMPTS ? 'retry_scheduled' : 'failed'), $id, null, $asset['event_id']);
        return;
    } catch (Throwable $e) {
        // Unexpected inspection failures are bounded too, without exposing paths or raw tool output.
        $saved = finish_asset($pdo, $asset, null, 'File inspection could not finish. Please try uploading the file again.', true);
        worker_log($saved ? 'inspection_error' : 'stale_result_discarded', $id, get_class($e), $asset['event_id']);
        return;
    }
    $saved = finish_asset($pdo, $asset, $result);
    worker_log($saved ? 'completed' : 'stale_result_discarded', $id, null, $asset['event_id']);
}

/** An event references one committed asset; it never supplies arbitrary file paths. */
function validate_asset_event(array $asset): void
{
    $payload = json_decode((string) ($asset['event_payload'] ?? ''), true);
    $version = $asset['storage_backend'] === 'gcs' ? 2 : 1;
    if (!is_array($payload) || ($payload['version'] ?? null) !== $version
        || (string) ($payload['asset_id'] ?? '') !== (string) $asset['id']
        || ($payload['storage_backend'] ?? '') !== $asset['storage_backend']
        || ($payload['storage_key'] ?? '') !== $asset['storage_key']) {
        throw new PermanentProcessingFailure('The processing event does not match the uploaded file.');
    }
    if ($version === 2) {
        foreach (['storage_bucket', 'storage_object', 'storage_generation'] as $field) {
            if (($payload[$field] ?? null) !== ($asset[$field] ?? null)) {
                throw new PermanentProcessingFailure('The cloud processing event does not match the uploaded file.');
            }
        }
    }
}
