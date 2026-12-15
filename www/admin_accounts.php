<?php
require_once __DIR__ . '/account_rules.php';
require_once dirname(__DIR__) . '/database/users.php';

/** Lock both accounts so concurrent revocations cannot remove the last admin. */
function admin_change_role(PDO $pdo, int $actorId, int $targetId, string $action, string $requestedRole = ''): bool
{
    if ($actorId <= 0 || $targetId <= 0 || $actorId === $targetId) {
        return false;
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT ' . user_columns('userID', 'Role', 'EmailVerified') . ' FROM users WHERE userID IN (?, ?) ORDER BY userID FOR UPDATE');
        $stmt->execute([$actorId, $targetId]);
        $accounts = [];
        foreach ($stmt->fetchAll() as $account) {
            $accounts[(int) $account['userID']] = $account;
        }
        $actor = $accounts[$actorId] ?? null;
        $target = $accounts[$targetId] ?? null;
        $newRole = $target ? admin_role_transition($target, $action, $requestedRole) : null;
        if (!account_has_role($actor, 'admin') || $newRole === null) {
            $pdo->rollBack();
            return false;
        }
        $stmt = $pdo->prepare('UPDATE users SET Role = ? WHERE userID = ?');
        $stmt->execute([$newRole, $targetId]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
