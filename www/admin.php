<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_accounts.php';
require_once __DIR__ . '/ui.php';
$me = require_role('admin');

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$flash = $_SESSION['admin_flash'] ?? '';
unset($_SESSION['admin_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    $targetId = is_string($_POST['target_id'] ?? null)
        ? filter_var($_POST['target_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $role = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';

    if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
        http_response_code(403);
        $flash = 'Invalid request token. Refresh the page and try again.';
    } elseif ($targetId === false || !in_array($action, ['approve', 'revoke', 'set_role'], true)) {
        http_response_code(400);
        $flash = 'Invalid account action.';
    } elseif ($targetId === (int) $me['userID']) {
        $flash = 'You cannot change your own role.';
    } else {
        try {
            $changed = admin_change_role($pdo, (int) $me['userID'], $targetId, $action, $role);
            $_SESSION['admin_flash'] = $changed
                ? match ($action) {
                    'approve' => 'Administrator request approved.',
                    'revoke' => 'Administrator access or request revoked. The account is now a regular user.',
                    default => 'Role updated.',
                }
                : 'No change made. The account may have changed, or approval still requires email verification.';
            header('Location: admin.php', true, 303);
            exit;
        } catch (PDOException $e) {
            error_log('Admin role update failed: ' . $e->getMessage());
            $flash = 'We could not update this account. Please try again.';
        }
    }
}

try {
    // Verification tokens, authenticator secrets, and codes are never displayed.
    $users = $pdo->query('SELECT ' . user_columns('userID', 'FirstName', 'LastName', 'Email', 'Role', 'Status', 'EmailVerified', 'RegDatetime', 'LoginDatetime', 'LogoutDatetime') . " FROM users ORDER BY (Role = 'admin_pending') DESC, RegDatetime DESC, userID DESC")->fetchAll();
} catch (PDOException $e) {
    error_log('Admin account listing failed: ' . $e->getMessage());
    http_response_code(503);
    $users = [];
    $flash = 'The account list is temporarily unavailable. Please try again later.';
}

ui_header('Account administration', $me);
?>
<main id="main-content" class="container py-4">
    <section class="surface-card">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div><h1>Account administration</h1><p class="text-secondary mb-0">Review administrator requests and manage account access.</p></div>
            <a class="btn btn-outline-primary" href="admin.php">Refresh accounts</a>
        </div>
        <?php ui_alert($flash, 'info'); ?>
        <p class="small text-secondary">Applicants must verify their email before approval. Revoke returns an administrator or pending applicant to a regular user. You cannot change your own role.</p>
        <div class="table-responsive">
            <table class="table align-middle">
                <caption>Pending administrator requests appear first.</caption>
                <thead><tr><th scope="col">Account</th><th scope="col">Role</th><th scope="col">Email verification</th><th scope="col">Session</th><th scope="col">Registered</th><th scope="col">Last login / logout</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($users as $row): $isSelf = (int) $row['userID'] === (int) $me['userID']; ?>
                    <tr>
                        <td><strong><?= ui_escape($row['FirstName'] . ' ' . $row['LastName']) ?></strong><br><span class="small"><?= ui_escape($row['Email']) ?></span><br><span class="small text-secondary">#<?= (int) $row['userID'] ?></span></td>
                        <td><?= ui_escape($row['Role'] === 'admin_pending' ? 'Administrator pending' : ucfirst($row['Role'])) ?></td>
                        <td><?= (int) $row['EmailVerified'] === 1 ? 'Verified' : 'Awaiting verification' ?></td>
                        <td><?= (int) $row['Status'] === 1 ? 'Online' : 'Offline' ?></td>
                        <td><?= ui_escape($row['RegDatetime']) ?></td>
                        <td><span class="small">Login: <?= ui_escape($row['LoginDatetime'] ?? 'Never') ?><br>Logout: <?= ui_escape($row['LogoutDatetime'] ?? 'Never') ?></span></td>
                        <td>
                            <?php if ($isSelf): ?><span class="small text-secondary">Your account</span>
                            <?php elseif (in_array($row['Role'], ['admin_pending', 'admin', 'user', 'moderator'], true)): ?>
                                <form method="post" class="d-flex flex-wrap gap-2">
                                    <input type="hidden" name="csrf" value="<?= ui_escape($_SESSION['csrf']) ?>">
                                    <input type="hidden" name="target_id" value="<?= (int) $row['userID'] ?>">
                                    <?php if ($row['Role'] === 'admin_pending'): ?>
                                        <button class="btn btn-primary btn-sm" name="action" value="approve" <?= (int) $row['EmailVerified'] !== 1 ? 'disabled' : '' ?>>Approve administrator</button>
                                        <button class="btn btn-outline-danger btn-sm" name="action" value="revoke">Revoke request</button>
                                    <?php elseif ($row['Role'] === 'admin'): ?>
                                        <button class="btn btn-outline-danger btn-sm" name="action" value="revoke">Revoke administrator</button>
                                    <?php else: ?>
                                        <select class="form-select form-select-sm w-auto" name="role" aria-label="Role for account <?= (int) $row['userID'] ?>">
                                            <?php foreach (['user', 'moderator'] as $role): ?><option value="<?= $role ?>" <?= $row['Role'] === $role ? 'selected' : '' ?>><?= ucfirst($role) ?></option><?php endforeach; ?>
                                        </select>
                                        <button class="btn btn-outline-primary btn-sm" name="action" value="set_role">Save role</button>
                                    <?php endif; ?>
                                </form>
                            <?php else: ?><span class="small text-secondary">No available actions</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($users === []): ?><tr><td colspan="7">No accounts available.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <a href="dashboard.php">Back to your overview</a>
    </section>
</main>
<?php ui_footer(); ?>
