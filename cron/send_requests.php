<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/waha.php';
require_once __DIR__ . '/../includes/hr.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Acesso negado.\n");
}

$storage = dirname(__DIR__) . '/storage';
if (!is_dir($storage) && !mkdir($storage, 0770, true) && !is_dir($storage)) {
    throw new RuntimeException('Não foi possível criar o diretório de logs.');
}
$lock = fopen($storage . '/send_requests.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "Outra execução do cron está ativa.\n");
    exit(0);
}

$log = static function (string $message) use ($storage): void {
    file_put_contents($storage . '/send_requests.log', date('c') . ' ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
};

try {
    $pdo = db();
    $pdo->exec('DELETE FROM employee_portal_codes WHERE expires_at < DATE_SUB(NOW(),INTERVAL 1 DAY)');
    $pdo->exec('DELETE FROM employee_portal_rate_limits WHERE window_started_at < DATE_SUB(NOW(),INTERVAL 2 DAY)');
    $returningEmployees = $pdo->prepare("SELECT id FROM employees WHERE employment_status='Ferias' AND vacation_ends_on<CURDATE()");
    $returningEmployees->execute();
    foreach ($returningEmployees->fetchAll(PDO::FETCH_COLUMN) as $employeeId) {
        $attendanceLock = acquireEmployeeAttendanceLock($pdo, (int)$employeeId, 5);
        try {
            $pdo->beginTransaction();
            $employee = $pdo->prepare("SELECT employment_status,vacation_starts_on,vacation_ends_on FROM employees WHERE id=? FOR UPDATE");
            $employee->execute([(int)$employeeId]);
            $vacation = $employee->fetch();
            if ($vacation && $vacation['employment_status'] === 'Ferias' && $vacation['vacation_ends_on'] < date('Y-m-d')) {
                $pdo->prepare("UPDATE employees SET employment_status='Ativo',active=1,vacation_starts_on=NULL,vacation_ends_on=NULL WHERE id=?")
                    ->execute([(int)$employeeId]);
                recordEmployeeHrEvent(
                    $pdo,
                    (int)$employeeId,
                    'Retorno',
                    date('Y-m-d'),
                    'Retorno automático de férias.',
                    ['employment_status' => 'Ferias', 'vacation_ends_on' => $vacation['vacation_ends_on']],
                    ['employment_status' => 'Ativo']
                );
                auditLog('retorno_automatico_de_ferias', 'Funcionário ID ' . (int)$employeeId);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        } finally {
            releaseEmployeeAttendanceLock($pdo, $attendanceLock);
        }
    }
    $today = date('Y-m-d');
    $weekday = (int)date('N');
    $holiday = $pdo->prepare('SELECT name FROM company_holidays WHERE holiday_date=? AND active=1 LIMIT 1');
    $holiday->execute([$today]);
    $holidayName = $holiday->fetchColumn();
    $schedules = $pdo->prepare("SELECT e.id,e.name,s.start_time,s.lunch_start,s.lunch_end,s.end_time FROM employees e JOIN schedule_template_days s ON s.template_id=e.schedule_template_id WHERE e.active=1 AND e.employment_status='Ativo' AND s.weekday=?");
    $schedules->execute([$weekday]);
    $slots = ['inicio' => 'start_time', 'almoco_saida' => 'lunch_start', 'almoco_volta' => 'lunch_end', 'fim' => 'end_time'];
    $create = $pdo->prepare("INSERT INTO time_requests(employee_id,work_date,event_type,status,token,requested_at,horario_previsto) VALUES(?,?,?,'Solicitado',NULL,NOW(),?)");
    foreach ($schedules as $employee) {
        if ($holidayName !== false) continue;
        try {
            $attendanceLock = acquireEmployeeAttendanceLock($pdo, (int)$employee['id'], 5);
        } catch (RuntimeException $error) {
            $log('Agendamentos não gerados para funcionário ' . (int)$employee['id'] . ': ' . $error->getMessage());
            continue;
        }
        try {
            $activeCheck = $pdo->prepare('SELECT active FROM employees WHERE id=?');
            $activeCheck->execute([(int)$employee['id']]);
            if ((int)$activeCheck->fetchColumn() !== 1) continue;
            if (employeeHasApprovedLeave($pdo, (int)$employee['id'], $today)) continue;
            foreach ($slots as $type => $column) {
                $scheduledAt = $today . ' ' . $employee[$column];
                if ($scheduledAt > date('Y-m-d H:i:s')) continue;
                try {
                    $create->execute([$employee['id'], $today, $type, $scheduledAt]);
                } catch (PDOException $error) {
                    if ($error->getCode() !== '23000') throw $error;
                }
            }
        } finally {
            releaseEmployeeAttendanceLock($pdo, $attendanceLock);
        }
    }

    $expired = $pdo->prepare("SELECT id,employee_id,event_type,token_expira FROM time_requests WHERE status='Solicitado' AND registrado_em IS NULL AND token IS NOT NULL AND token_expira<=NOW()");
    $expired->execute();
    $expire = $pdo->prepare("UPDATE time_requests SET status='Expirado',token=NULL WHERE id=? AND status='Solicitado' AND registrado_em IS NULL");
    foreach ($expired as $request) {
        $expire->execute([$request['id']]);
        if ($expire->rowCount()) $log('Solicitação ' . $request['id'] . ' expirada; funcionário ' . $request['employee_id'] . ', etapa ' . $request['event_type'] . '.');
    }

    $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Expirado' WHERE status='Aguardando' AND expires_at<=NOW()")->execute();
    $expiredReplies = $pdo->prepare("
        UPDATE time_requests r
        JOIN (
            SELECT employee_id,work_date,event_type,MAX(id) AS confirmation_id
            FROM whatsapp_reply_confirmations
            GROUP BY employee_id,work_date,event_type
        ) latest
          ON latest.employee_id=r.employee_id AND latest.work_date=r.work_date AND latest.event_type=r.event_type
        JOIN whatsapp_reply_confirmations c ON c.id=latest.confirmation_id AND c.status='Expirado'
        SET r.status='Expirado',r.token=NULL
        WHERE r.status='Solicitado' AND r.registrado_em IS NULL AND r.enviado_em IS NOT NULL
    ");
    $expiredReplies->execute();
    if ($expiredReplies->rowCount()) $log('Solicitações sem resposta expiradas: ' . $expiredReplies->rowCount() . '.');

    $session = wahaSessionStatus();
    if (!$session['ok'] || $session['status'] !== 'WORKING') {
        $reason = $session['error'] ?? 'sessão WAHA status=' . $session['status'];
        $log('WAHA indisponível; solicitações preservadas na fila: ' . $reason);
        fwrite(STDOUT, "WAHA indisponível; solicitações mantidas na fila.\n");
        exit(0);
    }

    $queue = $pdo->query("SELECT r.id FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE e.active=1 AND r.status='Solicitado' AND r.horario_previsto<=NOW() AND r.enviado_em IS NULL AND r.tentativas_envio<3 ORDER BY r.horario_previsto,r.id")->fetchAll(PDO::FETCH_COLUMN);
    $total = count($queue);
    $sent = 0;
    foreach ($queue as $index => $id) {
        $result = sendRequestToWaha((int)$id);
        if ($result['ok']) {
            $sent++;
        } else {
            $log('Falha ao enviar solicitação ' . $id . ': ' . $result['error']);
        }
        if ($index < $total - 1) sleep(random_int(3, 8));
    }
    fwrite(STDOUT, "Verificação concluída. Enviadas: {$sent}; na fila: {$total}.\n");
} catch (Throwable $error) {
    $log('Erro no cron: ' . $error->getMessage());
    fwrite(STDERR, 'Falha no cron: ' . $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
