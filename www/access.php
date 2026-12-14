<?php
require_once __DIR__ . '/account_rules.php';

// current_user() is supplied by auth.php. Tests replace only that data provider.
function require_login(): array
{
    $user = current_user();
    if (!$user) {
        http_response_code(302);
        header('Location: login.php');
        exit;
    }
    return $user;
}

function require_role(string ...$roles): array
{
    $user = require_login();
    if (!account_has_role($user, ...$roles)) {
        http_response_code(403);
        exit('403 Forbidden: you do not have access to this page.');
    }
    return $user;
}

function has_role(string ...$roles): bool
{
    return account_has_role(current_user(), ...$roles);
}
