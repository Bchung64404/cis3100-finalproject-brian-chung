<?php

/** Permission predicate shared by the actual page guards. */
function account_has_role(?array $user, string ...$roles): bool
{
    return $user !== null
        && isset($user['Role'])
        && is_string($user['Role'])
        && in_array($user['Role'], $roles, true);
}

/** Normalize text fields without changing the submitted password. */
function registration_data(array $input): array
{
    $data = [];
    foreach (['firstname', 'lastname', 'email', 'password'] as $field) {
        $value = $input[$field] ?? '';
        $data[$field] = is_string($value) ? $value : '';
        if ($field !== 'password') {
            $data[$field] = trim($data[$field]);
        }
    }
    return $data;
}

/** Return field errors before a registration query or email is attempted. */
function registration_errors(array $input): array
{
    $data = registration_data($input);
    $errors = [];
    $labels = ['firstname' => 'First name', 'lastname' => 'Last name', 'email' => 'Email address', 'password' => 'Password'];
    foreach ($labels as $field => $label) {
        if ($data[$field] === '') {
            $errors[$field] = "$label is required.";
        }
    }
    foreach (['firstname', 'lastname'] as $field) {
        if ($data[$field] !== '') {
            $characters = preg_match_all('/./us', $data[$field]);
            if ($characters === false) {
                $errors[$field] = $labels[$field] . ' must contain valid text.';
            } elseif ($characters > 100) {
                $errors[$field] = $labels[$field] . ' must be 100 characters or fewer.';
            }
        }
    }
    if ($data['email'] !== '' && (strlen($data['email']) > 255 || filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    return $errors;
}
