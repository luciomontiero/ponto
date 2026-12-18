<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("ALTER TABLE time_requests MODIFY origem ENUM('link','manual','whatsapp_reply') NOT NULL DEFAULT 'link'");
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_reply_confirmations (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        work_date DATE NOT NULL,
        event_type ENUM('inicio','almoco_saida','almoco_volta','fim') NOT NULL,
        chat_id VARCHAR(100) NOT NULL,
        status ENUM('Aguardando','Confirmado','Cancelado','Expirado','Ja_registrado') NOT NULL DEFAULT 'Aguardando',
        created_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        answered_at DATETIME NULL,
        INDEX idx_whatsapp_reply_chat (chat_id,status,expires_at),
        INDEX idx_whatsapp_reply_employee (employee_id,work_date,event_type,status),
        CONSTRAINT fk_whatsapp_reply_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB");
};
