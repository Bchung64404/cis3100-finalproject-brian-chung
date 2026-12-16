<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/database/connection.php';

/** Provision a separate local worker login, including on existing installations. */
function provision_postgres_worker(PDO $pdo): void
{
    $worker = getenv('PGWORKER_USER') ?: '';
    if ($worker === '') { return; }
    $password = getenv('PGWORKER_PASSWORD') ?: '';
    if (!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $worker) || strlen($password) < 16 || str_contains($password, "\0")) {
        throw new RuntimeException('Worker login requires a valid PGWORKER_USER and PGWORKER_PASSWORD of at least 16 characters.');
    }
    if ($worker === (getenv('PGAPP_USER') ?: '') || $worker === $pdo->query('SELECT current_user')->fetchColumn()) {
        throw new RuntimeException('Worker, application, and migration database logins must differ.');
    }
    $quotedWorker = '"' . $worker . '"';
    $role = $pdo->prepare('SELECT rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolinherit, rolcanlogin FROM pg_roles WHERE rolname = ?');
    $role->execute([$worker]);
    $permissions = $role->fetch();
    if (!$permissions) {
        $pdo->exec("CREATE ROLE $quotedWorker LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD " . $pdo->quote($password));
    } else {
        $membership = $pdo->prepare('SELECT COUNT(*) FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member WHERE r.rolname = ?');
        $membership->execute([$worker]);
        if ($permissions['rolsuper'] || $permissions['rolcreatedb'] || $permissions['rolcreaterole'] || $permissions['rolreplication']
            || $permissions['rolinherit'] || !$permissions['rolcanlogin'] || (int) $membership->fetchColumn() !== 0) {
            throw new RuntimeException('The existing worker login must be unprivileged, NOINHERIT, and have no role memberships.');
        }
    }
    $access = $pdo->prepare("SELECT has_table_privilege(?, 'users', 'SELECT,INSERT,UPDATE,DELETE')
        OR has_table_privilege(?, 'assets', 'INSERT,DELETE,TRUNCATE')
        OR has_column_privilege(?, 'assets', 'owner_id', 'UPDATE')
        OR has_column_privilege(?, 'assets', 'storage_key', 'UPDATE')
        OR has_column_privilege(?, 'assets', 'storage_backend', 'UPDATE')
        OR has_column_privilege(?, 'assets', 'storage_bucket', 'UPDATE')
        OR has_column_privilege(?, 'assets', 'storage_object', 'UPDATE')
        OR has_column_privilege(?, 'assets', 'storage_generation', 'UPDATE')
        OR has_table_privilege(?, 'asset_events', 'INSERT,DELETE,TRUNCATE')
        OR has_column_privilege(?, 'asset_events', 'payload', 'UPDATE')
        OR has_column_privilege(?, 'asset_events', 'asset_id', 'UPDATE')
        OR has_column_privilege(?, 'asset_events', 'id', 'UPDATE')
        OR has_column_privilege(?, 'asset_events', 'event_type', 'UPDATE')
        OR has_column_privilege(?, 'asset_events', 'created_at', 'UPDATE')
        OR has_schema_privilege(?, 'public', 'CREATE')
        OR has_table_privilege(?, 'web_sessions', 'SELECT,INSERT,UPDATE,DELETE')");
    $access->execute(array_fill(0, 16, $worker));
    if ($access->fetchColumn()) { throw new RuntimeException('The worker login has unexpected account, upload, or schema privileges.'); }
    $database = '"' . str_replace('"', '""', $pdo->query('SELECT current_database()')->fetchColumn()) . '"';
    $pdo->exec("GRANT CONNECT ON DATABASE $database TO $quotedWorker");
    $pdo->exec("GRANT USAGE ON SCHEMA public TO $quotedWorker");
    $pdo->exec("GRANT SELECT ON assets, schema_migrations TO $quotedWorker");
    $pdo->exec("GRANT SELECT ON asset_events TO $quotedWorker");
    $pdo->exec("GRANT UPDATE (acknowledged_at) ON asset_events TO $quotedWorker");
    $pdo->exec("GRANT UPDATE (status, processing_attempts, processing_token, processing_started_at, processed_at,
        next_attempt_at, processing_result, processing_error, text_embedding, multimodal_embedding) ON assets TO $quotedWorker");
}

