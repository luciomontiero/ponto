<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireLogin();

$pdo = db();
$admin = currentAdmin();
$isRh = $admin['role'] === 'rh';
$scopedEmployee = static function (int $employeeId) use ($pdo, $admin, $isRh): void {
    $sql = 'SELECT id FROM employees WHERE id=?';
    $args = [$employeeId];
    if (!$isRh) {
        $sql .= ' AND supervisor_id=?';
        $args[] = (int)$admin['id'];
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    if (!$stmt->fetchColumn()) throw new RuntimeException('Funcionário não encontrado ou sem acesso.');
};
$calculate = static function (int $employeeId, string $from, string $to) use ($pdo): array {
    $scheduleStmt = $pdo->prepare('SELECT d.weekday,d.start_time,d.lunch_start,d.lunch_end,d.end_time FROM employees e JOIN schedule_template_days d ON d.template_id=e.schedule_template_id WHERE e.id=?');
    $scheduleStmt->execute([$employeeId]);
    $schedules = [];
    foreach ($scheduleStmt->fetchAll() as $schedule) $schedules[(int)$schedule['weekday']] = $schedule;
    $leaveStmt = $pdo->prepare("SELECT starts_on,ends_on FROM employee_leave_requests WHERE employee_id=? AND status='Aprovada' AND starts_on<=? AND ends_on>=?");
    $leaveStmt->execute([$employeeId, $to, $from]);
    $leaveDates = [];
    foreach ($leaveStmt->fetchAll() as $leave) {
        $start = new DateTimeImmutable(max($from, (string)$leave['starts_on']));
        $end = new DateTimeImmutable(min($to, (string)$leave['ends_on']));
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) $leaveDates[$day->format('Y-m-d')] = true;
    }
    $holidayStmt = $pdo->prepare('SELECT holiday_date FROM company_holidays WHERE active=1 AND holiday_date BETWEEN ? AND ?');
    $holidayStmt->execute([$from, $to]);
    $holidays = array_fill_keys(array_map('strval', $holidayStmt->fetchAll(PDO::FETCH_COLUMN)), true);
    $rows = $pdo->prepare("SELECT work_date,event_type,registrado_em FROM time_requests WHERE employee_id=? AND work_date BETWEEN ? AND ? AND status='Ativo' AND registrado_em IS NOT NULL ORDER BY work_date,event_type");
    $rows->execute([$employeeId, $from, $to]);
    $days = [];
    foreach ($rows->fetchAll() as $row) $days[(string)$row['work_date']][(string)$row['event_type']] = (string)$row['registrado_em'];

    $expectedDates = [];
    for ($day = new DateTimeImmutable($from); $day <= new DateTimeImmutable($to); $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        if (isset($schedules[(int)$day->format('N')]) && !isset($leaveDates[$date]) && !isset($holidays[$date])) $expectedDates[$date] = true;
    }
    $workedMinutes = 0;
    $scheduledMinutes = 0;
    $overtimeMinutes = 0;
    $undertimeMinutes = 0;
    $missingDays = 0;
    $issues = [];
    foreach (array_unique([...array_keys($expectedDates), ...array_keys($days)]) as $date) {
        if (isset($leaveDates[$date])) continue;
        $events = $days[$date] ?? [];
        if (!$events && !isset($expectedDates[$date])) continue;
        $day = new DateTimeImmutable($date);
        $schedule = $schedules[(int)$day->format('N')] ?? null;
        $isScheduledDay = $schedule && !isset($leaveDates[$date]) && !isset($holidays[$date]);
        $planned = $isScheduledDay
            ? intdiv(
                (strtotime($schedule['lunch_start']) - strtotime($schedule['start_time']))
                + (strtotime($schedule['end_time']) - strtotime($schedule['lunch_end'])),
                60
            )
            : 0;
        $required = ['inicio', 'almoco_saida', 'almoco_volta', 'fim'];
        if (array_diff($required, array_keys($events))) {
            $missingDays++;
            $issues[] = $date;
            $scheduledMinutes += max(0, $planned);
            continue;
        }
        $morning = strtotime($events['almoco_saida']) - strtotime($events['inicio']);
        $afternoon = strtotime($events['fim']) - strtotime($events['almoco_volta']);
        if ($morning < 0 || $afternoon < 0) {
            $missingDays++;
            $issues[] = $date;
            $scheduledMinutes += max(0, $planned);
            continue;
        }
        $actual = intdiv($morning + $afternoon, 60);
        $workedMinutes += $actual;
        $scheduledMinutes += max(0, $planned);
        if ($isScheduledDay) {
            $overtimeMinutes += max(0, $actual - $planned);
            $undertimeMinutes += max(0, $planned - $actual);
        }
    }
    return [
        'worked_minutes' => $workedMinutes,
        'scheduled_minutes' => $scheduledMinutes,
        'overtime_minutes' => $overtimeMinutes,
        'undertime_minutes' => $undertimeMinutes,
        'missing_days' => $missingDays,
        'issues' => $issues,
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        $employeeId = (int)($_POST['employee_id'] ?? 0);
        $closureId = (int)($_POST['closure_id'] ?? 0);
        if ($action === 'generate') {
            $from = (string)($_POST['period_start'] ?? '');
            $to = (string)($_POST['period_end'] ?? '');
            foreach ([$from, $to] as $dateValue) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
                if (!$date || $date->format('Y-m-d') !== $dateValue) throw new RuntimeException('Informe datas válidas para o período.');
            }
            if ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 62) throw new RuntimeException('O período deve ter até 63 dias.');
            $scopedEmployee($employeeId);
            $summary = $calculate($employeeId, $from, $to);
            $pdo->beginTransaction();
            $exists = $pdo->prepare('SELECT id,status FROM timesheet_closures WHERE employee_id=? AND period_start=? AND period_end=? FOR UPDATE');
            $exists->execute([$employeeId, $from, $to]);
            $existing = $exists->fetch();
            if ($existing && $existing['status'] === 'Aprovado') throw new RuntimeException('Este período já está aprovado. Reabra-o antes de recalcular.');
            if ($existing) {
                $pdo->prepare("UPDATE timesheet_closures SET worked_minutes=?,scheduled_minutes=?,overtime_minutes=?,undertime_minutes=?,missing_punch_days=?,status='Em_revisao',notes=NULL,approved_by=NULL,approved_at=NULL WHERE id=?")
                    ->execute([$summary['worked_minutes'], $summary['scheduled_minutes'], $summary['overtime_minutes'], $summary['undertime_minutes'], $summary['missing_days'], $existing['id']]);
                $closureId = (int)$existing['id'];
            } else {
                $pdo->prepare("INSERT INTO timesheet_closures(employee_id,period_start,period_end,worked_minutes,scheduled_minutes,overtime_minutes,undertime_minutes,missing_punch_days,status,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,'Em_revisao',?,NOW())")
                    ->execute([$employeeId, $from, $to, $summary['worked_minutes'], $summary['scheduled_minutes'], $summary['overtime_minutes'], $summary['undertime_minutes'], $summary['missing_days'], (int)$admin['id']]);
                $closureId = (int)$pdo->lastInsertId();
            }
            auditLog('folha_ponto_calculada', 'Fechamento ID ' . $closureId);
            $pdo->commit();
            flash('Período calculado. Revise as marcações incompletas antes da aprovação.');
        } elseif ($action === 'approve' || $action === 'reopen') {
            if (!$isRh) throw new RuntimeException('Somente o RH pode aprovar ou reabrir um fechamento.');
            if ($closureId < 1) throw new RuntimeException('Fechamento inválido.');
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT id,employee_id,period_start,period_end,status FROM timesheet_closures WHERE id=? FOR UPDATE');
            $find->execute([$closureId]);
            $closure = $find->fetch();
            if (!$closure) throw new RuntimeException('Fechamento não encontrado.');
            if ($action === 'approve') {
                if ($closure['status'] !== 'Em_revisao') throw new RuntimeException('Somente fechamentos em revisão podem ser aprovados.');
                $summary = $calculate((int)$closure['employee_id'], (string)$closure['period_start'], (string)$closure['period_end']);
                $note = trim((string)($_POST['notes'] ?? ''));
                if ($summary['missing_days'] > 0 && $note === '') throw new RuntimeException('Registre uma observação para aprovar um período com dias incompletos.');
                $pdo->prepare("UPDATE timesheet_closures SET worked_minutes=?,scheduled_minutes=?,overtime_minutes=?,undertime_minutes=?,missing_punch_days=?,notes=?,status='Aprovado',approved_by=?,approved_at=NOW() WHERE id=?")
                    ->execute([$summary['worked_minutes'], $summary['scheduled_minutes'], $summary['overtime_minutes'], $summary['undertime_minutes'], $summary['missing_days'], $note ?: null, (int)$admin['id'], $closureId]);
                auditLog('folha_ponto_aprovada', 'Fechamento ID ' . $closureId . '; funcionário ID ' . $closure['employee_id']);
                flash('Fechamento aprovado.');
            } else {
                if ($closure['status'] !== 'Aprovado') throw new RuntimeException('Somente fechamentos aprovados podem ser reabertos.');
                $pdo->prepare("UPDATE timesheet_closures SET status='Reaberto',approved_by=?,approved_at=NOW(),notes=? WHERE id=?")
                    ->execute([(int)$admin['id'], trim((string)($_POST['notes'] ?? 'Reaberto pelo RH')), $closureId]);
                auditLog('folha_ponto_reaberta', 'Fechamento ID ' . $closureId);
                flash('Fechamento reaberto para revisão.');
            }
            $pdo->commit();
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    header('Location: timesheets.php');
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$employeesQuery = $isRh
    ? $pdo->query('SELECT id,name FROM employees ORDER BY name')
    : $pdo->prepare('SELECT id,name FROM employees WHERE supervisor_id=? ORDER BY name');
if (!$isRh) $employeesQuery->execute([(int)$admin['id']]);
$employees = $employeesQuery->fetchAll();
$closuresQuery = $isRh
    ? $pdo->query('SELECT c.*,e.name,a.username AS approver FROM timesheet_closures c JOIN employees e ON e.id=c.employee_id LEFT JOIN admins a ON a.id=c.approved_by ORDER BY c.period_end DESC,c.id DESC LIMIT 200')
    : $pdo->prepare('SELECT c.*,e.name,a.username AS approver FROM timesheet_closures c JOIN employees e ON e.id=c.employee_id LEFT JOIN admins a ON a.id=c.approved_by WHERE e.supervisor_id=? ORDER BY c.period_end DESC,c.id DESC LIMIT 200');
if (!$isRh) $closuresQuery->execute([(int)$admin['id']]);
$closures = $closuresQuery->fetchAll();
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Fechamento de jornada · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><script defer src="app.js"></script></head><body>
<header class="topbar"><a class="brand" href="<?=$isRh ? 'index.php' : 'supervisor.php'?>"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>FECHAMENTO DE JORNADA</small></span></a><nav><a href="<?=$isRh ? 'index.php' : 'supervisor.php'?>">Voltar</a><?php if ($isRh): ?><a href="payroll.php">Folha</a><?php endif; ?><a href="report.php">Relatórios</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header>
<main class="container"><section class="welcome"><div><p class="eyebrow">APURAÇÃO DE PONTO</p><h1>Fechamento de jornada</h1><p class="muted">Compara horas completas registradas com a escala e sinaliza dias incompletos. O saldo acima/abaixo da escala não é um cálculo legal de hora extra; confira feriados, ajustes e regras coletivas antes de aprovar.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<?php if ($isRh): ?><section class="panel"><div class="section-head"><div><p class="eyebrow">NOVO FECHAMENTO</p><h2>Calcular período</h2></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="generate"><label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label><label>De<input type="date" name="period_start" required></label><label>Até<input type="date" name="period_end" required></label><button class="button primary">Calcular</button></form></section><?php endif; ?>
<section class="panel"><div class="section-head"><div><p class="eyebrow">PERÍODOS</p><h2>Fechamentos e aprovações</h2></div></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Período</th><th>Trabalhadas</th><th>Escala</th><th>Acima da escala</th><th>Abaixo da escala</th><th>Dias incompletos</th><th>Status</th><th>Aprovador</th><th>Ação</th></tr></thead><tbody>
<?php if (!$closures): ?><tr><td colspan="10" class="empty">Nenhum fechamento.</td></tr><?php endif; ?>
<?php foreach ($closures as $closure): ?><tr><td><?=e($closure['name'])?></td><td><?=e(date('d/m/Y', strtotime($closure['period_start'])))?>–<?=e(date('d/m/Y', strtotime($closure['period_end'])))?></td><td><?=intdiv((int)$closure['worked_minutes'],60)?>h <?=sprintf('%02d',(int)$closure['worked_minutes']%60)?></td><td><?=intdiv((int)$closure['scheduled_minutes'],60)?>h <?=sprintf('%02d',(int)$closure['scheduled_minutes']%60)?></td><td><?=intdiv((int)$closure['overtime_minutes'],60)?>h <?=sprintf('%02d',(int)$closure['overtime_minutes']%60)?></td><td><?=intdiv((int)$closure['undertime_minutes'],60)?>h <?=sprintf('%02d',(int)$closure['undertime_minutes']%60)?></td><td><?=(int)$closure['missing_punch_days']?></td><td><?=e(str_replace('_',' ',$closure['status']))?></td><td><?=e($closure['approver'] ?? '—')?></td><td><?php if ($isRh && $closure['status'] === 'Em_revisao'): ?><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="closure_id" value="<?=(int)$closure['id']?>"><input name="notes" placeholder="Observação se houver falhas"><button class="button small primary" name="action" value="approve">Aprovar</button></form><?php elseif ($isRh && $closure['status'] === 'Aprovado'): ?><form method="post" data-confirm="Reabrir este fechamento para revisão?"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="closure_id" value="<?=(int)$closure['id']?>"><input type="hidden" name="action" value="reopen"><button class="button small secondary">Reabrir</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></section></main></body></html>
