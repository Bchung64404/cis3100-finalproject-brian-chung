<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Source checkouts use www/; the PHP image mounts that directory as html/.
$storageFile = dirname(__DIR__) . '/www/gcs_storage.php';
if (!is_file($storageFile)) { $storageFile = dirname(__DIR__) . '/html/gcs_storage.php'; }
require_once $storageFile;
$args = array_slice($argv, 1);
if (count($args) > 1 || ($args && $args[0] !== '--write-test')) {
    fwrite(STDERR, "Usage: php scripts/check-gcs.php [--write-test]\n"); exit(2);
}
$object = null; $generation = null; $exit = 0;
try {
    if ((getenv('ENV_MODE') ?: 'local') !== 'cloud') { throw new RuntimeException('Use the GCS Compose override to run this check.'); }
    $storage = asset_storage_for_upload();
    $credentialFile = getenv('GOOGLE_APPLICATION_CREDENTIALS');
    if ($credentialFile && (!is_file($credentialFile) || !is_readable($credentialFile))) {
        throw new RuntimeException('The ADC file is not readable by the container user.');
    }
    $bucket = asset_gcs_client()->bucket(getenv('GCS_BUCKET'));
    // Forces an authenticated request without requiring bucket-admin metadata privileges.
    foreach ($bucket->objects(['prefix' => 'connection-tests/', 'maxResults' => 1, 'resultLimit' => 1]) as $_) { break; }
    echo "PASS authenticated object access to the configured bucket.\n";
    if ($args) {
        $bytes = "Smart Asset connection check\n";
        $uploaded = $bucket->upload($bytes, ['name' => 'connection-tests/app-' . bin2hex(random_bytes(16)) . '.txt',
            'ifGenerationMatch' => '0', 'metadata' => ['contentType' => 'text/plain', 'cacheControl' => 'private, no-store']]);
        $info = $uploaded->info(); $generation = (string) $info['generation'];
        $object = $bucket->object($info['name'], ['generation' => $generation]);
        if ($object->downloadAsString() !== $bytes) { throw new RuntimeException('Downloaded test bytes differ.'); }
        echo "PASS create-only upload and generation-pinned original download.\n";
    }
} catch (Throwable $e) {
    $exit = 1;
    fwrite(STDERR, "GCS check failed. Verify the SDK, ADC login, project, bucket, and object IAM grants.\n");
    // Print configuration errors only; raw SDK exceptions can contain sensitive URLs.
    if ($e instanceof AssetStorageException || get_class($e) === RuntimeException::class) {
        fwrite(STDERR, $e->getMessage() . "\n");
    }
} finally {
    if ($object !== null && $generation !== null) {
        try { $object->delete(['ifGenerationMatch' => $generation]); echo "PASS test object cleanup.\n"; }
        catch (Throwable $e) { $exit = 1; fwrite(STDERR, "Test object cleanup failed; inspect the bucket's connection-tests/ prefix.\n"); }
    }
}
exit($exit);
