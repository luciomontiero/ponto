<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    };
    $indexExists = static function (string $table, string $index) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
        $stmt->execute([$table, $index]);
        return (int)$stmt->fetchColumn() > 0;
    };
    $constraintExists = static function (string $table, string $constraint) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?');
        $stmt->execute([$table, $constraint]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $pdo->exec("ALTER TABLE employees MODIFY employment_status ENUM('Ativo','Afastado','Desativado','Ferias') NOT NULL DEFAULT 'Ativo'");
    $pdo->exec("CREATE TABLE IF NOT EXISTS schedule_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL UNIQUE,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS schedule_template_days (
        id INT AUTO_INCREMENT PRIMARY KEY,
        template_id INT NOT NULL,
        weekday TINYINT UNSIGNED NOT NULL,
        start_time TIME NOT NULL,
        lunch_start TIME NOT NULL,
        lunch_end TIME NOT NULL,
        end_time TIME NOT NULL,
        UNIQUE KEY uq_schedule_template_weekday (template_id,weekday),
        CONSTRAINT fk_schedule_day_template FOREIGN KEY (template_id) REFERENCES schedule_templates(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    if (!$columnExists('employees', 'schedule_template_id')) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN schedule_template_id INT NULL');
    }
    if (!$columnExists('employees', 'vacation_starts_on')) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN vacation_starts_on DATE NULL');
    }
    if (!$columnExists('employees', 'vacation_ends_on')) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN vacation_ends_on DATE NULL');
    }

    $pdo->exec("INSERT IGNORE INTO schedule_templates(name,active,created_at)
        SELECT CONCAT('Escala de ',LEFT(e.name,80),' #',e.id),1,NOW()
        FROM employees e
        WHERE EXISTS (SELECT 1 FROM schedules s WHERE s.employee_id=e.id)");
    $pdo->exec("INSERT IGNORE INTO schedule_template_days(template_id,weekday,start_time,lunch_start,lunch_end,end_time)
        SELECT t.id,s.weekday,s.start_time,s.lunch_start,s.lunch_end,s.end_time
        FROM schedules s
        JOIN employees e ON e.id=s.employee_id
        JOIN schedule_templates t ON t.name=CONCAT('Escala de ',LEFT(e.name,80),' #',e.id)");
    $pdo->exec("UPDATE employees e
        JOIN schedule_templates t ON t.name=CONCAT('Escala de ',LEFT(e.name,80),' #',e.id)
        SET e.schedule_template_id=t.id
        WHERE e.schedule_template_id IS NULL");

    if (!$indexExists('employees', 'idx_employee_schedule_template')) {
        $pdo->exec('ALTER TABLE employees ADD INDEX idx_employee_schedule_template (schedule_template_id)');
    }
    if (!$constraintExists('employees', 'fk_employee_schedule_template')) {
        $pdo->exec('ALTER TABLE employees ADD CONSTRAINT fk_employee_schedule_template FOREIGN KEY (schedule_template_id) REFERENCES schedule_templates(id) ON DELETE SET NULL');
    }
};
