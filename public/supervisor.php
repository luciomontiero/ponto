<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/waha.php';
require_once __DIR__ . '/../includes/hr.php';
requireRole('supervisor');

$pdo = db();
$admin = currentAdmin();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'schedule') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            assertEmployeeAccess($pdo, $employeeId, $admin);
            $days = $_POST['weekdays'] ?? [];
            $times = [trim((string)($_POST['start_time'] ?? '')), trim((string)($_POST['lunch_start'] ?? '')), trim((string)($_POST['lunch_end'] ?? '')), trim((string)($_POST['end_time'] ?? ''))];
            if (!is_array($days) || !$days) throw new RuntimeException('Selecione pelo menos um dia.');
            foreach ($times as $time) if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) throw new RuntimeException('Horários inválidos.');
            if ($times[0] >= $times[1] || $times[1] >= $times[2] || $times[2] >= $times[3]) throw new RuntimeException('A ordem deve ser início, saída para almoço, volta do almoço e fim.');
            $lockName = acquireEmployeeAttendanceLock($pdo, $employeeId);
            try {
                $pdo->beginTransaction();
                $active = $pdo->prepare('SELECT id FROM employees WHERE id=? AND supervisor_id=? AND active=1 FOR UPDATE');
                $active->execute([$employeeId, (int)$admin['id']]);
                if (!$active->fetchColumn()) throw new RuntimeException('Não é possível cadastrar escala para funcionário afastado ou desativado.');
                $upsert = $pdo->prepare('INSERT INTO schedules(employee_id,weekday,start_time,lunch_start,lunch_end,end_time) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE start_time=VALUES(start_time),lunch_start=VALUES(lunch_start),lunch_end=VALUES(lunch_end),end_time=VALUES(end_time)');
                foreach ($days as $day) {
                    $day = (int)$day;
                    if ($day >= 1 && $day <= 7) $upsert->execute([$employeeId, $day, ...$times]);
                }
                auditLog('escala_atualizada_supervisor', 'Funcionário ID ' . $employeeId);
                $pdo->commit();
                flash('Escala salva.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            } finally {
                releaseEmployeeAttendanceLock($pdo, $lockName);
            }
        } elseif ($action === 'manual_request') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $type = (string)($_POST['event_type'] ?? '');
            assertEmployeeAccess($pdo, $employeeId, $admin);
            if (!in_array($type, ['inicio','almoco_saida','almoco_volta','fim'], true)) throw new RuntimeException('Selecione uma etapa válida.');
            $workDate = date('Y-m-d');
            $lockName = acquireEmployeeAttendanceLock($pdo, $employeeId);
            try {
                $pdo->beginTransaction();
                $active = $pdo->prepare('SELECT id FROM employees WHERE id=? AND supervisor_id=? AND active=1 FOR UPDATE');
                $active->execute([$employeeId, (int)$admin['id']]);
                if (!$active->fetchColumn()) throw new RuntimeException('Funcionário afastado ou desativado não recebe solicitações.');
                if (employeeHasApprovedLeave($pdo, $employeeId, $workDate)) throw new RuntimeException('Este funcionário está em férias ou afastamento aprovado hoje.');
                $existing = $pdo->prepare('SELECT id,status,registrado_em FROM time_requests WHERE employee_id=? AND work_date=? AND event_type=? FOR UPDATE');
                $existing->execute([$employeeId, $workDate, $type]);
                $row = $existing->fetch();
                if ($row && ($row['status'] === 'Ativo' || $row['registrado_em'] !== null)) throw new RuntimeException('Esta marcação já foi registrada hoje.');
                $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND work_date=? AND event_type=? AND status='Aguardando'")
                    ->execute([$employeeId, $workDate, $type]);
                if ($row) {
                    $requestId = (int)$row['id'];
                    $pdo->prepare("UPDATE time_requests SET status='Solicitado',token=NULL,token_expira=NULL,enviado_em=NULL,tentativas_envio=0,erro_envio=NULL,whatsapp_status='pendente',whatsapp_error=NULL,location_latitude=NULL,location_longitude=NULL,location_received_at=NULL,requested_at=NOW(),horario_previsto=NOW() WHERE id=? AND registrado_em IS NULL")
                        ->execute([$requestId]);
                } else {
                    $insert = $pdo->prepare("INSERT INTO time_requests(employee_id,work_date,event_type,status,requested_at,horario_previsto) VALUES(?,?,?,'Solicitado',NOW(),NOW())");
                    $insert->execute([$employeeId, $workDate, $type]);
                    $requestId = (int)$pdo->lastInsertId();
                }
                auditLog('solicitacao_manual_criada_supervisor', 'Solicitação ID ' . $requestId);
                $pdo->commit();
                flash('Solicitação adicionada à fila de envio.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            } finally {
                releaseEmployeeAttendanceLock($pdo, $lockName);
            }
        } elseif ($action === 'test_whatsapp') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $type = (string)($_POST['event_type'] ?? '');
            assertEmployeeAccess($pdo, $employeeId, $admin);
            if (!in_array($type, ['inicio','almoco_saida','almoco_volta','fim'], true)) throw new RuntimeException('Selecione uma etapa válida.');
            $result = sendWhatsappPointConfirmation($employeeId, $type);
            if (!$result['ok']) throw new RuntimeException($result['error']);
            flash('Pedido enviado. O funcionário precisa compartilhar a localização atual pelo WhatsApp e responder 1 para registrar.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    header('Location: supervisor.php');
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$employeesStmt = $pdo->prepare('SELECT e.id,e.name,e.phone,e.active,e.employment_status,COUNT(s.id) AS schedule_count FROM employees e LEFT JOIN schedules s ON s.employee_id=e.id WHERE e.supervisor_id=? GROUP BY e.id ORDER BY e.name');
$employeesStmt->execute([(int)$admin['id']]);
$employees = $employeesStmt->fetchAll();
$activeEmployees = array_values(array_filter($employees, static fn(array $employee): bool => (int)$employee['active'] === 1));
$scheduleStmt = $pdo->prepare('SELECT s.id,s.weekday,s.start_time,s.lunch_start,s.lunch_end,s.end_time,e.name,e.active FROM schedules s JOIN employees e ON e.id=s.employee_id WHERE e.supervisor_id=? ORDER BY e.name,s.weekday');
$scheduleStmt->execute([(int)$admin['id']]);
$schedules = $scheduleStmt->fetchAll();
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Painel do supervisor · Ponto Jornada</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
    <script defer src="app.js"></script>
</head>
<body>
<header class="topbar">
    <a class="brand" href="supervisor.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>PAINEL DO SUPERVISOR</small></span></a>
    <nav>
        <a href="appointments.php">Agendamentos</a>
        <a href="timesheets.php">Jornada</a>
        <a href="report.php">Relatórios</a>
        <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form>
    </nav>
</header>
<main class="container">
    <section class="welcome">
        <div>
            <p class="eyebrow">ACESSO RESTRITO À EQUIPE</p>
            <h1>Olá, <?=e($admin['username'])?></h1>
            <p class="muted">Você pode consultar e gerenciar escalas e solicitações somente dos funcionários associados à sua conta.</p>
        </div>
    </section>
    <?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
    <section class="stats">
        <article class="stat"><span>Subordinados</span><strong><?=count($employees)?></strong><small>associados a você</small></article>
        <article class="stat"><span>Horários recorrentes</span><strong><?=count($schedules)?></strong><small>na sua equipe</small></article>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">EQUIPE</p><h2>Funcionários subordinados</h2></div></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Funcionário</th><th>WhatsApp</th><th>Escala</th><th>Status</th></tr></thead>
                <tbody>
                <?php if (!$employees): ?><tr><td colspan="4" class="empty">Nenhum funcionário associado. Solicite ao RH que faça a associação.</td></tr><?php endif; ?>
                <?php foreach ($employees as $employee): ?>
                    <tr><td><?=e($employee['name'])?></td><td><?=e($employee['phone'])?></td><td><?=(int)$employee['schedule_count']?> horários</td><td><?php $statusClass = match ($employee['employment_status']) {'Ativo' => 'green', 'Afastado' => 'amber', default => 'gray'}; ?><span class="badge <?=$statusClass?>"><?=e($employee['employment_status'])?></span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">ESCALA</p><h2>Configurar horários recorrentes</h2></div></div>
        <form method="post" class="schedule-form">
            <input type="hidden" name="csrf" value="<?=e(csrfToken())?>">
            <input type="hidden" name="action" value="schedule">
            <label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($activeEmployees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label>
            <fieldset><legend>Dias da semana</legend><div class="day-options"><?php for ($i = 1; $i <= 7; $i++): ?><label><input type="checkbox" name="weekdays[]" value="<?=$i?>"> <?=e(substr(weekdayLabel($i), 0, 3))?></label><?php endfor; ?></div></fieldset>
            <div class="time-fields">
                <label>Início<input type="time" name="start_time" required></label>
                <label>Saída almoço<input type="time" name="lunch_start" required></label>
                <label>Volta almoço<input type="time" name="lunch_end" required></label>
                <label>Fim<input type="time" name="end_time" required></label>
            </div>
            <button class="button primary">Salvar escala</button>
        </form>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">SOLICITAÇÃO AVULSA</p><h2>Adicionar pedido à fila</h2><p class="muted">O funcionário precisa compartilhar a localização atual e responder 1 para registrar o ponto.</p></div></div>
        <form method="post" class="form-grid">
            <input type="hidden" name="csrf" value="<?=e(csrfToken())?>">
            <input type="hidden" name="action" value="manual_request">
            <label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($activeEmployees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label>
            <label>Etapa<select name="event_type" required><option value="inicio">Início da jornada</option><option value="almoco_saida">Saída para almoço</option><option value="almoco_volta">Volta do almoço</option><option value="fim">Fim da jornada</option></select></label>
            <button class="button secondary align-end">Criar solicitação</button>
        </form>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">PEDIDO IMEDIATO</p><h2>Enviar confirmação pelo WhatsApp</h2></div></div>
        <form method="post" class="form-grid" data-confirm="O funcionário precisará compartilhar a localização e responder 1 para registrar oficialmente o ponto.">
            <input type="hidden" name="csrf" value="<?=e(csrfToken())?>">
            <input type="hidden" name="action" value="test_whatsapp">
            <label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($activeEmployees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label>
            <label>Etapa<select name="event_type" required><option value="inicio">Início da jornada</option><option value="almoco_saida">Saída para almoço</option><option value="almoco_volta">Volta do almoço</option><option value="fim">Fim da jornada</option></select></label>
            <button class="button primary align-end">Enviar pedido</button>
        </form>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">HORÁRIOS DA EQUIPE</p><h2>Escalas atuais</h2><a href="appointments.php">Ver e cancelar escalas/solicitações</a></div></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Funcionário</th><th>Dia</th><th>Início</th><th>Saída almoço</th><th>Volta almoço</th><th>Fim</th></tr></thead>
                <tbody>
                <?php if (!$schedules): ?><tr><td colspan="6" class="empty">Nenhuma escala cadastrada.</td></tr><?php endif; ?>
                <?php foreach ($schedules as $schedule): ?>
                    <tr><td><?=e($schedule['name'])?></td><td><?=e(weekdayLabel((int)$schedule['weekday']))?></td><td><?=e(substr((string)$schedule['start_time'], 0, 5))?></td><td><?=e(substr((string)$schedule['lunch_start'], 0, 5))?></td><td><?=e(substr((string)$schedule['lunch_end'], 0, 5))?></td><td><?=e(substr((string)$schedule['end_time'], 0, 5))?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>
