<?php
if (!defined('REGISTRATION_ROLE') || !in_array(REGISTRATION_ROLE, ['user', 'admin_pending'], true)) {
    http_response_code(404);
    exit;
}
require __DIR__ . '/db.php';
require __DIR__ . '/mailer.php';
require_once __DIR__ . '/account_rules.php';

$adminRegistration = REGISTRATION_ROLE === 'admin_pending';
if (empty($_SESSION['registration_csrf'])) {
    $_SESSION['registration_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$messageType = 'danger';
$registration = registration_data($_POST);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $first = $registration['firstname'];
    $last = $registration['lastname'];
    $email = $registration['email'];
    $pass = $registration['password'];
    $errors = registration_errors($_POST);
    $csrf = $_POST['csrf'] ?? '';
    if (!is_string($csrf) || !hash_equals($_SESSION['registration_csrf'], $csrf)) {
        $errors['csrf'] = 'Invalid request token. Refresh the page and try again.';
        http_response_code(403);
    }

    if ($errors === []) {
        try {
            $stmt = $pdo->prepare("SELECT userID FROM users WHERE LOWER(Email) = LOWER(?)");
            $stmt->execute([$email]);

            if ($stmt->fetchColumn() !== false) {
                $message = "An account with this email already exists. Sign in to continue."; $messageType = "danger";
            } else {
                $hashedPass = password_hash($pass, PASSWORD_BCRYPT);
                // Extra Credit Feature: Create a unique hex security token payload
                $verificationToken = bin2hex(random_bytes(16));

                $insert = $pdo->prepare("INSERT INTO users (FirstName, LastName, Email, Password, Role, Status, EmailVerified, EmailVerificationToken, RegDatetime) VALUES (?, ?, ?, ?, ?, 0, 0, ?, NOW())");
                $insert->execute([$first, $last, $email, $hashedPass, REGISTRATION_ROLE, $verificationToken]);

                $appUrl = rtrim(getenv('APP_URL') ?: 'http://localhost:8080', '/');
                $verifyLink = htmlspecialchars($appUrl . '/verify_email.php?token=' . $verificationToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $emailSubject = "Activate Your Docker Core Account Profile";
                $safeFirst = htmlspecialchars($first, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $approvalNote = $adminRegistration ? '<p>Your administrator request is pending review. Verifying your email does not grant administrator access.</p>' : '';
                $emailContent = "
                    <h3>Welcome to the 3-Tier Laboratory Stack, {$safeFirst}!</h3>
                    {$approvalNote}
                    <p>Please click the secure network connection verification link below to authorize your device profile:</p>
                    <p><a href='{$verifyLink}' style='background:#0076ff; color:#fff; padding:10px; text-decoration:none; border-radius:4px; display:inline-block;'>Verify My Email Address</a></p>
                    <br>
                    <small>Token verification hash signature: <code>{$verificationToken}</code></small>
                ";
                if (sendSystemMail($email, "{$first} {$last}", $emailSubject, $emailContent)) {
                    $message = "Your account is created. Check your inbox for a verification link.";
                    if ($adminRegistration) {
                        $message .= ' Administrator access requires approval by an existing administrator.';
                    }
                    $messageType = "success";
                } else {
                    $message = "Your account was created, but the verification email could not be sent. Please try again later."; $messageType = "warning";
                    if ($adminRegistration) {
                        $message .= ' Your administrator request remains pending and requires email verification and approval.';
                    }
                }
            }
        } catch (\PDOException $e) {
            error_log('Registration failed: ' . $e->getMessage());
            $message = "We could not create your account. Please try again later.";
            $messageType = "danger";
        }
    } else {
        $message = implode(' ', $errors);
        $messageType = 'warning';
    }
}

require_once __DIR__ . '/ui.php';
?>
<?php ui_auth_start($adminRegistration ? 'Request administrator access' : 'Create your account', $adminRegistration ? 'Create an account, verify your email, then wait for an administrator to approve your request.' : 'A few details now. Your own space in a moment.', 1); ui_alert($message, $messageType); ?>
<?php if ($adminRegistration): ?><p class="small text-secondary">You can sign in and set up your authenticator while your request is pending. Administrative tools become available after approval.</p><?php endif; ?>
<form method="post">
    <input type="hidden" name="csrf" value="<?= ui_escape($_SESSION['registration_csrf']) ?>">
    <div class="row g-3 mb-3">
        <div class="col-sm-6"><label class="form-label" for="firstname">First name</label><input class="form-control" id="firstname" name="firstname" autocomplete="given-name" maxlength="100" placeholder="First name" value="<?= ui_escape($registration['firstname']) ?>" required></div>
        <div class="col-sm-6"><label class="form-label" for="lastname">Last name</label><input class="form-control" id="lastname" name="lastname" autocomplete="family-name" maxlength="100" placeholder="Last name" value="<?= ui_escape($registration['lastname']) ?>" required></div>
    </div>
    <div class="mb-3"><label class="form-label" for="email">Email address</label><input class="form-control" type="email" id="email" name="email" autocomplete="email" maxlength="255" placeholder="you@example.com" value="<?= ui_escape($registration['email']) ?>" aria-describedby="email-help" required><div id="email-help" class="form-text">We'll send a link to confirm your email.</div></div>
    <div class="mb-4"><label class="form-label" for="password">Password</label><input class="form-control" type="password" id="password" name="password" autocomplete="new-password" placeholder="Create a password" required></div>
    <button class="btn btn-primary w-100" type="submit"><?= $adminRegistration ? 'Submit administrator request' : 'Create account' ?> <?= ui_icon('arrow') ?></button>
</form>
<div class="form-divider"></div><p class="auth-bottom mb-3">Already have an account? <a class="fw-semibold" href="login.php">Sign in</a></p>
<p class="text-center small"><?php if ($adminRegistration): ?><a href="register.php">Create a regular account instead</a><?php else: ?><a href="adminRegister.php">Request an administrator account</a><?php endif; ?></p>
<p class="text-center small mb-0"><a href="verify_email.php">Have a verification token?</a></p>
<?php ui_auth_end(); ?>
