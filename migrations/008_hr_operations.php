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
    if (!$columnExists('employee_documents', 'issued_on')) {
        $pdo->exec('ALTER TABLE employee_documents ADD COLUMN issued_on DATE NULL');
    }
    if (!$columnExists('employee_documents', 'expires_on')) {
        $pdo->exec('ALTER TABLE employee_documents ADD COLUMN expires_on DATE NULL');
    }
    if (!$columnExists('employees', 'department_id')) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN department_id INT NULL');
    }
    if (!$columnExists('employees', 'position_id')) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN position_id INT NULL');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS hr_departments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL UNIQUE,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hr_positions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        cbo VARCHAR(10) NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        UNIQUE KEY uq_hr_position_name_cbo (name,cbo)
    ) ENGINE=InnoDB");
    $pdo->exec("INSERT IGNORE INTO hr_departments(name,created_at)
        SELECT DISTINCT TRIM(department),NOW() FROM employees WHERE department IS NOT NULL AND TRIM(department)<>''");
    $pdo->exec("INSERT IGNORE INTO hr_positions(name,cbo)
        SELECT DISTINCT TRIM(job_title),NULLIF(TRIM(cbo),'') FROM employees WHERE job_title IS NOT NULL AND TRIM(job_title)<>''");
    $pdo->exec("UPDATE employees e JOIN hr_departments d ON d.name=TRIM(e.department) SET e.department_id=d.id WHERE e.department_id IS NULL");
    $pdo->exec("UPDATE employees e JOIN hr_positions p ON p.name=TRIM(e.job_title) AND (p.cbo <=> NULLIF(TRIM(e.cbo),'')) SET e.position_id=p.id WHERE e.position_id IS NULL");
    if (!$indexExists('employees', 'idx_employee_department')) {
        $pdo->exec('ALTER TABLE employees ADD INDEX idx_employee_department (department_id)');
    }
    if (!$indexExists('employees', 'idx_employee_position')) {
        $pdo->exec('ALTER TABLE employees ADD INDEX idx_employee_position (position_id)');
    }
    if (!$constraintExists('employees', 'fk_employee_department')) {
        $pdo->exec('ALTER TABLE employees ADD CONSTRAINT fk_employee_department FOREIGN KEY (department_id) REFERENCES hr_departments(id) ON DELETE SET NULL');
    }
    if (!$constraintExists('employees', 'fk_employee_position')) {
        $pdo->exec('ALTER TABLE employees ADD CONSTRAINT fk_employee_position FOREIGN KEY (position_id) REFERENCES hr_positions(id) ON DELETE SET NULL');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_hr_events (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        event_type ENUM('Admissao','Alteracao_contratual','Promocao','Mudanca_departamento','Afastamento','Retorno','Desligamento','Recontratacao','Outro') NOT NULL,
        effective_on DATE NOT NULL,
        summary VARCHAR(500) NOT NULL,
        before_data JSON NULL,
        after_data JSON NULL,
        created_by INT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_employee_hr_events_date (employee_id,effective_on,id),
        CONSTRAINT fk_hr_event_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
        CONSTRAINT fk_hr_event_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_leave_requests (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        leave_type ENUM('Ferias','Medica','Familiar','Licenca','Outro') NOT NULL,
        starts_on DATE NOT NULL,
        ends_on DATE NOT NULL,
        reason VARCHAR(1000) NULL,
        status ENUM('Solicitada','Aprovada','Rejeitada','Cancelada') NOT NULL DEFAULT 'Solicitada',
        decision_note VARCHAR(1000) NULL,
        decided_by INT NULL,
        decided_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        INDEX idx_employee_leave_dates (employee_id,status,starts_on,ends_on),
        INDEX idx_leave_review (status,starts_on),
        CONSTRAINT fk_employee_leave_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
        CONSTRAINT fk_employee_leave_admin FOREIGN KEY (decided_by) REFERENCES admins(id) ON DELETE SET NULL,
        CHECK (ends_on >= starts_on)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_leave_documents (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        leave_request_id BIGINT NOT NULL,
        storage_key CHAR(64) NOT NULL UNIQUE,
        content_type VARCHAR(80) NOT NULL,
        file_size INT UNSIGNED NOT NULL,
        uploaded_at DATETIME NOT NULL,
        INDEX idx_leave_document_request (leave_request_id),
        CONSTRAINT fk_leave_document_request FOREIGN KEY (leave_request_id) REFERENCES employee_leave_requests(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS timesheet_closures (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        worked_minutes INT UNSIGNED NOT NULL DEFAULT 0,
        scheduled_minutes INT UNSIGNED NOT NULL DEFAULT 0,
        overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
        undertime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
        missing_punch_days INT UNSIGNED NOT NULL DEFAULT 0,
        status ENUM('Em_revisao','Aprovado','Reaberto') NOT NULL DEFAULT 'Em_revisao',
        notes VARCHAR(1000) NULL,
        approved_by INT NULL,
        approved_at DATETIME NULL,
        created_by INT NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_timesheet_employee_period (employee_id,period_start,period_end),
        INDEX idx_timesheet_period (period_start,period_end,status),
        CONSTRAINT fk_timesheet_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
        CONSTRAINT fk_timesheet_approver FOREIGN KEY (approved_by) REFERENCES admins(id) ON DELETE SET NULL,
        CONSTRAINT fk_timesheet_creator FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL,
        CHECK (period_end >= period_start)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS company_holidays (
        id INT AUTO_INCREMENT PRIMARY KEY,
        holiday_date DATE NOT NULL UNIQUE,
        name VARCHAR(120) NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at DATETIME NOT NULL,
        CONSTRAINT fk_company_holiday_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payroll_periods (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        payment_date DATE NULL,
        status ENUM('Rascunho','Revisao','Aprovada','Paga','Cancelada') NOT NULL DEFAULT 'Rascunho',
        notes VARCHAR(1000) NULL,
        created_by INT NULL,
        approved_by INT NULL,
        approved_at DATETIME NULL,
        paid_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_payroll_period (period_start,period_end),
        INDEX idx_payroll_status_date (status,payment_date),
        CONSTRAINT fk_payroll_creator FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL,
        CONSTRAINT fk_payroll_approver FOREIGN KEY (approved_by) REFERENCES admins(id) ON DELETE SET NULL,
        CHECK (period_end >= period_start)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payroll_entries (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        payroll_period_id BIGINT NOT NULL,
        employee_id INT NOT NULL,
        employee_name VARCHAR(160) NOT NULL,
        cpf CHAR(11) NULL,
        base_salary DECIMAL(12,2) NOT NULL DEFAULT 0,
        gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        deduction_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        net_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_payroll_employee (payroll_period_id,employee_id),
        CONSTRAINT fk_payroll_entry_period FOREIGN KEY (payroll_period_id) REFERENCES payroll_periods(id) ON DELETE RESTRICT,
        CONSTRAINT fk_payroll_entry_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payroll_items (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        payroll_entry_id BIGINT NOT NULL,
        item_type ENUM('Provento','Desconto') NOT NULL,
        code VARCHAR(40) NULL,
        description VARCHAR(160) NOT NULL,
        quantity DECIMAL(10,2) NULL,
        amount DECIMAL(12,2) NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_payroll_item_entry (payroll_entry_id,id),
        CONSTRAINT fk_payroll_item_entry FOREIGN KEY (payroll_entry_id) REFERENCES payroll_entries(id) ON DELETE RESTRICT,
        CHECK (amount >= 0)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_portal_codes (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        consumed_at DATETIME NULL,
        request_ip VARCHAR(45) NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_portal_employee_created (employee_id,created_at),
        INDEX idx_portal_code_expiry (expires_at,consumed_at),
        CONSTRAINT fk_portal_code_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_portal_rate_limits (
        rate_key CHAR(64) PRIMARY KEY,
        window_started_at DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        blocked_until DATETIME NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_profile_change_requests (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        field_name VARCHAR(60) NOT NULL,
        proposed_value TEXT NULL,
        status ENUM('Pendente','Aprovada','Rejeitada') NOT NULL DEFAULT 'Pendente',
        reviewed_by INT NULL,
        reviewed_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_profile_change_status (status,created_at),
        CONSTRAINT fk_profile_change_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT,
        CONSTRAINT fk_profile_change_admin FOREIGN KEY (reviewed_by) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
};
