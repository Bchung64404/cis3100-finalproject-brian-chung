<?php

const ASSET_MAX_BYTES = 10 * 1024 * 1024;
const ASSET_PAGE_SIZE = 20;

function assets_enabled(): bool
{
    return database_driver() === 'pgsql' && (getenv('ENV_MODE') ?: 'local') === 'local';
}

/** A private directory provisioned by the container; never create it from input. */
function asset_storage_directory(): string
{
    $directory = realpath(getenv('ASSET_UPLOAD_DIR') ?: dirname(__DIR__) . '/storage/uploads');
    if ($directory === false || !is_dir($directory)) {
        throw new RuntimeException('Private upload storage is unavailable.');
    }
    foreach ([dirname(__DIR__) . '/www', dirname(__DIR__) . '/html', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $publicPath) {
        if ($publicPath === '') { continue; }
        $publicRoot = realpath($publicPath);
        if ($publicRoot !== false && ($directory === $publicRoot || str_starts_with($directory, $publicRoot . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Upload storage must be outside the public directory.');
        }
    }
    return $directory;
}

function asset_extensions(): array
{
    return ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'],
        'application/pdf' => ['pdf'], 'audio/mpeg' => ['mp3'], 'audio/wav' => ['wav']];
}

function asset_normalize_mime($detected): ?string
{
    return match ($detected) {
        'audio/x-wav', 'audio/wave', 'audio/vnd.wave' => 'audio/wav',
        'audio/mp3', 'audio/x-mpeg' => 'audio/mpeg',
        default => is_string($detected) ? $detected : null,
    };
}

/** Validate the actual PHP upload and detected contents, not the browser MIME. */
function validate_asset_upload(array $file): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!is_int($error)) { throw new InvalidArgumentException('Choose one file to upload.'); }
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new LengthException('Files must be 10 MiB or smaller.');
    }
    if ($error === UPLOAD_ERR_NO_FILE) { throw new InvalidArgumentException('Choose a file to upload.'); }
    if ($error === UPLOAD_ERR_PARTIAL) { throw new InvalidArgumentException('The upload was interrupted. Please try again.'); }
    if ($error !== UPLOAD_ERR_OK) { throw new RuntimeException('PHP could not receive the uploaded file.'); }
    $name = $file['name'] ?? null;
    $temporaryPath = $file['tmp_name'] ?? null;
    if (!is_string($name) || !is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
        throw new InvalidArgumentException('Choose one valid file to upload.');
    }
    $name = basename(str_replace('\\', '/', $name));
    $length = preg_match_all('/./us', $name);
    if ($length === false || $length < 1 || $length > 255 || preg_match('/[\x00-\x1f\x7f]/u', $name)) {
        throw new InvalidArgumentException('The file name must contain valid text and be 255 characters or fewer.');
    }
    $size = filesize($temporaryPath);
    if ($size === false || $size < 1) { throw new InvalidArgumentException('Empty files cannot be uploaded.'); }
    if ($size > ASSET_MAX_BYTES) { throw new LengthException('Files must be 10 MiB or smaller.'); }
    $detected = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
    $mime = asset_normalize_mime($detected);
    $extensions = asset_extensions();
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!is_string($mime) || !isset($extensions[$mime]) || !in_array($extension, $extensions[$mime], true)) {
        throw new InvalidArgumentException('Upload a JPEG, PNG, WebP, PDF, MP3, or WAV file with a matching extension.');
    }
    if (str_starts_with($mime, 'image/')) {
        $image = @getimagesize($temporaryPath);
        if ($image === false || ($image['mime'] ?? '') !== $mime) {
            throw new InvalidArgumentException('The image file could not be read.');
        }
    }
    return ['original_name' => $name, 'mime_type' => $mime, 'size_bytes' => $size, 'temporary_path' => $temporaryPath];
}

/** Store private bytes before committing a queued record owned by the session user. */
function create_asset(PDO $pdo, int $ownerId, array $file): int
{
    $upload = validate_asset_upload($file);
    $directory = asset_storage_directory();
    $key = bin2hex(random_bytes(32));
    $path = $directory . DIRECTORY_SEPARATOR . $key;
    $reservation = @fopen($path, 'xb');
    if ($reservation === false) { throw new RuntimeException('Could not reserve private upload storage.'); }
    fclose($reservation);
    try {
        $pdo->beginTransaction();
        if (!@move_uploaded_file($upload['temporary_path'], $path) || !@chmod($path, 0600)) {
            throw new RuntimeException('Could not store the uploaded file.');
        }
        $stmt = $pdo->prepare('INSERT INTO assets (owner_id, original_name, storage_key, mime_type, size_bytes)
            VALUES (?, ?, ?, ?, ?) RETURNING id');
        $stmt->execute([$ownerId, $upload['original_name'], $key, $upload['mime_type'], $upload['size_bytes']]);
        $id = (int) $stmt->fetchColumn();
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if (is_file($path) && !@unlink($path)) { error_log('Could not clean up uncommitted upload ' . $key); }
        throw $e;
    }
}

function list_assets(PDO $pdo, int $ownerId, ?int $before = null): array
{
    $sql = 'SELECT id, original_name, mime_type, size_bytes, status, created_at,
        processing_attempts, processing_result, processing_error, processed_at FROM assets WHERE owner_id = ?';
    $parameters = [$ownerId];
    if ($before !== null) { $sql .= ' AND id < ?'; $parameters[] = $before; }
    $stmt = $pdo->prepare($sql . ' ORDER BY id DESC LIMIT ' . (ASSET_PAGE_SIZE + 1));
    $stmt->execute($parameters);
    $rows = $stmt->fetchAll();
    $hasMore = count($rows) > ASSET_PAGE_SIZE;
    if ($hasMore) { array_pop($rows); }
    return ['rows' => $rows, 'next' => $hasMore ? (int) $rows[array_key_last($rows)]['id'] : null];
}

function owned_asset(PDO $pdo, int $ownerId, int $assetId): ?array
{
    $stmt = $pdo->prepare('SELECT id, original_name, storage_key, mime_type, size_bytes FROM assets WHERE id = ? AND owner_id = ?');
    $stmt->execute([$assetId, $ownerId]);
    return $stmt->fetch() ?: null;
}

function asset_download_path(string $key): string
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) { throw new RuntimeException('Invalid stored asset key.'); }
    $path = asset_storage_directory() . DIRECTORY_SEPARATOR . $key;
    if (is_link($path) || !is_file($path)) { throw new RuntimeException('Stored asset is unavailable.'); }
    return $path;
}
