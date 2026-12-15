<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/database/connection.php';

function verify_postgres_assets(PDO $pdo): void
{
    $columns = $pdo->query("SELECT column_name, data_type, is_nullable, character_maximum_length, column_default, is_identity
        FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'assets'")->fetchAll(PDO::FETCH_UNIQUE);
    $expected = [
        'id' => ['bigint', null], 'owner_id' => ['integer', null],
        'original_name' => ['character varying', 255], 'storage_key' => ['character', 64],
        'mime_type' => ['character varying', 100], 'size_bytes' => ['bigint', null],
        'status' => ['character varying', 20], 'created_at' => ['timestamp with time zone', null],
    ];
    foreach ($expected as $name => $definition) {
        $column = $columns[$name] ?? null;
        if (!$column || $column['is_nullable'] !== 'NO' || [$column['data_type'], $column['character_maximum_length']] !== $definition) {
            throw new RuntimeException("assets.$name differs from the required schema.");
        }
    }
    if ($columns['id']['is_identity'] !== 'YES' || $columns['status']['column_default'] !== "'queued'::character varying"
        || $columns['created_at']['column_default'] !== 'CURRENT_TIMESTAMP') {
        throw new RuntimeException('Assets require generated IDs, queued defaults, and creation timestamps.');
    }
    $ownership = $pdo->query("SELECT COUNT(*) FROM pg_constraint c
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attname = 'owner_id'
        JOIN pg_attribute u ON u.attrelid = c.confrelid AND u.attname = 'userid'
        WHERE c.conrelid = 'public.assets'::regclass AND c.confrelid = 'public.users'::regclass
        AND c.contype = 'f' AND c.conkey = ARRAY[a.attnum] AND c.confkey = ARRAY[u.attnum]
        AND c.confdeltype = 'r' AND c.convalidated")->fetchColumn();
    $constraints = $pdo->query("SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'public.assets'::regclass
        AND convalidated")->fetchAll(PDO::FETCH_KEY_PAIR);
    $expectedConstraints = [
        'assets_pkey' => 'PRIMARY KEY (id)',
        'assets_storage_key_format' => "CHECK ((storage_key ~ '^[a-f0-9]{64}$'::text))",
        'assets_size_limit' => 'CHECK (((size_bytes > 0) AND (size_bytes <= 10485760)))',
        'assets_status_values' => "CHECK (((status)::text = ANY ((ARRAY['queued'::character varying, 'processing'::character varying, 'completed'::character varying, 'failed'::character varying])::text[])))",
    ];
    $uniqueKey = $pdo->query("SELECT COUNT(*) FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attname = 'storage_key'
        WHERE i.indrelid = 'public.assets'::regclass AND i.indisunique AND i.indisvalid
        AND i.indnatts = 1 AND i.indkey::text = a.attnum::text")->fetchColumn();
    if ((int) $ownership !== 1 || (int) $uniqueKey < 1 || array_diff_assoc($expectedConstraints, $constraints)) {
        throw new RuntimeException('Assets require owner references, unique storage keys, and validation constraints.');
    }
}

function verify_postgres_users(PDO $pdo): void
{
    $columns = $pdo->query("SELECT column_name, data_type, is_nullable, character_maximum_length, column_default, is_identity
        FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'users'")->fetchAll(PDO::FETCH_UNIQUE);
    $expected = [
        'userid' => ['integer', 'NO', null],
        'firstname' => ['character varying', 'NO', 100],
        'lastname' => ['character varying', 'NO', 100],
        'email' => ['character varying', 'NO', 255],
        'password' => ['character varying', 'NO', 255],
        'status' => ['integer', 'YES', null],
        'role' => ['character varying', 'NO', 20],
        'emailverified' => ['integer', 'YES', null],
        'emailverificationtoken' => ['character varying', 'YES', 64],
        'twofactorpin' => ['character varying', 'YES', 6],
        'twofactorcreatedat' => ['timestamp without time zone', 'YES', null],
        'totpsecret' => ['character varying', 'YES', 32],
        'regdatetime' => ['timestamp without time zone', 'YES', null],
        'logindatetime' => ['timestamp without time zone', 'YES', null],
        'logoutdatetime' => ['timestamp without time zone', 'YES', null],
    ];
    foreach ($expected as $name => $definition) {
        $column = $columns[$name] ?? null;
        if (!$column || [$column['data_type'], $column['is_nullable'], $column['character_maximum_length']] !== $definition) {
            throw new RuntimeException("users.$name differs from the required PostgreSQL schema.");
        }
    }
    foreach (['status' => '0', 'emailverified' => '0', 'role' => "'user'::character varying", 'regdatetime' => 'CURRENT_TIMESTAMP'] as $name => $default) {
        if ($columns[$name]['column_default'] !== $default) {
            throw new RuntimeException("users.$name has an unexpected default.");
        }
    }
    if ($columns['userid']['is_identity'] !== 'YES') {
        throw new RuntimeException('users.userid must be an identity column.');
    }
    $primary = $pdo->query("SELECT a.attname FROM pg_constraint c
        JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
        WHERE c.conrelid = 'public.users'::regclass AND c.contype = 'p' ORDER BY a.attname")->fetchAll(PDO::FETCH_COLUMN);
    $uniqueEmail = $pdo->query("SELECT pg_get_indexdef(i.indexrelid) FROM pg_index i
        WHERE i.indrelid = 'public.users'::regclass AND i.indisunique AND i.indisvalid
        AND i.indnatts = 1 AND pg_get_expr(i.indexprs, i.indrelid) = 'lower((email)::text)'")->fetchColumn();
    if ($primary !== ['userid'] || !$uniqueEmail) {
        throw new RuntimeException('users requires a userid primary key and a case-insensitive unique email index.');
    }
}

$pdo = null;
$locked = false;
$exitCode = 0;
try {
    if (database_driver() !== 'pgsql') {
        throw new RuntimeException('The PostgreSQL runner requires DB_DRIVER=pgsql.');
    }
    $args = array_slice($argv, 1);
    if (count($args) > 1 || ($args && $args[0] !== '--check')) {
        throw new RuntimeException('Usage: php scripts/migrate.php [--check] (PostgreSQL)');
    }
    $check = ($args[0] ?? '') === '--check';
    $files = glob(dirname(__DIR__) . '/database/postgres/migrations/*.sql');
    sort($files, SORT_STRING);
    if (!$files || basename($files[0]) !== '001_create_users.sql') {
        throw new RuntimeException('The initial PostgreSQL migration is missing.');
    }
    $pdo = database_connection();
    $pdo->exec("SET lock_timeout TO '30s'");
    // Session locks serialize migrations and checks for this database.
    $pdo->query('SELECT pg_advisory_lock(3100, 1)')->fetchColumn();
    $locked = true;
    $historyExists = $pdo->query("SELECT to_regclass('public.schema_migrations')")->fetchColumn();
    $usersExist = $pdo->query("SELECT to_regclass('public.users')")->fetchColumn();
    if (!$historyExists && $usersExist) {
        throw new RuntimeException('Existing users table has no migration history. Inspect and plan an explicit import; automatic adoption is disabled.');
    }
    if (!$historyExists && $check) {
        throw new RuntimeException('Database is not initialized. Run migrations before launching.');
    }
    if (!$check) {
        $pdo->beginTransaction();
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(190) PRIMARY KEY,
            checksum CHAR(64) NOT NULL,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
    }
    $history = $pdo->query('SELECT version, checksum, applied_at FROM schema_migrations')->fetchAll(PDO::FETCH_UNIQUE);
    $versions = array_map('basename', $files);
    foreach ($history as $version => $entry) {
        if (!in_array($version, $versions, true) || $entry['applied_at'] === null) {
            throw new RuntimeException("Unknown or incomplete migration: $version.");
        }
    }
    foreach ($files as $file) {
        $version = basename($file);
        $checksum = hash_file('sha256', $file);
        if (isset($history[$version])) {
            if (!hash_equals($history[$version]['checksum'], $checksum)) {
                throw new RuntimeException("Applied migration was changed: $version. Add a new migration instead.");
            }
            echo "Already applied: $version\n";
            continue;
        }
        if ($check) {
            throw new RuntimeException("Pending migration: $version");
        }
        $pdo->exec(file_get_contents($file));
        $insert = $pdo->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
        $insert->execute([$version, $checksum]);
        echo "Applied: $version (awaiting transaction commit)\n";
    }
    verify_postgres_users($pdo);
    verify_postgres_assets($pdo);
    $appUser = getenv('PGAPP_USER');
    if (!$check && $appUser !== false && $appUser !== '') {
        $role = $pdo->prepare('SELECT rolsuper, rolcreatedb, rolcreaterole FROM pg_roles WHERE rolname = ?');
        $role->execute([$appUser]);
        $permissions = $role->fetch();
        if (!$permissions || $permissions['rolsuper'] || $permissions['rolcreatedb'] || $permissions['rolcreaterole']) {
            throw new RuntimeException('PGAPP_USER must name an existing, unprivileged application role.');
        }
        $quotedRole = '"' . str_replace('"', '""', $appUser) . '"';
        $pdo->exec("GRANT USAGE ON SCHEMA public TO $quotedRole");
        $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON users TO $quotedRole");
        $pdo->exec("GRANT USAGE, SELECT ON SEQUENCE users_userid_seq TO $quotedRole");
        $pdo->exec("GRANT SELECT ON schema_migrations TO $quotedRole");
        $pdo->exec("GRANT SELECT, INSERT ON assets TO $quotedRole");
        $pdo->exec("GRANT USAGE, SELECT ON SEQUENCE assets_id_seq TO $quotedRole");
    }
    if (!$check) {
        $pdo->commit();
    }
    echo "Database schema is ready (PostgreSQL).\n";
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Database setup failed: ' . $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if ($locked) {
        $pdo->query('SELECT pg_advisory_unlock(3100, 1)')->fetchColumn();
    }
}
exit($exitCode);
