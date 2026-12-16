<?php
require_once __DIR__ . '/asset_storage.php';

function asset_gcs_client(): Google\Cloud\Storage\StorageClient
{
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) { throw new AssetStorageException('Cloud storage dependencies are unavailable.'); }
    require_once $autoload;
    $project = getenv('GOOGLE_CLOUD_PROJECT') ?: '';
    if (!preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $project)) {
        throw new AssetStorageException('GOOGLE_CLOUD_PROJECT is required for cloud storage.');
    }
    return new Google\Cloud\Storage\StorageClient([
        'projectId' => $project, 'retries' => 1, 'requestTimeout' => 15,
    ]);
}

/** Generation-pinned Google Cloud Storage; credentials are resolved only by ADC. */
final class GcsAssetStorage implements AssetStorage
{
    private ?object $client;
    private ?string $objectName;
    private ?string $generation;
    private ?string $uploadedKey = null;

    public function __construct(private string $bucketName, ?string $objectName = null, ?string $generation = null, ?object $client = null)
    {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$/D', $bucketName)) {
            throw new AssetStorageException('A valid private GCS bucket is required.');
        }
        if (($objectName === null) !== ($generation === null)
            || ($objectName !== null && (!preg_match('/^assets\/[a-f0-9]{64}$/D', $objectName)
                || !preg_match('/^[1-9][0-9]{0,19}$/D', $generation)))) {
            throw new AssetStorageException('The cloud asset reference is invalid.');
        }
        $this->objectName = $objectName; $this->generation = $generation; $this->client = $client;
    }

    public function backend(): string { return 'gcs'; }

    private function bucket(): object
    {
        if ($this->client === null) {
            $this->client = asset_gcs_client();
        }
        return $this->client->bucket($this->bucketName);
    }

    public function storeUpload(string $key, string $temporaryPath): array
    {
        asset_validate_storage_key($key);
        if ($this->objectName !== null) { throw new AssetStorageException('Cannot replace a stored cloud asset.'); }
        if (!is_uploaded_file($temporaryPath)) { throw new AssetStorageException('A received PHP upload is required.'); }
        $source = @fopen($temporaryPath, 'rb');
        if ($source === false) { throw new AssetStorageException('Could not read the received upload.'); }
        try {
            $name = 'assets/' . $key;
            $object = $this->bucket()->upload($source, [
                'name' => $name, 'ifGenerationMatch' => '0', 'resumable' => false, 'validate' => true,
                'metadata' => ['contentType' => (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath),
                    'cacheControl' => 'private, no-store'],
            ]);
            $info = $object->info();
            $generation = (string) ($info['generation'] ?? '');
            if (($info['name'] ?? '') !== $name || !preg_match('/^[1-9][0-9]{0,19}$/D', $generation)) {
                throw new AssetStorageException('Cloud storage returned an invalid object reference.');
            }
            $this->objectName = $name; $this->generation = $generation; $this->uploadedKey = $key;
            return ['backend' => 'gcs', 'bucket' => $this->bucketName, 'object' => $name, 'generation' => $generation];
        } catch (Throwable $e) {
            // SDK exceptions may contain request URLs and auth details; controllers see only this message.
            throw new AssetStorageException('Cloud upload could not finish. Please try again later.');
        } finally { if (is_resource($source)) { fclose($source); } }
    }

    private function object(string $key): object
    {
        asset_validate_storage_key($key);
        if ($this->objectName !== 'assets/' . $key || $this->generation === null) {
            throw new AssetStorageException('The cloud asset reference does not match its storage key.');
        }
        return $this->bucket()->object($this->objectName, ['generation' => $this->generation]);
    }

    public function openRead(string $key)
    {
        $temporary = null; $remote = null;
        try {
            // Request at most the limit plus one byte, then reject an oversized response.
            // The SDK selects the stored generation via object(), never the latest object.
            $remote = $this->object($key)->downloadAsStream([
                'restOptions' => ['headers' => ['Range' => 'bytes=0-10485760']],
            ]);
            $temporary = tmpfile();
            if ($temporary === false) { throw new AssetStorageException('Private temporary storage is unavailable.'); }
            $size = 0;
            while (!$remote->eof()) {
                $chunk = $remote->read(65536); $size += strlen($chunk);
                if ($size > 10 * 1024 * 1024 || ($chunk === '' && !$remote->eof())
                    || fwrite($temporary, $chunk) !== strlen($chunk)) {
                    throw new AssetStorageException('Cloud download exceeds its size limit or could not finish.');
                }
            }
            rewind($temporary);
            return $temporary;
        } catch (Throwable $e) {
            if (is_resource($temporary)) { fclose($temporary); }
            throw new AssetStorageException('The original cloud file is temporarily unavailable.');
        } finally { if ($remote !== null) { $remote->close(); } }
    }

    public function remove(string $key): void
    {
        // Cleanup is permitted only for an upload made by this adapter instance.
        if ($this->uploadedKey !== $key) { throw new AssetStorageException('Cloud cleanup requires the original upload reference.'); }
        try { $this->object($key)->delete(['ifGenerationMatch' => $this->generation]); }
        catch (Google\Cloud\Core\Exception\NotFoundException $e) { return; }
        catch (Throwable $e) { throw new AssetStorageException('Could not remove an uncommitted cloud upload.'); }
    }

    public function withLocalFile(string $key, callable $inspect): mixed
    {
        $stream = $this->openRead($key);
        try { return $inspect(stream_get_meta_data($stream)['uri']); }
        finally { fclose($stream); }
    }
}
