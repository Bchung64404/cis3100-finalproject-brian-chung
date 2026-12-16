<?php
require_once dirname(__DIR__) . '/database/connection.php';

try {
    $pdo = database_connection();
    if (session_status() === PHP_SESSION_NONE) {
        $backend = getenv('SESSION_BACKEND') ?: 'files';
        if ($backend === 'pgsql' && database_driver() === 'pgsql') {
            require_once dirname(__DIR__) . '/database/sessions.php';
            ini_set('session.use_strict_mode', '1');
            ini_set('session.gc_maxlifetime', '1800');
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
            session_set_cookie_params(['path' => '/', 'secure' => getenv('SESSION_COOKIE_SECURE') === '1',
                'httponly' => true, 'samesite' => 'Lax']);
            session_set_save_handler(new PostgresSessionHandler(database_connection()), true);
        } elseif ($backend !== 'files') { throw new RuntimeException('Invalid session backend.'); }
        if (!session_start()) { throw new RuntimeException('Session startup failed.'); }
    }
} catch (Throwable $e) {
    error_log('Database/session startup failed: ' . get_class($e));
    http_response_code(503);
    exit('The service is temporarily unavailable. Please try again later.');
}
