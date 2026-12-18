<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $stmt->execute(['employees', 'waha_chat_id']);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN waha_chat_id VARCHAR(100) NULL');
    }
};
