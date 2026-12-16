<?php
// CLI setup only: run with the migration login before the first migration.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/database/connection.php';
try {
    if (database_driver() !== 'pgsql') { throw new RuntimeException('PostgreSQL is required.'); }
    $app = getenv('PGAPP_USER') ?: '';
    $password = getenv('PGAPP_PASSWORD') ?: '';
    if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $app) || strlen($password) < 16 || str_contains($password, "\0")) {
        throw new RuntimeException('Set PGAPP_USER and a PGAPP_PASSWORD of at least 16 characters.');
    }
    $pdo = database_connection();
    if ($app === $pdo->query('SELECT current_user')->fetchColumn() || $app === (getenv('PGWORKER_USER') ?: '')) {
        throw new RuntimeException('Application, worker, and migration logins must differ.');
    }
    $pdo->beginTransaction();
    $pdo->query('SELECT pg_advisory_xact_lock(3100, 1)')->fetchColumn();
    $stmt = $pdo->prepare('SELECT rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolinherit, rolcanlogin FROM pg_roles WHERE rolname = ?');
    $stmt->execute([$app]); $role = $stmt->fetch();
    $quoted = '"' . $app . '"';
    if (!$role) {
        $pdo->exec("CREATE ROLE $quoted LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD " . $pdo->quote($password));
    } else {
        $membership = $pdo->prepare('SELECT COUNT(*) FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member WHERE r.rolname = ?');
        $membership->execute([$app]);
        if ($role['rolsuper'] || $role['rolcreatedb'] || $role['rolcreaterole'] || $role['rolreplication']
            || $role['rolinherit'] || !$role['rolcanlogin'] || (int) $membership->fetchColumn() !== 0) {
            throw new RuntimeException('Existing application login must be unprivileged, NOINHERIT, with no memberships.');
        }
    }
    $database = '"' . str_replace('"', '""', $pdo->query('SELECT current_database()')->fetchColumn()) . '"';
    $pdo->exec("GRANT CONNECT ON DATABASE $database TO $quoted");
    $pdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
    $pdo->exec("GRANT USAGE ON SCHEMA public TO $quoted");
    $pdo->commit();
    echo "Application login is ready. Run migrations to grant application table permissions.\n";
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    // Do not print SQL: CREATE ROLE contains a password.
    fwrite(STDERR, "Application bootstrap failed. Check PostgreSQL setup privileges, distinct logins, and environment settings.\n");
    exit(1);
}
