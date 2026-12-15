<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/access.php';

function current_user(): ?array {
    global $pdo;
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['userID'])) {
            $stmt = $pdo->prepare('SELECT ' . user_columns('userID', 'FirstName', 'Role') . ' FROM users WHERE userID = ?');
            $stmt->execute([$_SESSION['userID']]);
            $user = $stmt->fetch() ?: null;
        }
    }
    return $user;
}
