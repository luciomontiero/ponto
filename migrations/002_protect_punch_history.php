<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $foreignKeys = $pdo->prepare("SELECT rc.CONSTRAINT_NAME,rc.DELETE_RULE
        FROM information_schema.REFERENTIAL_CONSTRAINTS rc
        JOIN information_schema.KEY_COLUMN_USAGE kcu
          ON kcu.CONSTRAINT_SCHEMA=rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME=rc.CONSTRAINT_NAME AND kcu.TABLE_NAME=rc.TABLE_NAME
        WHERE rc.CONSTRAINT_SCHEMA=DATABASE() AND rc.TABLE_NAME='time_requests'
          AND kcu.COLUMN_NAME='employee_id' AND kcu.REFERENCED_TABLE_NAME='employees'");
    $foreignKeys->execute();
    $requestForeignKeys = $foreignKeys->fetchAll();
    $hasRestrict = false;
    foreach ($requestForeignKeys as $foreignKey) {
        if ($foreignKey['DELETE_RULE'] === 'CASCADE') {
            $name = str_replace('`', '``', (string)$foreignKey['CONSTRAINT_NAME']);
            $pdo->exec("ALTER TABLE time_requests DROP FOREIGN KEY `{$name}`");
        } else {
            $hasRestrict = true;
        }
    }
    if (!$hasRestrict) {
        $pdo->exec('ALTER TABLE time_requests ADD CONSTRAINT fk_requests_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT');
    }
};
