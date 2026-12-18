<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
require_once __DIR__ . '/../includes/waha.php';
requireRole('rh');

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'employee') {
            $name = trim((string)($_POST['name'] ?? ''));
            $phone = preg_replace('/\s+/', '', trim((string)($_POST['phone'] ?? '')));
            $pin = trim((string)($_POST['pin'] ?? ''));
            if ($name === '' || strlen(preg_replace('/\D+/', '', $phone)) < 10) throw new RuntimeException('Informe o nome e um telefone com DDI e DDD.');
            if (filter_var(envv('PIN_OBRIGATORIO', 'false'), FILTER_VALIDATE_BOOLEAN) && strlen($pin) < 4) throw new RuntimeException('Cadastre um PIN de pelo menos 4 dígitos para o funcionário.');
            if ($pin !== '' && !preg_match('/^\d{4,20}$/', $pin)) throw new RuntimeException('O PIN deve conter de 4 a 20 dígitos.');
            $pdo->beginTransaction();
            $active = isset($_POST['active']) ? 1 : 0;
            $stmt = $pdo->prepare('INSERT INTO employees(name,phone,active,pin_hash,employment_status) VALUES(?,?,?,?,?)');
            $stmt->execute([$name, $phone, $active, $pin === '' ? null : password_hash($pin, PASSWORD_DEFAULT), $active ? 'Ativo' : 'Desativado']);
            $employeeId = (int)$pdo->lastInsertId();
            ensureEmployeeDocumentChecklist($pdo, $employeeId);
            recordEmployeeHrEvent($pdo, $employeeId, 'Admissao', date('Y-m-d'), 'Cadastro básico criado no painel de RH.');
            auditLog('funcionario_criado', 'Funcionário ID ' . $employeeId);
            $pdo->commit();
            flash('Funcionário cadastrado.');
        } elseif ($action === 'set_pin') {
            $id = (int)($_POST['employee_id'] ?? 0);
            $pin = trim((string)($_POST['pin'] ?? ''));
            if ($id < 1 || !preg_match('/^\d{4,20}$/', $pin)) throw new RuntimeException('Informe um PIN de 4 a 20 dígitos.');
            $pdo->prepare('UPDATE employees SET pin_hash=? WHERE id=?')->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
            auditLog('pin_funcionario_atualizado', 'Funcionário ID ' . $id);
            flash('PIN atualizado.');
        } elseif ($action === 'manager_phone') {
            $phone = preg_replace('/\s+/', '', trim((string)($_POST['phone'] ?? '')));
            if ($phone !== '' && strlen(preg_replace('/\D+/', '', $phone)) < 10) throw new RuntimeException('Informe um telefone com DDI e DDD.');
            $pdo->prepare('UPDATE admins SET phone=? WHERE id=?')->execute([$phone ?: null, (int)$_SESSION['admin_id']]);
            auditLog('telefone_gestor_atualizado');
            flash('Telefone do gestor salvo para receber relatórios pelo WhatsApp.');
        } elseif ($action === 'test_whatsapp') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $type = (string)($_POST['event_type'] ?? '');
            $session = wahaSessionStatus();
            if (!$session['ok'] || $session['status'] !== 'WORKING') {
                $error = $session['error'] ?? 'Sessão WAHA status=' . $session['status'];
                auditLog('solicitacao_whatsapp_falhou', 'Funcionário ID ' . $employeeId . '; ' . $error);
                throw new RuntimeException('WAHA não está pronto para enviar: ' . $error);
            }
            $result = sendWhatsappPointConfirmation($employeeId, $type);
            if (!$result['ok']) {
                throw new RuntimeException('Falha no pedido de confirmação do WhatsApp: ' . $result['error']);
            }
            flash('Pedido enviado para ' . $result['name'] . ' (' . $result['event'] . '). O funcionário precisa compartilhar a localização atual e responder 1; expira em ' . $result['expires_in'] . ' minutos.');
        } elseif ($action === 'toggle') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id < 1) throw new RuntimeException('Funcionário inválido.');
            $lockName = acquireEmployeeAttendanceLock($pdo, $id);
            try {
                $pdo->beginTransaction();
                $find = $pdo->prepare('SELECT employment_status FROM employees WHERE id=? FOR UPDATE');
                $find->execute([$id]);
                $currentStatus = $find->fetchColumn();
                if ($currentStatus === false) throw new RuntimeException('Funcionário não encontrado.');
                $newStatus = $currentStatus === 'Ativo' ? 'Desativado' : 'Ativo';
                $pdo->prepare('UPDATE employees SET employment_status=?,active=? WHERE id=?')->execute([$newStatus, $newStatus === 'Ativo' ? 1 : 0, $id]);
                $eventType = $newStatus === 'Ativo'
                    ? ($currentStatus === 'Desativado' ? 'Recontratacao' : 'Retorno')
                    : 'Desligamento';
                recordEmployeeHrEvent(
                    $pdo,
                    $id,
                    $eventType,
                    date('Y-m-d'),
                    'Situação alterada de ' . $currentStatus . ' para ' . $newStatus . ' pelo painel de RH.',
                    ['employment_status' => $currentStatus],
                    ['employment_status' => $newStatus]
                );
                if ($newStatus !== 'Ativo') {
                    cancelEmployeeAttendance($pdo, $id);
                    auditLog('funcionario_desativado_agendamentos_cancelados', 'Funcionário ID ' . $id);
                    flash('Funcionário desativado; escalas e pedidos de ponto pendentes foram cancelados. Marcações concluídas foram preservadas.');
                } else {
                    auditLog('funcionario_ativado', 'Funcionário ID ' . $id);
                    flash('Funcionário ativado. Cadastre novamente a escala para retomar os envios automáticos.');
                }
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            } finally {
                releaseEmployeeAttendanceLock($pdo, $lockName);
            }
        } elseif ($action === 'schedule') {
            $id = (int)($_POST['employee_id'] ?? 0);
            $days = $_POST['weekdays'] ?? [];
            $times = [trim((string)($_POST['start_time'] ?? '')), trim((string)($_POST['lunch_start'] ?? '')), trim((string)($_POST['lunch_end'] ?? '')), trim((string)($_POST['end_time'] ?? ''))];
            if (!$id || !is_array($days) || !$days) throw new RuntimeException('Preencha funcionário, dias e os quatro horários.');
            foreach ($times as $time) if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) throw new RuntimeException('Horários inválidos.');
            if ($times[0] >= $times[1] || $times[1] >= $times[2] || $times[2] >= $times[3]) throw new RuntimeException('A ordem deve ser início, saída para almoço, volta do almoço e fim.');
            $lockName = acquireEmployeeAttendanceLock($pdo, $id);
            try {
                $pdo->beginTransaction();
                $active = $pdo->prepare('SELECT id FROM employees WHERE id=? AND active=1 FOR UPDATE');
                $active->execute([$id]);
                if (!$active->fetchColumn()) throw new RuntimeException('Não é possível cadastrar escala para funcionário afastado ou desativado.');
                $upsert = $pdo->prepare('INSERT INTO schedules(employee_id,weekday,start_time,lunch_start,lunch_end,end_time) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE start_time=VALUES(start_time),lunch_start=VALUES(lunch_start),lunch_end=VALUES(lunch_end),end_time=VALUES(end_time)');
                foreach ($days as $day) {
                    $day = (int)$day;
                    if ($day >= 1 && $day <= 7) $upsert->execute([$id, $day, ...$times]);
                }
                auditLog('escala_atualizada', 'Funcionário ID ' . $id);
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
            if (!in_array($type, ['inicio', 'almoco_saida', 'almoco_volta', 'fim'], true)) throw new RuntimeException('Selecione uma etapa válida.');
            $lockName = acquireEmployeeAttendanceLock($pdo, $employeeId);
            try {
                $pdo->beginTransaction();
                $find = $pdo->prepare('SELECT id FROM employees WHERE id=? AND active=1 FOR UPDATE');
                $find->execute([$employeeId]);
                if (!$find->fetchColumn()) throw new RuntimeException('Funcionário não encontrado, afastado ou desativado.');
                $workDate = date('Y-m-d');
                if (employeeHasApprovedLeave($pdo, $employeeId, $workDate)) throw new RuntimeException('Este funcionário está em férias ou afastamento aprovado hoje.');
                $existing = $pdo->prepare('SELECT id,status,registrado_em FROM time_requests WHERE employee_id=? AND work_date=? AND event_type=? FOR UPDATE');
                $existing->execute([$employeeId, $workDate, $type]);
                $row = $existing->fetch();
                if ($row && ($row['status'] === 'Ativo' || $row['registrado_em'] !== null)) throw new RuntimeException('Esta marcação já foi registrada hoje.');
                $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND work_date=? AND event_type=? AND status='Aguardando'")
                    ->execute([$employeeId, $workDate, $type]);
                if ($row) {
                    $pdo->prepare("UPDATE time_requests SET status='Solicitado',token=NULL,token_expira=NULL,enviado_em=NULL,tentativas_envio=0,erro_envio=NULL,whatsapp_status='pendente',whatsapp_error=NULL,location_latitude=NULL,location_longitude=NULL,location_received_at=NULL,requested_at=NOW(),horario_previsto=NOW() WHERE id=?")->execute([$row['id']]);
                    $requestId = (int)$row['id'];
                } else {
                    $insert = $pdo->prepare("INSERT INTO time_requests(employee_id,work_date,event_type,status,requested_at,horario_previsto) VALUES(?,?,?,'Solicitado',NOW(),NOW())");
                    $insert->execute([$employeeId, $workDate, $type]);
                    $requestId = (int)$pdo->lastInsertId();
                }
                auditLog('solicitacao_manual_criada', 'Solicitação ID ' . $requestId);
                $pdo->commit();
                flash('Solicitação adicionada à fila de envio do WAHA.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            } finally {
                releaseEmployeeAttendanceLock($pdo, $lockName);
            }
        } elseif ($action === 'resend') {
            $id = (int)($_POST['request_id'] ?? 0);
            $pdo->beginTransaction();
            $find = $pdo->prepare("SELECT r.employee_id,r.work_date,r.event_type FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.id=? AND e.active=1 AND r.status IN ('Solicitado','Expirado') AND r.registrado_em IS NULL FOR UPDATE");
            $find->execute([$id]);
            $request = $find->fetch();
            if (!$request) throw new RuntimeException('Solicitação não encontrada, funcionário inativo ou já registrada.');
            if (employeeHasApprovedLeave($pdo, (int)$request['employee_id'], (string)$request['work_date'])) {
                throw new RuntimeException('O funcionário está em férias ou afastamento aprovado nesta data.');
            }
            $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND work_date=? AND event_type=? AND status='Aguardando'")
                ->execute([$request['employee_id'], $request['work_date'], $request['event_type']]);
            $stmt = $pdo->prepare("UPDATE time_requests SET status='Solicitado',token=NULL,token_expira=NULL,enviado_em=NULL,tentativas_envio=0,erro_envio=NULL,whatsapp_status='pendente',whatsapp_error=NULL,location_latitude=NULL,location_longitude=NULL,location_received_at=NULL,requested_at=NOW(),horario_previsto=NOW() WHERE id=? AND status IN ('Solicitado','Expirado') AND registrado_em IS NULL");
            $stmt->execute([$id]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Solicitação não encontrada ou já registrada.');
            auditLog('solicitacao_reenviada', 'Solicitação ID ' . $id);
            $pdo->commit();
            flash('Solicitação colocada novamente na fila do WAHA.');
        } elseif ($action === 'manual_register') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $type = (string)($_POST['event_type'] ?? '');
            $reason = trim((string)($_POST['justificativa'] ?? ''));
            if (!in_array($type, ['inicio', 'almoco_saida', 'almoco_volta', 'fim'], true) || $reason === '') throw new RuntimeException('Selecione uma etapa e informe a justificativa obrigatória.');
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT id,name FROM employees WHERE id=? AND active=1 FOR UPDATE');
            $find->execute([$employeeId]);
            $employee = $find->fetch();
            if (!$employee) throw new RuntimeException('Funcionário não encontrado ou inativo.');
            if (employeeHasApprovedLeave($pdo, $employeeId, date('Y-m-d'))) {
                throw new RuntimeException('Não é possível registrar ponto durante férias ou afastamento aprovado.');
            }
            $existing = $pdo->prepare('SELECT id,status,registrado_em,protocolo FROM time_requests WHERE employee_id=? AND work_date=? AND event_type=? FOR UPDATE');
            $existing->execute([$employeeId, date('Y-m-d'), $type]);
            $row = $existing->fetch();
            if ($row && $row['status'] === 'Ativo') throw new RuntimeException('Já existe um registro original para esta etapa hoje. Use um fluxo de ajuste sem sobrescrever o original.');
            $protocol = nextProtocol($pdo);
            $registeredAt = (string)$pdo->query('SELECT NOW()')->fetchColumn();
            $hash = registrationHash($pdo, $employeeId, $type, $registeredAt, $protocol);
            $before = $row ? json_encode(['status' => $row['status'], 'registrado_em' => $row['registrado_em']], JSON_UNESCAPED_UNICODE) : null;
            if ($row) {
                $requestId = (int)$row['id'];
                $update = $pdo->prepare("UPDATE time_requests SET status='Ativo',token=NULL,token_expira=NULL,registrado_em=?,confirmed_at=?,ip=?,user_agent=?,protocolo=?,hash_registro=?,origem='manual' WHERE id=? AND registrado_em IS NULL");
                $update->execute([$registeredAt, $registeredAt, clientIp(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $protocol, $hash, $requestId]);
                if ($update->rowCount() !== 1) throw new RuntimeException('O registro mudou; tente novamente.');
            } else {
                $insert = $pdo->prepare("INSERT INTO time_requests(employee_id,work_date,event_type,status,requested_at,registrado_em,confirmed_at,ip,user_agent,protocolo,hash_registro,origem) VALUES(?,?,?,'Ativo',?,?,?,?,?,?,?,'manual')");
                $insert->execute([$employeeId, date('Y-m-d'), $type, $registeredAt, $registeredAt, $registeredAt, clientIp(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $protocol, $hash]);
                $requestId = (int)$pdo->lastInsertId();
            }
            $after = json_encode(['status' => 'Ativo', 'registrado_em' => $registeredAt, 'protocolo' => $protocol, 'origem' => 'manual'], JSON_UNESCAPED_UNICODE);
            $pdo->prepare('INSERT INTO ajustes_ponto(marcacao_id,usuario_id,justificativa,valor_anterior,valor_novo,criado_em) VALUES(?,?,?,?,?,NOW())')
                ->execute([$requestId, (int)$_SESSION['admin_id'], $reason, $before, $after]);
            auditLog('marcacao_manual_registrada', 'Protocolo ' . $protocol . '; ' . $reason);
            $pdo->commit();
            flash('Registro manual salvo. Protocolo ' . $protocol . '.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    header('Location: index.php');
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$employees = $pdo->query('SELECT e.id,e.name,e.phone,e.active,e.employment_status,COUNT(s.id) schedule_count FROM employees e LEFT JOIN schedules s ON s.employee_id=e.id GROUP BY e.id ORDER BY e.name')->fetchAll();
$today = $pdo->prepare('SELECT r.*,e.name FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.work_date=? ORDER BY r.requested_at DESC');
$today->execute([date('Y-m-d')]);
$rows = $today->fetchAll();
foreach ($rows as &$row) $row['origem'] = originLabel((string)$row['origem']);
unset($row);
$counts = ['active' => 0, 'requested' => 0];
foreach ($rows as $row) {
    if ($row['status'] === 'Ativo') $counts['active']++;
    elseif ($row['status'] === 'Solicitado') $counts['requested']++;
}
$pending = $pdo->query("SELECT r.id,r.event_type,r.status,r.requested_at,r.enviado_em,r.tentativas_envio,r.erro_envio,e.name FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.status IN ('Solicitado','Expirado') AND r.registrado_em IS NULL ORDER BY r.horario_previsto DESC LIMIT 50")->fetchAll();
$wahaStatus = wahaSessionStatus();
$myPhone = $pdo->prepare('SELECT phone FROM admins WHERE id=?');
$myPhone->execute([(int)$_SESSION['admin_id']]);
$managerPhone = (string)($myPhone->fetchColumn() ?: '');
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ponto Jornada · Painel</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><script defer src="app.js"></script></head><body><header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>CONTROLE DE JORNADA</small></span></a><nav><a href="#funcionarios">Funcionários</a><a href="#escala">Escalas</a><a href="appointments.php">Agendamentos</a><a href="hr_admin.php">Administração RH</a><a href="documents.php">Documentos</a><a href="supervisors.php">Usuários e equipes</a><a href="#relatorios">Relatórios</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header><main class="container"><section class="welcome"><div><p class="eyebrow">PAINEL ADMINISTRATIVO · <?=e(date('d/m/Y'))?></p><h1>Controle de ponto</h1><p class="muted">Solicitações automáticas na escala e confirmação pelo funcionário.</p></div><div class="today-chip"><span class="pulse"></span>WAHA: <strong><?=e($wahaStatus['status'])?></strong></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<section class="stats"><article class="stat"><span>Funcionários ativos</span><strong><?=count(array_filter($employees, static fn($employee) => (int)$employee['active'] === 1))?></strong><small>com cadastro no sistema</small></article><article class="stat"><span>Solicitações pendentes hoje</span><strong><?=$counts['requested']?></strong><small>aguardando confirmação</small></article><article class="stat"><span>Marcações confirmadas hoje</span><strong><?=$counts['active']?></strong><small>com protocolo</small></article></section>
<?php if (!$wahaStatus['ok'] || $wahaStatus['status'] !== 'WORKING'): ?><div class="notice error">WAHA não está pronto para enviar. A fila será mantida. Verifique a sessão no painel do WAHA e conecte o QR Code.</div><?php endif; ?>
<section class="panel"><div class="section-head"><div><p class="eyebrow">WHATSAPP</p><h2>Telefone do gestor</h2><p class="muted">Somente números cadastrados de gestores podem pedir “relatório” pelo WhatsApp.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="manager_phone"><label>Seu WhatsApp<input name="phone" value="<?=e($managerPhone)?>" placeholder="+55 34 99999-9999"></label><button class="button secondary align-end">Salvar número</button></form></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">CONFIRMAÇÃO PELO WHATSAPP</p><h2>Solicitar registro pelo WhatsApp</h2><p class="muted">O ponto só será registrado quando o funcionário compartilhar sua localização atual pelo WhatsApp e responder 1, dentro do prazo da solicitação.</p></div></div><form method="post" class="form-grid" data-confirm="O funcionário precisará compartilhar a localização atual pelo WhatsApp e responder 1 para registrar oficialmente a etapa. Continuar?"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="test_whatsapp"><label>Funcionário / telefone<select name="employee_id" required><option value="">Selecione um funcionário ativo</option><?php foreach ($employees as $employee) if ($employee['active']): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?> · <?=e($employee['phone'])?></option><?php endif; ?></select></label><label>Etapa do ponto<select name="event_type" required><option value="">Selecione a etapa</option><option value="inicio">Início da jornada</option><option value="almoco_saida">Saída para almoço</option><option value="almoco_volta">Volta do almoço</option><option value="fim">Fim da jornada</option></select></label><button class="button primary align-end">Enviar pedido de confirmação</button></form></section>
<section class="panel" id="funcionarios"><div class="section-head"><div><p class="eyebrow">CADASTRO RH</p><h2>Funcionários</h2><p class="muted">Dados pessoais e arquivos sensíveis são visíveis somente ao RH.</p></div><a class="button primary" href="employee.php">Cadastrar funcionário</a></div>
<div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>WhatsApp</th><th>Escala</th><th>Situação</th><th>PIN</th><th></th></tr></thead><tbody><?php if (!$employees): ?><tr><td colspan="6" class="empty">Nenhum cadastro ainda.</td></tr><?php endif; foreach ($employees as $employee): $statusClass = match ($employee['employment_status']) {'Ativo' => 'green', 'Afastado' => 'amber', default => 'gray'}; ?><tr><td class="person-cell"><span class="avatar"><?=e(mb_strtoupper(mb_substr($employee['name'], 0, 1)))?></span><strong><a href="employee.php?id=<?=(int)$employee['id']?>"><?=e($employee['name'])?></a></strong></td><td><?=e($employee['phone'])?></td><td><?=(int)$employee['schedule_count']?> dias</td><td><span class="badge <?=$statusClass?>"><?=e($employee['employment_status'])?></span></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="set_pin"><input type="hidden" name="employee_id" value="<?=(int)$employee['id']?>"><input name="pin" type="password" inputmode="numeric" placeholder="Novo PIN" required pattern="[0-9]{4,20}" maxlength="20"><button class="button small secondary">Salvar PIN</button></form></td><td><a class="button small secondary" href="employee.php?id=<?=(int)$employee['id']?>">Editar ficha</a></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel" id="escala"><div class="section-head"><div><p class="eyebrow">HORÁRIOS RECORRENTES</p><h2>Configurar escala</h2><p class="muted">O cron verifica e envia marcações vencidas a cada minuto.</p></div></div><form method="post" class="schedule-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="schedule"><label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee) if ($employee['active']): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endif; ?></select></label><fieldset><legend>Dias da semana</legend><div class="day-options"><?php for ($i = 1; $i <= 7; $i++): ?><label><input type="checkbox" name="weekdays[]" value="<?=$i?>"> <?=e(substr(weekdayLabel($i), 0, 3))?></label><?php endfor; ?></div></fieldset><div class="time-fields"><label>Início da jornada<input type="time" name="start_time" required></label><label>Saída p/ almoço<input type="time" name="lunch_start" required></label><label>Volta do almoço<input type="time" name="lunch_end" required></label><label>Fim da jornada<input type="time" name="end_time" required></label></div><button class="button primary">Salvar escala</button></form></section>
<section class="panel" id="solicitar"><div class="section-head"><div><p class="eyebrow">ENVIO AVULSO</p><h2>Solicitar marcação agora</h2><p class="muted">A solicitação entra na fila segura do cron WAHA.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="manual_request"><label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee) if ($employee['active']): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endif; ?></select></label><label>Etapa<select name="event_type" required><option value="inicio">Início da jornada</option><option value="almoco_saida">Saída para almoço</option><option value="almoco_volta">Volta do almoço</option><option value="fim">Fim da jornada</option></select></label><button class="button secondary align-end">Criar solicitação</button></form></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">PLANO B / CORREÇÕES</p><h2>Registro manual do gestor</h2><p class="muted">Exige justificativa, cria protocolo e preserva o histórico original.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="manual_register"><label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee) if ($employee['active']): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endif; ?></select></label><label>Etapa<select name="event_type" required><option value="inicio">Início da jornada</option><option value="almoco_saida">Saída para almoço</option><option value="almoco_volta">Volta do almoço</option><option value="fim">Fim da jornada</option></select></label><label>Justificativa<input name="justificativa" required maxlength="1000"></label><button class="button secondary align-end">Registrar manualmente</button></form></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">FILA DE ENVIO / CONFIRMAÇÃO</p><h2>Solicitações pendentes</h2></div><span class="muted"><?=count($pending)?> exibidas</span></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Etapa</th><th>Status</th><th>Tentativas</th><th>Último erro</th><th></th></tr></thead><tbody><?php if (!$pending): ?><tr><td colspan="6" class="empty">Nenhuma solicitação pendente.</td></tr><?php endif; foreach ($pending as $item): ?><tr><td><?=e($item['name'])?></td><td><?=e(eventLabel($item['event_type']))?></td><td><?=e($item['status'])?></td><td><?=(int)$item['tentativas_envio']?></td><td><?=e($item['erro_envio'] ?? '')?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="resend"><input type="hidden" name="request_id" value="<?=(int)$item['id']?>"><button class="button small secondary">Reenviar</button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel" id="relatorios"><div class="section-head"><div><p class="eyebrow">CONSULTA E EXPORTAÇÃO</p><h2>Relatório de marcações</h2><p class="muted">Relatório em tela e CSV por período e funcionário.</p></div></div><form class="report-filter" method="get" action="report.php"><label>De<input type="date" name="from" value="<?=e(date('Y-m-01'))?>" required></label><label>Até<input type="date" name="to" value="<?=e(date('Y-m-d'))?>" required></label><label>Funcionário<select name="employee_id"><option value="">Todos</option><?php foreach ($employees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label><button class="button primary">Gerar relatório</button></form></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">MARCAÇÕES DE HOJE</p><h2>Registros e solicitações</h2></div><span class="muted"><?=count($rows)?> registros</span></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Etapa</th><th>Solicitado</th><th>Registrado</th><th>Protocolo</th><th>Origem</th><th>Status</th></tr></thead><tbody><?php if (!$rows): ?><tr><td colspan="7" class="empty">Ainda não há solicitações hoje.</td></tr><?php endif; foreach ($rows as $row): ?><tr><td><?=e($row['name'])?></td><td><?=e(eventLabel($row['event_type']))?></td><td><?=e(date('H:i', strtotime($row['requested_at'])))?></td><td><?=$row['registrado_em'] ? e(date('H:i:s', strtotime($row['registrado_em']))) : '—'?></td><td><?=e((string)($row['protocolo'] ?? '—'))?></td><td><?=e($row['origem'])?></td><td><span class="badge <?=$row['status'] === 'Ativo' ? 'green' : ($row['status'] === 'Expirado' ? 'gray' : 'amber')?>"><?=e($row['status'])?></span></td></tr><?php endforeach; ?></tbody></table></div></section>
<footer>WAHA é um gateway não oficial do WhatsApp e pode causar bloqueio do número. Use chip dedicado e mantenha o registro manual como plano B.</footer></main></body></html>
