<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    };
    $addColumn = static function (string $column, string $definition) use ($pdo, $columnExists): void {
        if (!$columnExists('employees', $column)) {
            $pdo->exec("ALTER TABLE employees ADD COLUMN `$column` $definition");
        }
    };
    $indexExists = static function (string $name) use ($pdo): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');
        $stmt->execute(['employees', $name]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $columns = [
        'social_name' => 'VARCHAR(160) NULL',
        'birth_date' => 'DATE NULL',
        'sex' => 'VARCHAR(40) NULL',
        'race_color' => 'VARCHAR(40) NULL',
        'marital_status' => 'VARCHAR(40) NULL',
        'education_level' => 'VARCHAR(80) NULL',
        'birth_city' => 'VARCHAR(120) NULL',
        'birth_state' => 'CHAR(2) NULL',
        'nationality' => 'VARCHAR(100) NULL',
        'country_of_origin' => 'VARCHAR(100) NULL',
        'arrival_date' => 'DATE NULL',
        'visa_type' => 'VARCHAR(100) NULL',
        'mother_name' => 'VARCHAR(160) NULL',
        'father_name' => 'VARCHAR(160) NULL',
        'email' => 'VARCHAR(190) NULL',
        'address_zip' => 'VARCHAR(12) NULL',
        'address_street' => 'VARCHAR(160) NULL',
        'address_number' => 'VARCHAR(20) NULL',
        'address_complement' => 'VARCHAR(100) NULL',
        'address_district' => 'VARCHAR(100) NULL',
        'address_city' => 'VARCHAR(120) NULL',
        'address_state' => 'CHAR(2) NULL',
        'cpf' => 'CHAR(11) NULL',
        'pis_pasep_nit' => 'VARCHAR(30) NULL',
        'ctps_number' => 'VARCHAR(30) NULL',
        'ctps_series' => 'VARCHAR(30) NULL',
        'identity_number' => 'VARCHAR(40) NULL',
        'identity_issuer' => 'VARCHAR(60) NULL',
        'identity_state' => 'CHAR(2) NULL',
        'identity_issue_date' => 'DATE NULL',
        'voter_title' => 'VARCHAR(30) NULL',
        'voter_zone' => 'VARCHAR(10) NULL',
        'voter_section' => 'VARCHAR(10) NULL',
        'reservist_number' => 'VARCHAR(40) NULL',
        'cnh_number' => 'VARCHAR(40) NULL',
        'cnh_category' => 'VARCHAR(20) NULL',
        'cnh_expiry' => 'DATE NULL',
        'requires_cnh' => 'TINYINT(1) NULL',
        'bank_name' => 'VARCHAR(100) NULL',
        'bank_branch' => 'VARCHAR(30) NULL',
        'bank_account' => 'VARCHAR(40) NULL',
        'bank_account_type' => 'VARCHAR(20) NULL',
        'pix_key' => 'VARCHAR(120) NULL',
        'vt_uses' => 'TINYINT(1) NULL',
        'vt_lines' => 'TEXT NULL',
        'vt_daily_fare' => 'DECIMAL(10,2) NULL',
        'other_benefits' => 'TEXT NULL',
        'job_title' => 'VARCHAR(120) NULL',
        'cbo' => 'VARCHAR(10) NULL',
        'department' => 'VARCHAR(100) NULL',
        'hire_date' => 'DATE NULL',
        'base_salary' => 'DECIMAL(12,2) NULL',
        'pay_frequency' => 'VARCHAR(40) NULL',
        'work_schedule' => 'TEXT NULL',
        'contract_type' => 'VARCHAR(60) NULL',
        'contract_end_date' => 'DATE NULL',
        'aso_fit_status' => 'VARCHAR(40) NULL',
        'aso_date' => 'DATE NULL',
        'emergency_contact_name' => 'VARCHAR(160) NULL',
        'emergency_contact_phone' => 'VARCHAR(30) NULL',
    ];
    foreach ($columns as $name => $definition) {
        $addColumn($name, $definition);
    }
    if (!$indexExists('uq_employees_cpf')) {
        $pdo->exec('ALTER TABLE employees ADD UNIQUE INDEX uq_employees_cpf (cpf)');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_dependents (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        name VARCHAR(160) NOT NULL,
        birth_date DATE NOT NULL,
        relationship VARCHAR(40) NOT NULL,
        cpf CHAR(11) NOT NULL,
        INDEX idx_employee_dependents_employee (employee_id),
        CONSTRAINT fk_employee_dependents_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_documents (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        document_type VARCHAR(40) NOT NULL,
        storage_key CHAR(64) NOT NULL UNIQUE,
        content_type VARCHAR(80) NOT NULL,
        file_size INT UNSIGNED NOT NULL,
        uploaded_by INT NULL,
        uploaded_at DATETIME NOT NULL,
        INDEX idx_employee_documents_employee (employee_id,document_type),
        CONSTRAINT fk_employee_documents_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
        CONSTRAINT fk_employee_documents_admin FOREIGN KEY (uploaded_by) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
};
