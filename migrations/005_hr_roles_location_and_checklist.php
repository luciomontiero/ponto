<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    };
    $foreignKeyExists = static function (string $table, string $name) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?');
        $stmt->execute([$table, $name]);
        return (int)$stmt->fetchColumn() > 0;
    };
    $indexExists = static function (string $table, string $name) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
        $stmt->execute([$table, $name]);
        return (int)$stmt->fetchColumn() > 0;
    };
    $addColumn = static function (string $table, string $column, string $definition) use ($pdo, $columnExists): void {
        if (!$columnExists($table, $column)) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    };

    $addColumn('admins', 'role', "ENUM('rh','supervisor') NOT NULL DEFAULT 'rh'");
    $addColumn('employees', 'supervisor_id', 'INT NULL');
    if (!$indexExists('employees', 'idx_employees_supervisor')) {
        $pdo->exec('ALTER TABLE employees ADD INDEX idx_employees_supervisor (supervisor_id)');
    }
    if (!$foreignKeyExists('employees', 'fk_employees_supervisor')) {
        $pdo->exec('ALTER TABLE employees ADD CONSTRAINT fk_employees_supervisor FOREIGN KEY (supervisor_id) REFERENCES admins(id) ON DELETE SET NULL');
    }

    $pdo->exec("ALTER TABLE time_requests MODIFY status ENUM('Solicitado','Ativo','Expirado','Cancelado') NOT NULL DEFAULT 'Solicitado'");
    $addColumn('time_requests', 'location_latitude', 'DECIMAL(10,7) NULL');
    $addColumn('time_requests', 'location_longitude', 'DECIMAL(10,7) NULL');
    $addColumn('time_requests', 'location_received_at', 'DATETIME NULL');
    $addColumn('whatsapp_reply_confirmations', 'answer_received_at', 'DATETIME NULL');
    $addColumn('whatsapp_reply_confirmations', 'location_latitude', 'DECIMAL(10,7) NULL');
    $addColumn('whatsapp_reply_confirmations', 'location_longitude', 'DECIMAL(10,7) NULL');
    $addColumn('whatsapp_reply_confirmations', 'location_received_at', 'DATETIME NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_document_checklist (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        document_type VARCHAR(40) NOT NULL,
        status ENUM('Pendente','Recebido','Validado','Nao_aplicavel') NOT NULL,
        updated_by INT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_employee_document (employee_id,document_type),
        CONSTRAINT fk_employee_document_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
        CONSTRAINT fk_employee_document_admin FOREIGN KEY (updated_by) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
};
