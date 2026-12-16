<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/asset_service.php';
require_once __DIR__ . '/ui.php';
$profile = require_login();
if (!assets_enabled()) { http_response_code(404); exit('Not found.'); }

$status = 422;
$message = '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    $status = 405;
    $message = 'Use the upload form on your dashboard.';
} elseif ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 12 * 1024 * 1024) {
    $status = 413;
    $message = 'The upload is too large. Files must be 10 MiB or smaller.';
} else {
    $token = $_POST['csrf'] ?? null;
    $expected = $_SESSION['asset_csrf'] ?? '';
    if (!is_string($token) || $expected === '' || !hash_equals($expected, $token)) {
        $status = 403;
        $message = 'Invalid request token. Return to your dashboard and try again.';
    } else {
        try {
            $file = $_FILES['asset'] ?? [];
            if (!is_array($file)) { throw new InvalidArgumentException('Choose one file to upload.'); }
            create_asset($pdo, (int) $profile['userID'], $file);
            $_SESSION['asset_flash'] = (getenv('ENV_MODE') ?: 'local') === 'cloud' && getenv('CLOUD_PROCESSING_ENABLED') !== '1'
                ? 'Your file was uploaded. You can download it below; cloud inspection is not available yet.'
                : 'Your file was uploaded and queued for inspection. You can download it below.';
            header('Location: dashboard.php#your-assets', true, 303);
            exit;
        } catch (LengthException $e) {
            $status = 413;
            $message = $e->getMessage();
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Asset upload failed: ' . $e->getMessage());
            $status = 503;
            $message = 'We could not save your file. Please try again later.';
        }
    }
}
http_response_code($status);
ui_header('Upload feedback', $profile);
?>
<main id="main-content" class="container py-4"><section class="surface-card">
    <h1>Upload feedback</h1>
    <?php ui_alert($message); ?>
    <a class="btn btn-outline-primary" href="dashboard.php#your-assets">Back to your files</a>
</section></main>
<?php ui_footer(); ?>
