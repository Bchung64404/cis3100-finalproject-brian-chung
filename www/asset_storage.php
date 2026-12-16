<?php

class AssetStorageException extends RuntimeException {}

/** Storage operations used by HTTP controllers and file inspectors. */
interface AssetStorage
{
    public function backend(): string;
    /** Return the exact storage reference to persist with the asset. */
    public function storeUpload(string $key, string $temporaryPath): array;
    /** @return resource An owned readable stream; the caller must close it. */
    public function openRead(string $key);
    public function remove(string $key): void;
    /** The adapter owns any temporary materialization and its cleanup. */
    public function withLocalFile(string $key, callable $inspect): mixed;
}

function asset_validate_storage_key(string $key): void
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) { throw new AssetStorageException('Invalid asset storage key.'); }
}

function asset_storage_directory(): string
{
    $directory = realpath(getenv('ASSET_UPLOAD_DIR') ?: dirname(__DIR__) . '/storage/uploads');
    if ($directory === false || !is_dir($directory)) { throw new AssetStorageException('Private upload storage is unavailable.'); }
    foreach ([dirname(__DIR__) . '/www', dirname(__DIR__) . '/html', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $publicPath) {
        if ($publicPath === '') { continue; }
        $publicRoot = realpath($publicPath);
        if ($publicRoot !== false && ($directory === $publicRoot || str_starts_with($directory, $publicRoot . DIRECTORY_SEPARATOR))) {
            throw new AssetStorageException('Upload storage must be outside the public directory.');
        }
    }
    return $directory;
}

final class LocalAssetStorage implements AssetStorage
{
    public function backend(): string { return 'local'; }

    private function path(string $key): string
    {
        asset_validate_storage_key($key);
        return asset_storage_directory() . DIRECTORY_SEPARATOR . $key;
    }

    public function storeUpload(string $key, string $temporaryPath): array
    {
        $path = $this->path($key);
        // Reserve exclusively: an existing object's bytes must never be replaced.
        $reservation = @fopen($path, 'xb');
        if ($reservation === false) { throw new AssetStorageException('Could not reserve private upload storage.'); }
        fclose($reservation);
        try {
            if (!@move_uploaded_file($temporaryPath, $path) || !@chmod($path, 0600)) {
                throw new AssetStorageException('Could not store the uploaded file.');
            }
        } catch (Throwable $e) {
            $this->remove($key);
            throw $e;
        }
        return ['backend' => 'local', 'bucket' => null, 'object' => null, 'generation' => null];
    }

    public function openRead(string $key)
    {
        $path = $this->existingPath($key);
        $stream = @fopen($path, 'rb');
        if ($stream === false) { throw new AssetStorageException('Could not read the stored asset.'); }
        return $stream;
    }

    public function remove(string $key): void
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        if (is_link($path)) { throw new AssetStorageException('Refusing to remove an unexpected storage link.'); }
        if (is_file($path) && !@unlink($path)) { throw new AssetStorageException('Could not remove an uncommitted upload.'); }
    }

    public function existingPath(string $key): string
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) { throw new AssetStorageException('Stored asset is unavailable.'); }
        return $path;
    }

    public function withLocalFile(string $key, callable $inspect): mixed
    {
        return $inspect($this->existingPath($key));
    }
}

function asset_storage_for_backend(string $backend): AssetStorage
{
    return match ($backend) {
        'local' => new LocalAssetStorage(),
        default => throw new AssetStorageException('This storage backend is not configured.'),
    };
}

function asset_storage_for_upload(): AssetStorage
{
    return match (getenv('ENV_MODE') ?: 'local') {
        'local' => new LocalAssetStorage(),
        'cloud' => asset_gcs_upload_storage(),
        default => throw new AssetStorageException('This upload storage mode is not configured.'),
    };
}

function asset_storage_for_record(array $asset): AssetStorage
{
    // Missing fields support pre-migration local records/fixtures, never a cloud fallback.
    if (($asset['storage_backend'] ?? 'local') === 'gcs') {
        require_once __DIR__ . '/gcs_storage.php';
        return new GcsAssetStorage((string) ($asset['storage_bucket'] ?? ''),
            (string) ($asset['storage_object'] ?? ''), (string) ($asset['storage_generation'] ?? ''));
    }
    return asset_storage_for_backend($asset['storage_backend'] ?? 'local');
}

function asset_gcs_upload_storage(): AssetStorage
{
    require_once __DIR__ . '/gcs_storage.php';
    return new GcsAssetStorage(getenv('GCS_BUCKET') ?: '');
}
