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
    $addColumn = static function (string $name, string $definition) use ($pdo, $columnExists): void {
        if (!$columnExists('time_requests', $name)) $pdo->exec("ALTER TABLE time_requests ADD COLUMN `$name` $definition");
    };

    $addColumn('token_expira', 'DATETIME NULL');
    $addColumn('enviado_em', 'DATETIME NULL');
    $addColumn('tentativas_envio', 'INT NOT NULL DEFAULT 0');
    $addColumn('erro_envio', 'VARCHAR(255) NULL');
    $addColumn('registrado_em', 'DATETIME NULL');
    $addColumn('ip', 'VARCHAR(45) NULL');
    $addColumn('user_agent', 'VARCHAR(255) NULL');
    $addColumn('protocolo', 'INT NULL');
    $addColumn('hash_registro', 'CHAR(64) NULL');
    $addColumn('origem', "ENUM('link','manual') NOT NULL DEFAULT 'link'");
    $addColumn('horario_previsto', 'DATETIME NULL');

    $pdo->exec("ALTER TABLE time_requests MODIFY token CHAR(64) NULL, MODIFY status ENUM('Solicitado','Ativo','Expirado') NOT NULL DEFAULT 'Solicitado'");
    $pdo->exec("UPDATE time_requests SET registrado_em=COALESCE(confirmed_at,requested_at) WHERE status='Ativo' AND registrado_em IS NULL");
    $pdo->exec("UPDATE time_requests SET enviado_em=COALESCE(confirmed_at,requested_at) WHERE whatsapp_status='enviado' AND enviado_em IS NULL");
    $pdo->exec("UPDATE time_requests SET token_expira=DATE_ADD(requested_at, INTERVAL 15 MINUTE) WHERE token IS NOT NULL AND token_expira IS NULL");
    $pdo->exec("UPDATE time_requests SET horario_previsto=requested_at WHERE horario_previsto IS NULL");

    if (!$indexExists('time_requests', 'uq_time_requests_protocolo')) {
        $pdo->exec('ALTER TABLE time_requests ADD UNIQUE INDEX uq_time_requests_protocolo (protocolo)');
    }
    if (!$indexExists('time_requests', 'idx_time_requests_queue')) {
        $pdo->exec('ALTER TABLE time_requests ADD INDEX idx_time_requests_queue (status,horario_previsto,enviado_em,tentativas_envio)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS protocolo_sequence (id TINYINT PRIMARY KEY, proximo INT NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT IGNORE INTO protocolo_sequence(id,proximo) VALUES(1,1)");
    $pdo->exec("UPDATE protocolo_sequence SET proximo=GREATEST(proximo,(SELECT COALESCE(MAX(protocolo),0)+1 FROM time_requests)) WHERE id=1");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ajustes_ponto (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        marcacao_id BIGINT NOT NULL,
        usuario_id INT NOT NULL,
        justificativa VARCHAR(1000) NOT NULL,
        valor_anterior TEXT NULL,
        valor_novo TEXT NOT NULL,
        criado_em DATETIME NOT NULL,
        INDEX idx_ajustes_marcacao (marcacao_id),
        CONSTRAINT fk_ajustes_marcacao FOREIGN KEY (marcacao_id) REFERENCES time_requests(id),
        CONSTRAINT fk_ajustes_usuario FOREIGN KEY (usuario_id) REFERENCES admins(id)
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        usuario_id INT NULL,
        acao VARCHAR(100) NOT NULL,
        detalhes TEXT NULL,
        ip VARCHAR(45) NULL,
        criado_em DATETIME NOT NULL,
        INDEX idx_audit_criado (criado_em),
        CONSTRAINT fk_audit_usuario FOREIGN KEY (usuario_id) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        ip VARCHAR(45) PRIMARY KEY,
        tentativas INT NOT NULL DEFAULT 0,
        inicio DATETIME NOT NULL,
        bloqueado_ate DATETIME NULL
    ) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS token_pin_attempts (
        token_hash CHAR(64) PRIMARY KEY,
        tentativas INT NOT NULL DEFAULT 0,
        atualizado_em DATETIME NOT NULL
    ) ENGINE=InnoDB");
    if (!$columnExists('employees', 'pin_hash')) $pdo->exec('ALTER TABLE employees ADD COLUMN pin_hash VARCHAR(255) NULL');
    if (!$columnExists('admins', 'phone')) $pdo->exec('ALTER TABLE admins ADD COLUMN phone VARCHAR(30) NULL');

    $rows = $pdo->query("SELECT id,employee_id,event_type,COALESCE(registrado_em,confirmed_at,requested_at) AS registrado_em FROM time_requests WHERE status='Ativo' ORDER BY id")->fetchAll();
    $hashUpdate = $pdo->prepare('UPDATE time_requests SET protocolo=?,hash_registro=?,registrado_em=? WHERE id=?');
    $previous = '';
    $protocol = 1;
    foreach ($rows as $row) {
        $registered = (string)$row['registrado_em'];
        $hash = hash('sha256', $row['employee_id'] . $row['event_type'] . $registered . $protocol . $previous);
        $hashUpdate->execute([$protocol, $hash, $registered, $row['id']]);
        $previous = $hash;
        $protocol++;
    }
};
