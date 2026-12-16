<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/asset_search.php';
require_once __DIR__ . '/ui.php';
$profile = require_login();
if (!asset_search_enabled()) { http_response_code(404); exit('Not found.'); }
if (empty($_SESSION['asset_csrf'])) { $_SESSION['asset_csrf'] = bin2hex(random_bytes(32)); }
$mode = 'text'; $query = ''; $rows = []; $searched = false; $message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['asset_csrf'], $token)) {
        http_response_code(403); $message = 'Invalid request token. Return to your dashboard and try again.';
    } elseif ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 2 * 1024 * 1024) {
        http_response_code(413); $message = 'The query is too large. Query images must be 1 MiB or smaller.';
    } else {
        try {
            $mode = $_POST['mode'] ?? '';
            $query = $_POST['query'] ?? '';
            if (!is_string($mode) || !in_array($mode, ['text', 'image'], true) || !is_string($query) || strlen($query) > 4000) {
                throw new InvalidArgumentException('Choose a search type and enter a valid query.');
            }
            $image = null;
            if ($mode === 'image') {
                if (!is_array($_FILES['query_image'] ?? null)) { throw new InvalidArgumentException('Choose a query image.'); }
                $image = validate_search_image($_FILES['query_image']);
            }
            // Keep inference bounded per session; invalid input/CSRF never invokes Vertex.
            $now = time();
            if ($now - (int) ($_SESSION['last_asset_search'] ?? 0) < 5) {
                http_response_code(429); $message = 'Please wait five seconds between searches.';
            } else {
                if ($mode === 'text' && trim($query) === '') { throw new InvalidArgumentException('Enter a search description.'); }
                $_SESSION['last_asset_search'] = $now;
                $vector = asset_query_embedding($mode, $query, $image);
                $rows = search_owned_assets($pdo, (int) $profile['userID'], $mode, $vector);
                $searched = true;
            }
        } catch (InvalidArgumentException $e) { http_response_code(422); $message = $e->getMessage(); }
        catch (Throwable $e) {
            http_response_code(503);
            error_log('Asset search failed: ' . get_class($e));
            $message = 'Search is temporarily unavailable. Please try again later. If this persists, ask the administrator to check Vertex access and search configuration.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405); header('Allow: GET, POST'); $message = 'Use the search form below.';
}
// Bound redisplayed input even for rejected requests.
if (!is_string($query) || strlen($query) > 4000) { $query = ''; }
if (!is_string($mode) || !in_array($mode, ['text', 'image'], true)) { $mode = 'text'; }
ui_header('Search your files', $profile);
?>
<main id="main-content" class="container py-4">
    <section class="surface-card">
        <h1>Search your files</h1>
        <p class="text-secondary">Describe what you are looking for, or use an image to find related images, documents, and recordings. Only your completed files with generated embeddings can appear.</p>
        <?php ui_alert($message, 'warning'); ?>
        <form method="post" action="search.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= ui_escape($_SESSION['asset_csrf']) ?>">
            <label class="form-label" for="search-mode">Search using</label>
            <select class="form-select mb-3" name="mode" id="search-mode"><option value="text" <?= $mode === 'text' ? 'selected' : '' ?>>Text description</option><option value="image" <?= $mode === 'image' ? 'selected' : '' ?>>Query image</option></select>
            <label class="form-label" for="query">Text description</label>
            <textarea class="form-control mb-3" name="query" id="query" maxlength="1000" rows="2"><?= ui_escape($query) ?></textarea>
            <label class="form-label" for="query-image">Query image</label>
            <input class="form-control" type="file" name="query_image" id="query-image" accept=".jpg,.jpeg,.png" aria-describedby="query-image-help">
            <p class="form-text" id="query-image-help">For image searches: JPEG or PNG, up to 1 MiB and 4096 pixels on either side. The query image is sent for analysis and is not saved in your files.</p>
            <button type="submit" class="btn btn-primary">Search</button>
            <a class="btn btn-outline-primary" href="dashboard.php#your-assets">Back to your files</a>
        </form>
    </section>
    <?php if ($searched): ?>
    <section class="surface-card mt-4" aria-labelledby="search-results">
        <h2 id="search-results">Closest matches</h2>
        <p class="small text-secondary">Up to 10 results, ranked by similarity. These are nearest matches, not guaranteed matches. Image searches use visual content and short English text descriptions from documents and recordings.</p>
        <?php if ($rows === []): ?><p>No searchable files found. Upload a new file and wait for its embeddings to be generated.</p><?php else: ?>
        <ol class="mb-0">
            <?php foreach ($rows as $asset): ?>
            <li class="mb-3 text-break-anywhere">
                <span class="fw-semibold"><?= ui_escape($asset['original_name']) ?></span>
                <span class="small text-secondary">(<?= ui_escape($asset['mime_type']) ?>)</span>
                <?php ui_asset_processing_details($asset); ?>
                <a class="btn btn-outline-primary btn-sm" href="download.php?id=<?= (int) $asset['id'] ?>" aria-label="<?= ui_escape('Download ' . $asset['original_name']) ?>">Download</a>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<?php ui_footer(); ?>
