<?php

/** Explicit aliases preserve the account array keys on both database engines. */
function user_columns(string ...$columns): string
{
    $allowed = ['userID', 'FirstName', 'LastName', 'Email', 'Password', 'Status', 'Role',
        'EmailVerified', 'EmailVerificationToken', 'TwoFactorPin', 'TwoFactorCreatedAt',
        'TotpSecret', 'RegDatetime', 'LoginDatetime', 'LogoutDatetime'];
    $columns = $columns ?: $allowed;
    foreach ($columns as $column) {
        if (!in_array($column, $allowed, true)) {
            throw new InvalidArgumentException('Unknown account column.');
        }
    }
    return implode(', ', array_map(fn($column) => $column . ' AS "' . $column . '"', $columns));
}
