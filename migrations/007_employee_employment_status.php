<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $stmt->execute(['employees', 'employment_status']);
    $statusColumnExists = (int)$stmt->fetchColumn() > 0;
    if (!$statusColumnExists) {
        $pdo->exec("ALTER TABLE employees ADD COLUMN employment_status ENUM('Ativo','Afastado','Desativado') NOT NULL DEFAULT 'Ativo'");
        $pdo->exec("UPDATE employees SET employment_status=IF(active=1,'Ativo','Desativado')");
    }
};
