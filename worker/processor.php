<?php
require_once dirname(__DIR__) . '/www/asset_service.php';

class PermanentProcessingFailure extends RuntimeException {}
class RetryableProcessingFailure extends RuntimeException {}

/** Launch fixed tools without a shell and bound both elapsed time and output. */
function processor_command(array $command, float $timeout = 15.0): string
{
    $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RetryableProcessingFailure('The inspection tool is temporarily unavailable.'); }
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $deadline = microtime(true) + $timeout;
    $output = ''; $errors = ''; $exitCode = -1;
    try {
        while (true) {
            $output .= stream_get_contents($pipes[1]);
            $errors .= stream_get_contents($pipes[2]);
            if (strlen($output) > 131072 || strlen($errors) > 16384) {
                throw new PermanentProcessingFailure('The file produced too much inspection data.');
            }
            $state = proc_get_status($process);
            if (!$state['running']) {
                $output .= stream_get_contents($pipes[1]);
                $errors .= stream_get_contents($pipes[2]);
                $exitCode = $state['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) { throw new RetryableProcessingFailure('File inspection exceeded its time limit.'); }
            usleep(20000);
        }
        if (strlen($output) > 131072 || strlen($errors) > 16384) { throw new PermanentProcessingFailure('The file produced too much inspection data.'); }
        if ($exitCode === 127) { throw new RetryableProcessingFailure('The inspection tool is temporarily unavailable.'); }
        if ($exitCode !== 0) { throw new PermanentProcessingFailure('The file could not be inspected. It may be damaged or password-protected.'); }
        return $output;
    } finally {
        $state = proc_get_status($process);
        if ($state['running']) { proc_terminate($process, 9); }
        fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    }
}

function inspect_local_asset(array $asset): array
{
    // Each attempt must see files restored by another process after an earlier failure.
    clearstatcache();
    try {
        return asset_storage_for_record($asset)->withLocalFile($asset['storage_key'], function ($path) use ($asset) {
            $result = inspect_asset_file($asset, $path);
            if (($asset['storage_backend'] ?? 'local') === 'gcs' && str_starts_with($asset['mime_type'], 'image/')
                && getenv('VERTEX_IMAGE_TAGGING') === '1') {
                require_once __DIR__ . '/vertex.php';
                $result['ai'] = vertex_image_tags($asset, $path);
                $result['analysis_type'] = 'image_tags';
            }
            if (($asset['storage_backend'] ?? 'local') === 'gcs' && $asset['mime_type'] === 'application/pdf'
                && getenv('VERTEX_PDF_SUMMARIES') === '1') {
                require_once __DIR__ . '/vertex.php';
                $result['ai'] = vertex_pdf_summary($asset, $path);
                $result['analysis_type'] = 'pdf_summary';
            }
            if (($asset['storage_backend'] ?? 'local') === 'gcs' && in_array($asset['mime_type'], ['audio/mpeg', 'audio/wav'], true)
                && getenv('VERTEX_AUDIO_TRANSCRIPTION') === '1') {
                require_once __DIR__ . '/vertex.php';
                $result['ai'] = vertex_audio_transcript($asset, $path);
                $result['analysis_type'] = 'audio_transcript';
            }
            if (($asset['storage_backend'] ?? 'local') === 'gcs' && getenv('VERTEX_EMBEDDINGS') === '1') {
                require_once __DIR__ . '/embeddings.php';
                $vectors = vertex_asset_embeddings($asset, $path, $result);
                $result['embeddings'] = $vectors['metadata'];
                $result['_vectors'] = ['text' => $vectors['text'], 'multimodal' => $vectors['multimodal']];
            }
            return $result;
        });
    } catch (AssetStorageException $e) {
        throw new RetryableProcessingFailure('The original file is temporarily unavailable.');
    }
}

function inspect_asset_file(array $asset, string $path): array
{
    $size = @filesize($path);
    if ($size === false || !is_readable($path)) { throw new RetryableProcessingFailure('The original file is temporarily unreadable.'); }
    if ($size < 1 || $size > ASSET_MAX_BYTES || $size !== (int) $asset['size_bytes']) {
        throw new PermanentProcessingFailure('The stored file size does not match the upload record.');
    }
    $detected = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $mime = asset_normalize_mime($detected);
    if ($mime === null || $mime !== $asset['mime_type'] || !isset(asset_extensions()[$mime])) {
        throw new PermanentProcessingFailure('The stored file type does not match the upload record.');
    }
    $sha256 = @hash_file('sha256', $path);
    if ($sha256 === false) { throw new RetryableProcessingFailure('The file checksum could not be read.'); }
    $result = ['analysis_type' => 'local_metadata', 'processor_version' => 1, 'mime_type' => $mime, 'size_bytes' => $size, 'sha256' => $sha256];
    if (str_starts_with($mime, 'image/')) {
        $dimensions = @getimagesize($path);
        if (!$dimensions || ($dimensions['mime'] ?? '') !== $mime) { throw new PermanentProcessingFailure('The image dimensions could not be read.'); }
        $result['image'] = ['width' => $dimensions[0], 'height' => $dimensions[1]];
    } elseif ($mime === 'application/pdf') {
        $information = processor_command(['pdfinfo', '-enc', 'UTF-8', $path]);
        if (!preg_match('/^Pages:\s+(\d+)\s*$/m', $information, $match) || (int) $match[1] < 1) {
            throw new PermanentProcessingFailure('The PDF page count could not be read.');
        }
        $result['pdf'] = ['page_count' => (int) $match[1]];
    } else {
        $information = processor_command(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-threads', '1',
            '-show_entries', 'format=duration:stream=codec_type,codec_name,sample_rate,channels', '-of', 'json', $path]);
        $decoded = json_decode($information, true, 32, JSON_THROW_ON_ERROR);
        $audio = array_values(array_filter($decoded['streams'] ?? [], fn($stream) => ($stream['codec_type'] ?? '') === 'audio'));
        $duration = $decoded['format']['duration'] ?? null;
        if (!$audio || !is_numeric($duration) || !is_finite((float) $duration) || (float) $duration <= 0) {
            throw new PermanentProcessingFailure('The audio duration could not be read.');
        }
        $result['audio'] = ['duration_seconds' => round((float) $duration, 3), 'codec' => substr((string) ($audio[0]['codec_name'] ?? 'unknown'), 0, 64),
            'sample_rate' => (int) ($audio[0]['sample_rate'] ?? 0), 'channels' => (int) ($audio[0]['channels'] ?? 0)];
    }
    return $result;
}