function verify_postgres_vectors(PDO $pdo): void
{
    $extension = $pdo->query("SELECT COUNT(*) FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace
        WHERE e.extname = 'vector' AND n.nspname = 'public'")->fetchColumn();
    $columns = $pdo->query("SELECT a.attname, format_type(a.atttypid, a.atttypmod) AS type,
        a.attnotnull, a.atthasdef, t.typname, n.nspname
        FROM pg_attribute a JOIN pg_type t ON t.oid = a.atttypid JOIN pg_namespace n ON n.oid = t.typnamespace
        WHERE a.attrelid = 'public.assets'::regclass AND NOT a.attisdropped
        AND a.attname IN ('text_embedding', 'multimodal_embedding')")->fetchAll(PDO::FETCH_UNIQUE);
    foreach (['text_embedding' => 'vector(768)', 'multimodal_embedding' => 'vector(1408)'] as $name => $type) {
        $column = $columns[$name] ?? null;
        if ((int) $extension !== 1 || !$column || $column['type'] !== $type || $column['typname'] !== 'vector'
            || $column['nspname'] !== 'public' || $column['attnotnull'] || $column['atthasdef']) {
            throw new RuntimeException("assets.$name requires nullable $type from the public pgvector extension with no default.");
        }
    }
    foreach (['text_embedding', 'multimodal_embedding'] as $column) {
        $name = 'assets_' . $column . '_hnsw';
        $stmt = $pdo->prepare("SELECT pg_get_indexdef(i.indexrelid) FROM pg_index i
            WHERE i.indexrelid = to_regclass(?) AND i.indrelid = 'public.assets'::regclass
            AND i.indisvalid AND i.indisready AND NOT i.indisunique");
        $stmt->execute(['public.' . $name]);
        $expected = "CREATE INDEX $name ON public.assets USING hnsw ($column vector_cosine_ops) WHERE (((status)::text = 'completed'::text) AND ($column IS NOT NULL))";
        if ($stmt->fetchColumn() !== $expected) { throw new RuntimeException("Missing or incompatible search index: $name."); }
    }
}

function verify_postgres_assets(PDO $pdo): void
{
    $columns = $pdo->query("SELECT column_name, data_type, is_nullable, character_maximum_length, column_default, is_identity
        FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'assets'")->fetchAll(PDO::FETCH_UNIQUE);
    $expected = [
        'id' => ['bigint', null], 'owner_id' => ['integer', null],
        'original_name' => ['character varying', 255], 'storage_key' => ['character', 64],
        'mime_type' => ['character varying', 100], 'size_bytes' => ['bigint', null],
        'status' => ['character varying', 20], 'created_at' => ['timestamp with time zone', null],
        'storage_backend' => ['character varying', 20],
    ];
    foreach ($expected as $name => $definition) {
        $column = $columns[$name] ?? null;
        if (!$column || $column['is_nullable'] !== 'NO' || [$column['data_type'], $column['character_maximum_length']] !== $definition) {
            throw new RuntimeException("assets.$name differs from the required schema.");
        }
    }
    foreach ([
        'processing_attempts' => ['integer', 'NO', null],
        'processing_token' => ['character varying', 'YES', 64],
        'processing_started_at' => ['timestamp with time zone', 'YES', null],
        'processed_at' => ['timestamp with time zone', 'YES', null],
        'next_attempt_at' => ['timestamp with time zone', 'NO', null],
        'processing_result' => ['jsonb', 'YES', null],
        'processing_error' => ['character varying', 'YES', 300],
        'storage_bucket' => ['character varying', 'YES', 222],
        'storage_object' => ['character varying', 'YES', 71],
        'storage_generation' => ['character varying', 'YES', 20],
    ] as $name => $definition) {
        $column = $columns[$name] ?? null;
        if (!$column || [$column['data_type'], $column['is_nullable'], $column['character_maximum_length']] !== $definition) {
            throw new RuntimeException("assets.$name differs from the required processing schema.");
        }
    }
    if ($columns['processing_attempts']['column_default'] !== '0' || $columns['next_attempt_at']['column_default'] !== 'CURRENT_TIMESTAMP') {
        throw new RuntimeException('Assets require initial processing attempt and scheduling defaults.');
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
        'assets_attempts_nonnegative' => 'CHECK ((processing_attempts >= 0))',
        'assets_processing_token_format' => "CHECK (((processing_token IS NULL) OR ((processing_token)::text ~ '^[a-f0-9]{64}$'::text)))",
        'assets_processing_result_object' => "CHECK (((processing_result IS NULL) OR (jsonb_typeof(processing_result) = 'object'::text)))",
        'assets_storage_backend_supported' => "CHECK (((storage_backend)::text = ANY ((ARRAY['local'::character varying, 'gcs'::character varying])::text[])))",
        'assets_storage_reference' => "CHECK (((((storage_backend)::text = 'local'::text) AND (storage_bucket IS NULL) AND (storage_object IS NULL) AND (storage_generation IS NULL)) OR (((storage_backend)::text = 'gcs'::text) AND (storage_bucket IS NOT NULL) AND (storage_object IS NOT NULL) AND (storage_generation IS NOT NULL) AND ((storage_bucket)::text ~ '^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$'::text) AND ((storage_object)::text = ('assets/'::text || (storage_key)::text)) AND ((storage_generation)::text ~ '^[1-9][0-9]{0,19}$'::text))))",
    ];
    $uniqueKey = $pdo->query("SELECT COUNT(*) FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attname = 'storage_key'
        WHERE i.indrelid = 'public.assets'::regclass AND i.indisunique AND i.indisvalid
        AND i.indnatts = 1 AND i.indkey::text = a.attnum::text")->fetchColumn();
    $cloudUnique = $pdo->query("SELECT COUNT(*) FROM pg_index WHERE indexrelid = to_regclass('public.assets_gcs_reference_unique')
        AND indrelid = 'public.assets'::regclass AND indisunique AND indisvalid
        AND pg_get_indexdef(indexrelid) = 'CREATE UNIQUE INDEX assets_gcs_reference_unique ON public.assets USING btree (storage_bucket, storage_object, storage_generation) WHERE ((storage_backend)::text = ''gcs''::text)'")->fetchColumn();
    if ((int) $ownership !== 1 || (int) $uniqueKey < 1 || (int) $cloudUnique !== 1 || array_diff_assoc($expectedConstraints, $constraints)) {
        throw new RuntimeException('Assets require owner references, unique storage keys, and validation constraints.');
    }
}

function verify_postgres_asset_events(PDO $pdo): void
{
    // Catalog metadata is visible to the web login without granting access to event payloads.
    $columns = $pdo->query("SELECT a.attname AS column_name, format_type(a.atttypid, NULL) AS data_type,
        CASE WHEN a.attnotnull THEN 'NO' ELSE 'YES' END AS is_nullable,
        CASE WHEN t.typname = 'varchar' THEN a.atttypmod - 4 ELSE NULL END AS character_maximum_length
        FROM pg_attribute a JOIN pg_type t ON t.oid = a.atttypid
        WHERE a.attrelid = 'public.asset_events'::regclass AND a.attnum > 0 AND NOT a.attisdropped")->fetchAll(PDO::FETCH_UNIQUE);
    foreach (['id' => ['uuid', 'NO', null], 'asset_id' => ['bigint', 'NO', null],
        'event_type' => ['character varying', 'NO', 40], 'payload' => ['jsonb', 'NO', null],
        'created_at' => ['timestamp with time zone', 'NO', null], 'acknowledged_at' => ['timestamp with time zone', 'YES', null]] as $name => $definition) {
        $column = $columns[$name] ?? null;
        if (!$column || [$column['data_type'], $column['is_nullable'], $column['character_maximum_length']] !== $definition) {
            throw new RuntimeException("asset_events.$name differs from the required event schema.");
        }
    }
    $trigger = $pdo->query("SELECT COUNT(*) FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
        WHERE t.tgrelid = 'public.assets'::regclass AND t.tgname = 'asset_uploaded_event'
        AND NOT t.tgisinternal AND t.tgenabled = 'O' AND t.tgtype = 5
        AND p.proname = 'enqueue_asset_uploaded' AND p.prosecdef")->fetchColumn();
    $unique = $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conrelid = 'public.asset_events'::regclass
        AND contype = 'u' AND conkey = ARRAY[(SELECT attnum FROM pg_attribute WHERE attrelid = 'public.asset_events'::regclass AND attname = 'asset_id')]")->fetchColumn();
    if ((int) $trigger !== 1 || (int) $unique !== 1) {
        throw new RuntimeException('Assets require an active transactional event trigger and one event per asset.');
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
    verify_postgres_asset_events($pdo);
    verify_postgres_vectors($pdo);
    $sessionColumns = $pdo->query("SELECT column_name, data_type FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'web_sessions' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($sessionColumns !== ['session_id' => 'character varying', 'payload' => 'text', 'expires_at' => 'timestamp with time zone']) {
        throw new RuntimeException('Web session schema is missing or incompatible.');
    }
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
        $pdo->exec("GRANT SELECT ON assets TO $quotedRole");
        $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON web_sessions TO $quotedRole");
        // Existing installations had table-wide INSERT, which would include new vectors.
        $pdo->exec("REVOKE INSERT ON assets FROM $quotedRole");
        $pdo->exec("GRANT INSERT (owner_id, original_name, storage_key, mime_type, size_bytes, storage_backend,
            storage_bucket, storage_object, storage_generation) ON assets TO $quotedRole");
        $pdo->exec("GRANT USAGE, SELECT ON SEQUENCE assets_id_seq TO $quotedRole");
    }
    if (!$check) {
        provision_postgres_worker($pdo);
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
