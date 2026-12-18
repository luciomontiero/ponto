<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $leaveId = (int)($_POST['leave_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $note = trim((string)($_POST['decision_note'] ?? ''));
    try {
        if ($leaveId < 1 || !in_array($action, ['approve', 'reject', 'cancel'], true)) {
            throw new RuntimeException('Solicitação inválida.');
        }
        $find = $pdo->prepare('SELECT id,employee_id,leave_type,starts_on,ends_on,status FROM employee_leave_requests WHERE id=?');
        $find->execute([$leaveId]);
        $initial = $find->fetch();
        if (!$initial) throw new RuntimeException('Solicitação não encontrada.');
        $lockName = acquireEmployeeAttendanceLock($pdo, (int)$initial['employee_id']);
        try {
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT id,employee_id,leave_type,starts_on,ends_on,status FROM employee_leave_requests WHERE id=? FOR UPDATE');
            $find->execute([$leaveId]);
            $leave = $find->fetch();
            if (!$leave) throw new RuntimeException('Solicitação não encontrada.');
            if ($action === 'approve') {
                if ($leave['status'] !== 'Solicitada') throw new RuntimeException('Somente solicitações pendentes podem ser aprovadas.');
                $overlap = $pdo->prepare("SELECT id FROM employee_leave_requests WHERE employee_id=? AND id<>? AND status='Aprovada' AND starts_on<=? AND ends_on>=? LIMIT 1");
                $overlap->execute([$leave['employee_id'], $leaveId, $leave['ends_on'], $leave['starts_on']]);
                if ($overlap->fetchColumn()) throw new RuntimeException('O período conflita com outro afastamento já aprovado.');
                $pdo->prepare("UPDATE employee_leave_requests SET status='Aprovada',decision_note=?,decided_by=?,decided_at=NOW(),updated_at=NOW() WHERE id=?")
                    ->execute([$note ?: null, (int)currentAdmin()['id'], $leaveId]);
                cancelEmployeeAttendanceForLeave($pdo, (int)$leave['employee_id'], (string)$leave['starts_on'], (string)$leave['ends_on']);
                $pdo->prepare("INSERT INTO employee_hr_events(employee_id,event_type,effective_on,summary,before_data,after_data,created_by,created_at) VALUES(?,'Afastamento',?,?,NULL,?, ?,NOW())")
                    ->execute([
                        $leave['employee_id'],
                        $leave['starts_on'],
                        'Solicitação de ' . $leave['leave_type'] . ' aprovada até ' . $leave['ends_on'],
                        json_encode(['leave_id' => $leaveId, 'type' => $leave['leave_type'], 'ends_on' => $leave['ends_on']], JSON_THROW_ON_ERROR),
                        (int)currentAdmin()['id'],
                    ]);
                auditLog('afastamento_aprovado', 'Solicitação ID ' . $leaveId . '; funcionário ID ' . $leave['employee_id']);
                flash('Período aprovado. Solicitações de ponto existentes nesse intervalo foram canceladas.');
            } elseif ($action === 'reject') {
                if ($leave['status'] !== 'Solicitada') throw new RuntimeException('Somente solicitações pendentes podem ser rejeitadas.');
                $pdo->prepare("UPDATE employee_leave_requests SET status='Rejeitada',decision_note=?,decided_by=?,decided_at=NOW(),updated_at=NOW() WHERE id=?")
                    ->execute([$note ?: null, (int)currentAdmin()['id'], $leaveId]);
                auditLog('afastamento_rejeitado', 'Solicitação ID ' . $leaveId . '; funcionário ID ' . $leave['employee_id']);
                flash('Solicitação rejeitada.');
            } else {
                if (!in_array($leave['status'], ['Solicitada', 'Aprovada'], true)) throw new RuntimeException('Esta solicitação não pode ser cancelada.');
                $pdo->prepare("UPDATE employee_leave_requests SET status='Cancelada',decision_note=?,decided_by=?,decided_at=NOW(),updated_at=NOW() WHERE id=?")
                    ->execute([$note ?: null, (int)currentAdmin()['id'], $leaveId]);
                auditLog('afastamento_cancelado', 'Solicitação ID ' . $leaveId . '; funcionário ID ' . $leave['employee_id']);
                flash('Solicitação cancelada. A escala recorrente foi preservada e poderá gerar novos pedidos nos próximos horários elegíveis.');
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        } finally {
            releaseEmployeeAttendanceLock($pdo, $lockName);
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    header('Location: leaves.php');
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$stmt = $pdo->query('SELECT l.*,e.name,a.username AS decided_by_name,d.id AS document_id FROM employee_leave_requests l JOIN employees e ON e.id=l.employee_id LEFT JOIN admins a ON a.id=l.decided_by LEFT JOIN employee_leave_documents d ON d.leave_request_id=l.id ORDER BY (l.status=\'Solicitada\') DESC,l.starts_on DESC,l.id DESC');
$leaves = $stmt->fetchAll();
?><!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Férias e afastamentos · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><script defer src="app.js"></script></head>
<body><header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>FÉRIAS E AFASTAMENTOS</small></span></a><nav><a href="index.php">Painel RH</a><a href="employee.php">Funcionários</a><a href="payroll.php">Folha</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header>
<main class="container"><section class="welcome"><div><p class="eyebrow">GESTÃO DE AUSÊNCIAS</p><h1>Férias e afastamentos</h1><p class="muted">A aprovação cancela pedidos de ponto já gerados no período. As escalas recorrentes são preservadas, mas suspensas durante a ausência aprovada.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<section class="panel"><div class="section-head"><div><p class="eyebrow">SOLICITAÇÕES</p><h2>Solicitações e histórico</h2></div></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Tipo</th><th>Período</th><th>Motivo</th><th>Comprovante</th><th>Status</th><th>Decisão</th><th>Ações</th></tr></thead><tbody>
<?php if (!$leaves): ?><tr><td colspan="8" class="empty">Nenhuma solicitação registrada.</td></tr><?php endif; ?>
<?php foreach ($leaves as $leave): ?><tr><td><?=e($leave['name'])?></td><td><?=e($leave['leave_type'])?></td><td><?=e(date('d/m/Y', strtotime($leave['starts_on'])))?> – <?=e(date('d/m/Y', strtotime($leave['ends_on'])))?></td><td><?=e($leave['reason'] ?? '—')?></td><td><?=$leave['document_id']?'<a href="download_leave_document.php?id='.(int)$leave['document_id'].'">Baixar</a>':'—'?></td><td><span class="badge <?=$leave['status'] === 'Aprovada' ? 'green' : ($leave['status'] === 'Solicitada' ? 'amber' : 'gray')?>"><?=e($leave['status'])?></span></td><td><?=e($leave['decision_note'] ?? '—')?></td><td><?php if ($leave['status'] === 'Solicitada'): ?><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="leave_id" value="<?=(int)$leave['id']?>"><input name="decision_note" maxlength="1000" placeholder="Observação (opcional)"><button class="button small primary" name="action" value="approve">Aprovar</button><button class="button small secondary" name="action" value="reject">Rejeitar</button></form><?php elseif ($leave['status'] === 'Aprovada'): ?><form method="post" data-confirm="Cancelar o período aprovado? A escala recorrente foi preservada e poderá gerar pedidos nos próximos horários elegíveis."><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="leave_id" value="<?=(int)$leave['id']?>"><input type="hidden" name="action" value="cancel"><button class="button small secondary">Cancelar período</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></section></main></body></html>
