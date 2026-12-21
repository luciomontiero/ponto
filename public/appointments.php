<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$pdo = db();
$admin = currentAdmin();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'cancel_request') {
            $requestId = (int)($_POST['request_id'] ?? 0);
            $find = $pdo->prepare('SELECT r.id,r.employee_id,r.work_date,r.event_type,r.status,r.registrado_em,e.supervisor_id FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.id=?');
            $find->execute([$requestId]);
            $request = $find->fetch();
            if (!$request || ($admin['role'] === 'supervisor' && (int)$request['supervisor_id'] !== (int)$admin['id'])) {
                throw new RuntimeException('Solicitação não encontrada ou sem acesso.');
            }
            if ($request['registrado_em'] !== null || $request['status'] === 'Ativo') {
                throw new RuntimeException('Marcações registradas não podem ser canceladas; use o fluxo de ajuste auditável.');
            }
            if (!in_array($request['status'], ['Solicitado','Expirado'], true)) {
                throw new RuntimeException('Esta solicitação já foi cancelada ou não pode ser cancelada.');
            }
            $pdo->beginTransaction();
            $update = $pdo->prepare("UPDATE time_requests SET status='Cancelado',token=NULL,token_expira=NULL WHERE id=? AND registrado_em IS NULL AND status IN ('Solicitado','Expirado')");
            $update->execute([$requestId]);
            if ($update->rowCount() !== 1) throw new RuntimeException('A solicitação mudou; atualize a página e tente novamente.');
            $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND work_date=? AND event_type=? AND status='Aguardando'")
                ->execute([$request['employee_id'], $request['work_date'], $request['event_type']]);
            auditLog('solicitacao_cancelada_pelo_painel', 'Solicitação ID ' . $requestId);
            $pdo->commit();
            flash('Solicitação e confirmação pendente canceladas.');
        } elseif ($action === 'cancel_confirmation') {
            $confirmationId = (int)($_POST['confirmation_id'] ?? 0);
            $find = $pdo->prepare('SELECT c.id,c.employee_id,c.work_date,c.event_type,c.status,e.supervisor_id FROM whatsapp_reply_confirmations c JOIN employees e ON e.id=c.employee_id WHERE c.id=?');
            $find->execute([$confirmationId]);
            $confirmation = $find->fetch();
            if (!$confirmation || ($admin['role'] === 'supervisor' && (int)$confirmation['supervisor_id'] !== (int)$admin['id'])) {
                throw new RuntimeException('Confirmação não encontrada ou sem acesso.');
            }
            if ($confirmation['status'] !== 'Aguardando') throw new RuntimeException('Esta confirmação já foi respondida, cancelada ou expirou.');
            $pdo->beginTransaction();
            $update = $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE id=? AND status='Aguardando'");
            $update->execute([$confirmationId]);
            if ($update->rowCount() !== 1) throw new RuntimeException('A confirmação mudou; atualize a página e tente novamente.');
            $pdo->prepare("UPDATE time_requests SET status='Cancelado',token=NULL,token_expira=NULL WHERE employee_id=? AND work_date=? AND event_type=? AND registrado_em IS NULL AND status IN ('Solicitado','Expirado')")
                ->execute([$confirmation['employee_id'], $confirmation['work_date'], $confirmation['event_type']]);
            auditLog('confirmacao_whatsapp_cancelada_pelo_painel', 'Confirmação ID ' . $confirmationId);
            $pdo->commit();
            flash('Confirmação WhatsApp cancelada; nenhum ponto será registrado por ela.');
        } elseif ($action === 'cancel_schedule') {
            if ($admin['role'] !== 'rh') throw new RuntimeException('Somente o RH pode desassociar uma escala.');
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $find = $pdo->prepare('SELECT e.id,e.supervisor_id,e.schedule_template_id FROM employees e WHERE e.id=?');
            $find->execute([$employeeId]);
            $schedule = $find->fetch();
            if (!$schedule || !$schedule['schedule_template_id'] || ($admin['role'] === 'supervisor' && (int)$schedule['supervisor_id'] !== (int)$admin['id'])) {
                throw new RuntimeException('Escala não encontrada ou sem acesso.');
            }
            $pdo->beginTransaction();
            cancelEmployeePendingAttendance($pdo, $employeeId);
            $pdo->prepare('UPDATE employees SET schedule_template_id=NULL WHERE id=?')->execute([$employeeId]);
            auditLog('escala_funcionario_desassociada', 'Funcionário ID ' . $employeeId . '; escala ID ' . $schedule['schedule_template_id'] . '; pedidos pendentes cancelados');
            $pdo->commit();
            flash('Escala desassociada deste funcionário e solicitações pendentes canceladas. O modelo continua disponível para a equipe.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    $query = http_build_query(['from' => $_POST['from'] ?? '', 'to' => $_POST['to'] ?? '', 'status' => $_POST['status_filter'] ?? '']);
    header('Location: appointments.php' . ($query !== '' ? '?' . $query : ''));
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$from = (string)($_GET['from'] ?? date('Y-m-01'));
$to = (string)($_GET['to'] ?? date('Y-m-d'));
$statusFilter = (string)($_GET['status'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
    http_response_code(400);
    exit('Período inválido.');
}
$validStatuses = ['Solicitado','Ativo','Expirado','Cancelado'];
if ($statusFilter !== '' && !in_array($statusFilter, $validStatuses, true)) {
    http_response_code(400);
    exit('Status inválido.');
}
$scope = $admin['role'] === 'supervisor' ? ' AND e.supervisor_id=?' : '';
$scopeArgs = $admin['role'] === 'supervisor' ? [(int)$admin['id']] : [];
$scheduleStmt = $pdo->prepare('SELECT e.id AS employee_id,e.name,e.active,e.employment_status,e.schedule_template_id,t.name AS schedule_name,COUNT(sd.id) AS weekday_count,GROUP_CONCAT(sd.weekday ORDER BY sd.weekday) AS weekdays FROM employees e JOIN schedule_templates t ON t.id=e.schedule_template_id JOIN schedule_template_days sd ON sd.template_id=t.id WHERE 1=1' . $scope . ' GROUP BY e.id,e.name,e.active,e.employment_status,e.schedule_template_id,t.name ORDER BY e.name');
$scheduleStmt->execute($scopeArgs);
$schedules = $scheduleStmt->fetchAll();
$confirmationStmt = $pdo->prepare("SELECT c.id,c.employee_id,c.work_date,c.event_type,c.created_at,c.expires_at,e.name FROM whatsapp_reply_confirmations c JOIN employees e ON e.id=c.employee_id WHERE c.status='Aguardando' AND c.expires_at>NOW()" . $scope . ' ORDER BY c.expires_at,c.id');
$confirmationStmt->execute($scopeArgs);
$confirmations = $confirmationStmt->fetchAll();

$sql = 'SELECT r.id,r.employee_id,r.work_date,r.event_type,r.status,r.horario_previsto,r.enviado_em,r.registrado_em,r.protocolo,e.name,e.active,e.employment_status FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.work_date BETWEEN ? AND ?' . $scope;
$args = [$from, $to, ...$scopeArgs];
if ($statusFilter !== '') {
    $sql .= ' AND r.status=?';
    $args[] = $statusFilter;
}
$sql .= ' ORDER BY r.work_date DESC,r.horario_previsto DESC,r.id DESC';
$requestStmt = $pdo->prepare($sql);
$requestStmt->execute($args);
$requests = $requestStmt->fetchAll();
$panelLink = $admin['role'] === 'supervisor' ? 'supervisor.php' : 'index.php';
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Agendamentos · Ponto Jornada</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
    <script defer src="app.js"></script>
</head>
<body>
<header class="topbar">
    <a class="brand" href="<?=e($panelLink)?>"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>AGENDAMENTOS</small></span></a>
    <nav>
        <a href="<?=e($panelLink)?>">Voltar ao painel</a>
        <?php if ($admin['role'] === 'rh'): ?><a href="schedules.php">Escalas</a><a href="supervisors.php">Supervisores</a><a href="documents.php">Documentos</a><?php endif; ?>
        <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form>
    </nav>
</header>
<main class="container">
    <section class="welcome">
        <div>
            <p class="eyebrow"><?= $admin['role'] === 'supervisor' ? 'AGENDAMENTOS DOS SUBORDINADOS' : 'PAINEL ADMINISTRATIVO' ?></p>
            <h1>Escalas e solicitações</h1>
            <p class="muted">Horários recorrentes, confirmações abertas e pedidos. Marcações registradas não podem ser canceladas.</p>
        </div>
    </section>
    <?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
    <section class="panel">
        <div class="section-head">
            <div><p class="eyebrow">ESCALAS ATRIBUÍDAS</p><h2>Escalas por funcionário</h2><p class="muted">Remover a associação afeta somente o funcionário; o modelo compartilhado permanece cadastrado.</p></div>
            <span class="muted"><?=count($schedules)?> horários</span>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Funcionário</th><th>Modelo de escala</th><th>Dias da semana</th><th>Status do vínculo</th><th></th></tr></thead>
                <tbody>
                <?php if (!$schedules): ?><tr><td colspan="5" class="empty">Nenhuma escala atribuída.</td></tr><?php endif; ?>
                <?php foreach ($schedules as $schedule): ?>
                    <tr>
                        <td><?=e($schedule['name'])?></td>
                        <td><?=e($schedule['schedule_name'])?></td>
                        <td><?php foreach (explode(',', (string)$schedule['weekdays']) as $weekday): ?><span class="schedule-day-chip"><?=e(substr(weekdayLabel((int)$weekday), 0, 3))?></span><?php endforeach; ?></td>
                        <td><?= $schedule['employment_status'] === 'Ativo' ? 'Ativa' : e($schedule['employment_status'] === 'Ferias' ? 'Férias' : $schedule['employment_status']) ?></td>
                        <td><?php if ($admin['role'] === 'rh'): ?><form method="post" data-confirm="Desassociar a escala deste funcionário e cancelar os pedidos pendentes? O modelo continuará disponível para outros funcionários."><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="cancel_schedule"><input type="hidden" name="employee_id" value="<?=(int)$schedule['employee_id']?>"><button class="button small secondary">Desassociar</button></form><?php else: ?>—<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">CONFIRMAÇÕES WHATSAPP</p><h2>Aguardando resposta/localização</h2></div><span class="muted"><?=count($confirmations)?> abertas</span></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Funcionário</th><th>Etapa</th><th>Data do ponto</th><th>Expira em</th><th></th></tr></thead>
                <tbody>
                <?php if (!$confirmations): ?><tr><td colspan="5" class="empty">Nenhuma confirmação aguardando.</td></tr><?php endif; ?>
                <?php foreach ($confirmations as $confirmation): ?>
                    <tr>
                        <td><?=e($confirmation['name'])?></td>
                        <td><?=e(eventLabel($confirmation['event_type']))?></td>
                        <td><?=e(date('d/m/Y', strtotime($confirmation['work_date'])))?></td>
                        <td><?=e(date('d/m H:i', strtotime($confirmation['expires_at'])))?></td>
                        <td><form method="post" data-confirm="Cancelar esta confirmação? O funcionário não poderá registrar este ponto por ela."><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="cancel_confirmation"><input type="hidden" name="confirmation_id" value="<?=(int)$confirmation['id']?>"><button class="button small secondary">Cancelar confirmação</button></form></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">FILA E HISTÓRICO</p><h2>Solicitações de marcação</h2></div></div>
        <form class="report-filter" method="get">
            <label>De<input type="date" name="from" value="<?=e($from)?>" required></label>
            <label>Até<input type="date" name="to" value="<?=e($to)?>" required></label>
            <label>Status<select name="status"><option value="">Todos</option><?php foreach ($validStatuses as $status): ?><option value="<?=e($status)?>" <?=$statusFilter === $status ? 'selected' : ''?>><?=e($status)?></option><?php endforeach; ?></select></label>
            <button class="button secondary">Filtrar</button>
        </form>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Data</th><th>Funcionário</th><th>Etapa</th><th>Horário previsto</th><th>Enviado</th><th>Registrado</th><th>Protocolo</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php if (!$requests): ?><tr><td colspan="9" class="empty">Nenhuma solicitação no período.</td></tr><?php endif; ?>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td><?=e(date('d/m/Y', strtotime($request['work_date'])))?></td>
                        <td><?=e($request['name'])?><?=$request['employment_status'] !== 'Ativo' ? ' (' . e($request['employment_status']) . ')' : ''?></td>
                        <td><?=e(eventLabel($request['event_type']))?></td>
                        <td><?=e($request['horario_previsto'] ? date('d/m H:i', strtotime($request['horario_previsto'])) : '—')?></td>
                        <td><?=e($request['enviado_em'] ? date('d/m H:i', strtotime($request['enviado_em'])) : '—')?></td>
                        <td><?=e($request['registrado_em'] ? date('d/m H:i:s', strtotime($request['registrado_em'])) : '—')?></td>
                        <td><?=e((string)($request['protocolo'] ?? '—'))?></td>
                        <td><span class="badge <?=$request['status'] === 'Ativo' ? 'green' : ($request['status'] === 'Cancelado' ? 'gray' : 'amber')?>"><?=e($request['status'])?></span></td>
                        <td>
                            <?php if (in_array($request['status'], ['Solicitado','Expirado'], true) && $request['registrado_em'] === null): ?>
                                <form method="post" data-confirm="Cancelar esta solicitação e invalidar a confirmação pendente?">
                                    <input type="hidden" name="csrf" value="<?=e(csrfToken())?>">
                                    <input type="hidden" name="action" value="cancel_request">
                                    <input type="hidden" name="request_id" value="<?=(int)$request['id']?>">
                                    <input type="hidden" name="from" value="<?=e($from)?>">
                                    <input type="hidden" name="to" value="<?=e($to)?>">
                                    <input type="hidden" name="status_filter" value="<?=e($statusFilter)?>">
                                    <button class="button small secondary">Cancelar pedido</button>
                                </form>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>
