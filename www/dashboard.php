<?php
require 'db.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/asset_service.php';
require_once __DIR__ . '/asset_search.php';
if (!isset($_SESSION['userID'])) {
    header('Location: login.php');
    exit;
}
$stmt = $pdo->prepare('SELECT ' . user_columns() . ' FROM users WHERE userID = ?');
$stmt->execute([$_SESSION['userID']]);
$profile = $stmt->fetch();
if (!$profile) {
    unset($_SESSION['userID']);
    header('Location: login.php');
    exit;
}
$initial = preg_match('/^./us', $profile['FirstName'], $initialMatch) ? strtoupper($initialMatch[0]) : '';
$showAssets = assets_enabled();
$assetPage = ['rows' => [], 'next' => null];
$assetError = '';
$assetFlash = $_SESSION['asset_flash'] ?? '';
unset($_SESSION['asset_flash']);
if ($showAssets) {
    if (empty($_SESSION['asset_csrf'])) { $_SESSION['asset_csrf'] = bin2hex(random_bytes(32)); }
    $before = isset($_GET['before_asset']) && is_string($_GET['before_asset'])
        ? filter_var($_GET['before_asset'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    if (isset($_GET['before_asset']) && ($before === null || $before === false)) {
        http_response_code(400);
        $assetError = 'Invalid file list page. Use Most recent files to return to the list.';
    } else {
        try {
            $assetPage = list_assets($pdo, (int) $profile['userID'], $before);
        } catch (PDOException $e) {
            error_log('Asset listing failed: ' . $e->getMessage());
            $assetError = 'Your file list is temporarily unavailable. Please try again later.';
        }
    }
}
ui_header('Your overview', $profile);
?>
<main id="main-content" class="container dashboard-layout">
    <section class="dashboard-hero mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4"><span class="eyebrow">YOUR OVERVIEW</span><span class="status-badge"><span class="status-dot"></span> Signed in</span></div>
        <div class="d-flex align-items-center gap-3"><div class="profile-avatar" aria-hidden="true"><?= ui_escape($initial) ?></div><div><h1 class="mb-2">Welcome, <?= ui_escape($profile['FirstName']) ?>.</h1><p class="mb-0 text-secondary">A little overview of your account, all in one place.</p></div></div>
    </section>
    <div class="row g-4">
        <section class="col-lg-7"><div class="surface-card"><div class="d-flex justify-content-between align-items-center gap-3"><h2 class="mb-0">Your profile</h2><span class="badge rounded-pill text-bg-light border"><?= ui_escape(ucfirst($profile['Role'])) ?></span></div>
            <?php if ($profile['Role'] === 'admin_pending'): ?><div class="alert alert-info mt-3" role="status">Your administrator request is awaiting approval. You can use your account while an existing administrator reviews your request.</div><?php endif; ?>
            <dl class="detail-list"><div><dt>Full name</dt><dd><?= ui_escape($profile['FirstName'] . ' ' . $profile['LastName']) ?></dd></div><div><dt>Email address</dt><dd><?= ui_escape($profile['Email']) ?></dd></div><div><dt>Member since</dt><dd><?= ui_escape($profile['RegDatetime']) ?></dd></div><div><dt>Account ID</dt><dd>#<?= ui_escape($profile['userID']) ?></dd></div></dl>
        </div></section>
        <section class="col-lg-5"><div class="surface-card"><h2 class="mb-2">Sign-in &amp; security</h2><p class="small text-secondary mb-2">Your account at a glance.</p>
            <a class="btn btn-outline-primary btn-sm mb-2" href="reset.php">Change password</a>
            <div class="verification-row"><span class="verification-icon"><?= ui_icon('mail') ?></span><div><span class="small fw-semibold d-block">Email address</span><span class="small text-secondary"><?= $profile['EmailVerified'] ? 'Verified' : 'Awaiting verification' ?></span></div><?php if ($profile['EmailVerified']): ?><span class="ms-auto text-success"><?= ui_icon('check') ?></span><?php endif; ?></div>
            <div class="verification-row"><span class="verification-icon"><?= ui_icon('lock') ?></span><div><span class="small fw-semibold d-block">Authenticator app</span><span class="small text-secondary"><?= empty($profile['TotpSecret']) ? 'Not connected' : 'Connected' ?></span></div><?php if (!empty($profile['TotpSecret'])): ?><span class="ms-auto text-success"><?= ui_icon('check') ?></span><?php endif; ?></div>
            <dl class="detail-list mt-2"><div><dt>Last sign-in</dt><dd><?= ui_escape($profile['LoginDatetime'] ?? 'No sign-in recorded') ?></dd></div><div><dt>Previous sign-out</dt><dd><?= ui_escape($profile['LogoutDatetime'] ?? 'No sign-out recorded') ?></dd></div></dl>
        </div></section>
    </div>
    <?php if ($showAssets): ?>
    <section id="your-assets" class="surface-card mt-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
            <h2 class="mb-0">Your files</h2>
            <?php if (asset_search_enabled()): ?><a class="btn btn-outline-primary btn-sm" href="search.php">Search your files</a><?php endif; ?>
            <form method="get" action="dashboard.php#your-assets" class="mb-0">
                <!-- Change the query on every submission to avoid fragment-only navigation. -->
                <input type="hidden" name="refresh_assets" value="<?= bin2hex(random_bytes(8)) ?>">
                <?php if ($before): ?><input type="hidden" name="before_asset" value="<?= (int) $before ?>"><?php endif; ?>
                <button class="btn btn-outline-primary btn-sm" type="submit">Refresh status</button>
            </form>
        </div>
        <?php if ((getenv('ENV_MODE') ?: 'local') === 'cloud' && getenv('CLOUD_PROCESSING_ENABLED') !== '1'): ?>
            <p class="small text-secondary">Cloud uploads can be downloaded immediately. Automatic cloud inspection is not available yet; new cloud files will remain queued.</p>
        <?php else: ?>
            <p class="small text-secondary">Files are inspected in the background. Refresh status to see the latest results.
                <?php if (getenv('VERTEX_IMAGE_TAGGING') === '1'): ?>New cloud images also receive AI tags.<?php endif; ?>
                <?php if (getenv('VERTEX_PDF_SUMMARIES') === '1'): ?>New cloud PDFs also receive AI summaries.<?php endif; ?>
                <?php if (getenv('VERTEX_AUDIO_TRANSCRIPTION') === '1'): ?>New cloud audio files also receive AI transcripts.<?php endif; ?>
                <?php if (getenv('VERTEX_EMBEDDINGS') === '1'): ?>AI results and embedding status appear in file details when processing completes.<?php endif; ?>
                <?php if (getenv('VERTEX_IMAGE_TAGGING') !== '1' && getenv('VERTEX_PDF_SUMMARIES') !== '1' && getenv('VERTEX_AUDIO_TRANSCRIPTION') !== '1'): ?>Completed means file inspection; AI results are not enabled.<?php endif; ?>
            </p>
        <?php endif; ?>
        <?php ui_alert($assetFlash, 'success'); ui_alert($assetError, 'warning'); ?>
        <form action="upload.php" method="post" enctype="multipart/form-data" class="mb-4">
            <input type="hidden" name="csrf" value="<?= ui_escape($_SESSION['asset_csrf']) ?>">
            <div class="row g-3 align-items-end">
                <div class="col-md"><label class="form-label" for="asset">Choose a file</label><input class="form-control" id="asset" name="asset" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.mp3,.wav" aria-describedby="asset-help" required></div>
                <div class="col-md-auto"><button class="btn btn-primary" type="submit">Upload file</button></div>
            </div>
            <p class="form-text mb-0" id="asset-help">JPEG, PNG, WebP, PDF, MP3, or WAV. One file at a time, up to 10 MiB. Files are private to your account.</p>
        </form>
        <?php if ($assetError === '' && $assetPage['rows'] === []): ?>
            <p class="text-secondary"><?= isset($_GET['before_asset']) ? 'No older files on this page.' : 'You have not uploaded any files yet.' ?></p>
        <?php elseif ($assetPage['rows'] !== []): ?>
            <div class="table-responsive d-none d-md-block"><table class="table align-middle">
                <caption>Your uploads, newest first. Up to <?= ASSET_PAGE_SIZE ?> files per page.</caption>
                <thead><tr><th scope="col">File</th><th scope="col">Size</th><th scope="col">Status</th><th scope="col">Uploaded</th><th scope="col">Action</th></tr></thead>
                <tbody><?php foreach ($assetPage['rows'] as $asset): ?>
                    <tr>
                        <td class="text-break-anywhere"><span class="fw-semibold"><?= ui_escape($asset['original_name']) ?></span><br><span class="small text-secondary"><?= ui_escape($asset['mime_type']) ?></span></td>
                        <td class="text-nowrap"><?= (int) $asset['size_bytes'] < 1048576 ? number_format((int) $asset['size_bytes'] / 1024, 1) . ' KiB' : number_format((int) $asset['size_bytes'] / 1048576, 2) . ' MiB' ?></td>
                        <td><?php ui_asset_status($asset); ui_asset_processing_details($asset); ?></td>
                        <td><span class="small"><?= ui_escape($asset['created_at']) ?></span></td>
                        <td><a class="btn btn-outline-primary btn-sm" href="download.php?id=<?= (int) $asset['id'] ?>" aria-label="<?= ui_escape('Download ' . $asset['original_name']) ?>">Download</a></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <ul class="list-unstyled d-md-none mb-0" aria-label="Your uploads, newest first">
                <?php foreach ($assetPage['rows'] as $asset): ?>
                <li class="border-top pt-3 pb-3">
                    <p class="fw-semibold text-break-anywhere mb-1"><?= ui_escape($asset['original_name']) ?></p>
                    <p class="small text-secondary mb-2"><?= ui_escape($asset['mime_type']) ?> &middot; <?= (int) $asset['size_bytes'] < 1048576 ? number_format((int) $asset['size_bytes'] / 1024, 1) . ' KiB' : number_format((int) $asset['size_bytes'] / 1048576, 2) . ' MiB' ?></p>
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-2"><?php ui_asset_status($asset); ?><a class="btn btn-outline-primary btn-sm" href="download.php?id=<?= (int) $asset['id'] ?>" aria-label="<?= ui_escape('Download ' . $asset['original_name']) ?>">Download</a></div>
                    <?php ui_asset_processing_details($asset); ?>
                    <p class="small text-secondary text-break-anywhere mb-0">Uploaded: <?= ui_escape($asset['created_at']) ?></p>
                </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <nav class="d-flex flex-wrap gap-3 mt-3" aria-label="File list pages">
            <?php if (isset($_GET['before_asset'])): ?><a href="dashboard.php#your-assets">Most recent files</a><?php endif; ?>
            <?php if ($assetPage['next'] !== null): ?><a href="dashboard.php?before_asset=<?= $assetPage['next'] ?>#your-assets">Older files</a><?php endif; ?>
        </nav>
    </section>
    <?php endif; ?>
    <?php if ($profile['Role'] === 'admin'): ?><section class="surface-card mt-4 d-flex flex-wrap align-items-center justify-content-between gap-3"><div><h2 class="mb-1">Account administration</h2><p class="small text-secondary mb-0">Review accounts and manage access permissions.</p></div><a class="btn btn-outline-primary" href="admin.php">Open admin <?= ui_icon('arrow') ?></a></section><?php endif; ?>
</main>
<?php ui_footer(); ?>
