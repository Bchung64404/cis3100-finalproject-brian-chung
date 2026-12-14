<?php
// The entry point selects the role; never accept a role from submitted data.
define('REGISTRATION_ROLE', 'user');
require __DIR__ . '/registration_page.php';
