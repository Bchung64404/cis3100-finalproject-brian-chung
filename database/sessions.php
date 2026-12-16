<?php
/** PostgreSQL-backed PHP sessions for disposable/multiple Cloud Run instances. */
final class PostgresSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private ?string $lockedId = null;
    public function __construct(private PDO $pdo, private int $ttl = 1800)
    {
        $this->pdo->exec("SET statement_timeout = '65s'");
    }
    private function valid(string $id): bool { return (bool) preg_match('/^[A-Za-z0-9,-]{22,128}$/D', $id); }
    private function lock(string $id): void
    {
        if (!$this->valid($id)) { throw new RuntimeException('Invalid session ID.'); }
        if ($this->lockedId === $id) { return; }
        $this->close();
        $q = $this->pdo->prepare('SELECT pg_advisory_lock(3101, hashtext(?))');
        $q->execute([$id]); $this->lockedId = $id;
    }
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool
    {
        if ($this->lockedId !== null) {
            $q = $this->pdo->prepare('SELECT pg_advisory_unlock(3101, hashtext(?))');
            $q->execute([$this->lockedId]); $this->lockedId = null;
        }
        return true;
    }
    public function validateId(string $id): bool
    {
        if (!$this->valid($id)) { return false; }
        $q = $this->pdo->prepare('SELECT 1 FROM web_sessions WHERE session_id = ? AND expires_at > CURRENT_TIMESTAMP');
        $q->execute([$id]); return $q->fetchColumn() !== false;
    }
    public function read(string $id): string|false
    {
        $this->lock($id);
        $q = $this->pdo->prepare('SELECT payload FROM web_sessions WHERE session_id = ? AND expires_at > CURRENT_TIMESTAMP');
        $q->execute([$id]); $payload = $q->fetchColumn();
        if ($payload === false) { return ''; }
        $data = base64_decode($payload, true);
        if ($data === false) { throw new RuntimeException('Invalid stored session.'); }
        return $data;
    }
    public function write(string $id, string $data): bool
    {
        $this->lock($id);
        if (strlen($data) > 196608) { throw new RuntimeException('Session is too large.'); }
        $q = $this->pdo->prepare('INSERT INTO web_sessions(session_id,payload,expires_at)
            VALUES (?, ?, CURRENT_TIMESTAMP + CAST(? AS interval))
            ON CONFLICT (session_id) DO UPDATE SET payload = EXCLUDED.payload, expires_at = EXCLUDED.expires_at');
        return $q->execute([$id, base64_encode($data), $this->ttl . ' seconds']);
    }
    public function updateTimestamp(string $id, string $data): bool
    {
        $this->lock($id);
        $q = $this->pdo->prepare('UPDATE web_sessions SET expires_at = CURRENT_TIMESTAMP + CAST(? AS interval) WHERE session_id = ?');
        return $q->execute([$this->ttl . ' seconds', $id]);
    }
    public function destroy(string $id): bool
    {
        $this->lock($id);
        $q = $this->pdo->prepare('DELETE FROM web_sessions WHERE session_id = ?');
        return $q->execute([$id]);
    }
    public function gc(int $max_lifetime): int|false
    {
        return $this->pdo->exec('DELETE FROM web_sessions WHERE expires_at < CURRENT_TIMESTAMP');
    }
}
