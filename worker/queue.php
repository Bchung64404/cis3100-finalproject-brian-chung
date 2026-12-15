<?php
require_once __DIR__ . '/processor.php';

const WORKER_MAX_ATTEMPTS = 3;
const WORKER_LEASE_SECONDS = 120;

/** One atomic claim; locked jobs are skipped and expired claims can be recovered. */
function claim_asset(PDO $pdo): ?array
{
    $token = bin2hex(random_bytes(32));
    $max = WORKER_MAX_ATTEMPTS;
    $stmt = $pdo->prepare("WITH candidate AS (
        SELECT id FROM assets
        WHERE (status = 'queued' AND next_attempt_at <= CURRENT_TIMESTAMP)
           OR (status = 'processing' AND processing_started_at <= CURRENT_TIMESTAMP - CAST(? AS interval))
        ORDER BY next_attempt_at, id FOR UPDATE SKIP LOCKED LIMIT 1
    ) UPDATE assets a SET
        status = CASE WHEN a.processing_attempts >= $max THEN 'failed' ELSE 'processing' END,
        processing_attempts = CASE WHEN a.processing_attempts >= $max THEN a.processing_attempts ELSE a.processing_attempts + 1 END,
        processing_token = CASE WHEN a.processing_attempts >= $max THEN NULL ELSE ? END,
        processing_started_at = CASE WHEN a.processing_attempts >= $max THEN a.processing_started_at ELSE CURRENT_TIMESTAMP END,
        processed_at = CASE WHEN a.processing_attempts >= $max THEN CURRENT_TIMESTAMP ELSE NULL END,
        processing_result = NULL,
        processing_error = CASE WHEN a.processing_attempts >= $max THEN 'Processing stopped after repeated interruptions.' ELSE NULL END
        FROM candidate c WHERE a.id = c.id RETURNING a.*");
    $stmt->execute([WORKER_LEASE_SECONDS . ' seconds', $token]);
    return $stmt->fetch() ?: null;
}

/** The token fences out a worker whose lease was reclaimed by another process. */
function finish_asset(PDO $pdo, array $asset, ?array $result, ?string $error = null, bool $retryable = false): bool
{
    $retry = $result === null && $retryable && (int) $asset['processing_attempts'] < WORKER_MAX_ATTEMPTS;
    $status = $result !== null ? 'completed' : ($retry ? 'queued' : 'failed');
    $delay = $retry ? 5 * (2 ** ((int) $asset['processing_attempts'] - 1)) : 0;
    $stmt = $pdo->prepare("UPDATE assets SET status = ?, processing_result = CAST(? AS jsonb), processing_error = ?,
        processing_token = NULL, processed_at = CASE WHEN ? = 'queued' THEN NULL ELSE CURRENT_TIMESTAMP END,
        next_attempt_at = CURRENT_TIMESTAMP + CAST(? AS interval)
        WHERE id = ? AND status = 'processing' AND processing_token = ?");
    $stmt->execute([$status, $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR), $error, $status,
        $delay . ' seconds', $asset['id'], $asset['processing_token']]);
    return $stmt->rowCount() === 1;
}

function worker_log(string $event, ?int $assetId = null, ?string $errorCode = null): void
{
    echo json_encode(['time' => gmdate('c'), 'event' => $event, 'asset_id' => $assetId, 'error_code' => $errorCode], JSON_THROW_ON_ERROR) . "\n";
}

function process_next_asset(PDO $pdo): bool
{
    $asset = claim_asset($pdo);
    if (!$asset) { return false; }
    $id = (int) $asset['id'];
    if ($asset['status'] === 'failed') { worker_log('lease_attempts_exhausted', $id); return true; }
    worker_log('processing', $id);
    try {
        $result = inspect_local_asset($asset);
    } catch (PermanentProcessingFailure $e) {
        $saved = finish_asset($pdo, $asset, null, $e->getMessage());
        worker_log($saved ? 'failed' : 'stale_result_discarded', $id);
        return true;
    } catch (RetryableProcessingFailure $e) {
        $saved = finish_asset($pdo, $asset, null, $e->getMessage(), true);
        worker_log(!$saved ? 'stale_result_discarded' : ((int) $asset['processing_attempts'] < WORKER_MAX_ATTEMPTS ? 'retry_scheduled' : 'failed'), $id);
        return true;
    } catch (Throwable $e) {
        // Unexpected inspection failures are bounded too, without exposing paths or raw tool output.
        $saved = finish_asset($pdo, $asset, null, 'File inspection could not finish. Please try uploading the file again.', true);
        worker_log($saved ? 'inspection_error' : 'stale_result_discarded', $id, get_class($e));
        return true;
    }
    $saved = finish_asset($pdo, $asset, $result);
    worker_log($saved ? 'completed' : 'stale_result_discarded', $id);
    return true;
}
