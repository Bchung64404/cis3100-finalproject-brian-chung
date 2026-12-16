<?php
require_once __DIR__ . '/auth.php';
$profile = require_login();
if (empty($_SESSION['password_csrf'])) { $_SESSION['password_csrf'] = bin2hex(random_bytes(32)); }

$message = '';
$messageType = 'danger';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? null;
    $current = $_POST['current_password'] ?? null;
    $newPass = $_POST['new_password'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['password_csrf'], $token)) {
        http_response_code(403); $message = 'Invalid request token. Refresh the page and try again.';
    } elseif (!is_string($current) || !is_string($newPass) || strlen($newPass) < 8 || strlen($newPass) > 72) {
        http_response_code(422); $message = 'Enter your current password and a new password between 8 and 72 bytes.';
    } else {
        $stmt = $pdo->prepare('SELECT Password FROM users WHERE userID = ?');
        $stmt->execute([$profile['userID']]);
        $oldHash = $stmt->fetchColumn();
        if (is_string($oldHash) && password_verify($current, $oldHash)) {
            $newHash = password_hash($newPass, PASSWORD_BCRYPT);
            $update = $pdo->prepare('UPDATE users SET Password = ? WHERE userID = ? AND Password = ?');
            $update->execute([$newHash, $profile['userID'], $oldHash]);
            if ($update->rowCount() === 1) {
                session_regenerate_id(true);
                $_SESSION['password_csrf'] = bin2hex(random_bytes(32));
                $message = 'Your password has been updated.'; $messageType = 'success';
            } else { $message = 'Your password changed during this request. Please sign in again.'; }
        } else {
            http_response_code(422); $message = 'Your current password did not match.';
        }
    }
}

require_once __DIR__ . '/ui.php';
?>
<?php ui_header('Change password', $profile); ?>
<main id="main-content" class="container py-4"><section class="surface-card">
<h1>Change your password</h1>
<?php ui_alert($message, $messageType); ?>
<form method="post">
    <input type="hidden" name="csrf" value="<?= ui_escape($_SESSION['password_csrf']) ?>">
    <div class="mb-3"><label class="form-label" for="current_password">Current password</label><input class="form-control" type="password" id="current_password" name="current_password" autocomplete="current-password" required></div>
    <div class="mb-4"><label class="form-label" for="new_password">New password</label><input class="form-control" type="password" id="new_password" name="new_password" autocomplete="new-password" placeholder="Enter a new password" required></div>
    <button class="btn btn-primary w-100" type="submit">Update password <?= ui_icon('arrow') ?></button>
</form>
<p class="mt-3 mb-0"><a href="dashboard.php">Back to your account</a></p>
</section></main>
<?php ui_footer(); ?>
