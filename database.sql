CREATE TABLE admins (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(80) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE employees (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  waha_chat_id VARCHAR(100) NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (active)
) ENGINE=InnoDB;

CREATE TABLE schedules (
  id INT AUTO_INCREMENT PRIMARY KEY,
  employee_id INT NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL COMMENT '1=segunda ... 7=domingo',
  start_time TIME NOT NULL,
  lunch_start TIME NOT NULL,
  lunch_end TIME NOT NULL,
  end_time TIME NOT NULL,
  UNIQUE KEY employee_weekday (employee_id, weekday),
  CONSTRAINT fk_schedules_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE time_requests (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  employee_id INT NOT NULL,
  work_date DATE NOT NULL,
  event_type ENUM('inicio','almoco_saida','almoco_volta','fim') NOT NULL,
  status ENUM('solicitado','ativo') NOT NULL DEFAULT 'solicitado',
  token CHAR(64) NOT NULL UNIQUE,
  requested_at DATETIME NOT NULL,
  confirmed_at DATETIME NULL,
  whatsapp_status VARCHAR(30) NOT NULL DEFAULT 'pendente',
  whatsapp_message_id VARCHAR(160) NULL,
  whatsapp_error VARCHAR(500) NULL,
  UNIQUE KEY employee_day_event (employee_id, work_date, event_type),
  INDEX (work_date, status),
  CONSTRAINT fk_requests_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT
) ENGINE=InnoDB;
