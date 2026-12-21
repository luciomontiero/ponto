<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'create_template') {
            $nameInput = $_POST['name'] ?? '';
            if (!is_scalar($nameInput)) throw new RuntimeException('Informe um nome de escala válido.');
            $name = trim((string)$nameInput);
            if ($name === '' || mb_strlen($name) > 120) throw new RuntimeException('Informe um nome de escala com até 120 caracteres.');
            $weekdays = $_POST['weekdays'] ?? null;
            if (!is_array($weekdays) || !$weekdays) throw new RuntimeException('Selecione pelo menos um dia da semana.');
            $validWeekdays = [];
            foreach ($weekdays as $weekday) {
                if (!is_scalar($weekday) || !preg_match('/^[1-7]$/', (string)$weekday)) throw new RuntimeException('A seleção de dias contém um valor inválido.');
                $validWeekdays[] = (int)$weekday;
            }
            $weekdays = array_values(array_unique($validWeekdays));
            $times = [];
            foreach (['start_time','lunch_start','lunch_end','end_time'] as $field) {
                $time = $_POST[$field] ?? '';
                if (!is_scalar($time)) throw new RuntimeException('Informe os quatro horários da jornada.');
                $times[] = trim((string)$time);
            }
            foreach ($times as $time) if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) throw new RuntimeException('Informe os quatro horários da jornada.');
            if ($times[0] >= $times[1] || $times[1] >= $times[2] || $times[2] >= $times[3]) {
                throw new RuntimeException('A ordem deve ser início, saída para almoço, volta do almoço e fim.');
            }
            $duplicate = $pdo->prepare('SELECT id FROM schedule_templates WHERE name=?');
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn()) throw new RuntimeException('Já existe um modelo de escala com esse nome.');
            $pdo->beginTransaction();
            $insert = $pdo->prepare('INSERT INTO schedule_templates(name,active,created_at) VALUES(?,1,NOW())');
            $insert->execute([$name]);
            $templateId = (int)$pdo->lastInsertId();
            $insertDay = $pdo->prepare('INSERT INTO schedule_template_days(template_id,weekday,start_time,lunch_start,lunch_end,end_time) VALUES(?,?,?,?,?,?)');
            foreach ($weekdays as $weekday) $insertDay->execute([$templateId, $weekday, ...$times]);
            auditLog('modelo_escala_criado', 'Escala ID ' . $templateId . ': ' . $name);
            $pdo->commit();
            flash('Modelo de escala cadastrado.');
        } elseif ($action === 'assign_template') {
            $employeeId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT);
            $templateValue = $_POST['template_id'] ?? '';
            if (!$employeeId || $employeeId < 1 || !is_scalar($templateValue) || !preg_match('/^\d+$/', (string)$templateValue)) throw new RuntimeException('Selecione um funcionário e uma escala válidos.');
            $templateId = (int)$templateValue;
            if ($templateId > 0) {
                $template = $pdo->prepare('SELECT id FROM schedule_templates WHERE id=? AND active=1');
                $template->execute([$templateId]);
                if (!$template->fetchColumn()) throw new RuntimeException('A escala selecionada não está disponível.');
            }
            $lockName = acquireEmployeeAttendanceLock($pdo, $employeeId);
            try {
                $pdo->beginTransaction();
                $employeeQuery = $pdo->prepare('SELECT employment_status,schedule_template_id FROM employees WHERE id=? FOR UPDATE');
                $employeeQuery->execute([$employeeId]);
                $employee = $employeeQuery->fetch();
                if (!$employee) throw new RuntimeException('Funcionário não encontrado.');
                if (in_array($employee['employment_status'], ['Afastado','Desativado'], true)) {
                    throw new RuntimeException('Não é possível alterar a escala de funcionário afastado ou desativado.');
                }
                if ((int)($employee['schedule_template_id'] ?? 0) !== $templateId) {
                    cancelEmployeePendingAttendance($pdo, $employeeId);
                    $pdo->prepare('UPDATE employees SET schedule_template_id=? WHERE id=?')
                        ->execute([$templateId > 0 ? $templateId : null, $employeeId]);
                    auditLog('escala_associada_ao_funcionario', 'Funcionário ID ' . $employeeId . '; escala ID ' . ($templateId ?: 'nenhuma') . '; pedidos pendentes cancelados');
                }
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            } finally {
                releaseEmployeeAttendanceLock($pdo, $lockName);
            }
            flash($templateId > 0 ? 'Escala associada. Os pedidos antigos foram cancelados; os próximos serão criados conforme o novo modelo.' : 'Escala removida e pedidos pendentes cancelados.');
        } elseif ($action === 'delete_template') {
            $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$templateId || $templateId < 1) throw new RuntimeException('Escala inválida.');
            $pdo->beginTransaction();
            $assigned = $pdo->prepare('SELECT id FROM employees WHERE schedule_template_id=? LIMIT 1 FOR UPDATE');
            $assigned->execute([$templateId]);
            if ($assigned->fetchColumn()) throw new RuntimeException('Desassocie a escala dos funcionários antes de excluí-la.');
            $delete = $pdo->prepare('DELETE FROM schedule_templates WHERE id=?');
            $delete->execute([$templateId]);
            if ($delete->rowCount() !== 1) throw new RuntimeException('Escala não encontrada.');
            auditLog('modelo_escala_excluido', 'Escala ID ' . $templateId);
            $pdo->commit();
            flash('Modelo de escala excluído.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (RuntimeException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Falha ao gerenciar escalas: ' . $error->getMessage());
        flash('Não foi possível concluir a operação. Confira os dados e tente novamente.', 'error');
    }
    header('Location: schedules.php');
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$templates = $pdo->query('SELECT t.id,t.name,t.active,COUNT(DISTINCT e.id) AS assigned_count FROM schedule_templates t LEFT JOIN employees e ON e.schedule_template_id=t.id GROUP BY t.id,t.name,t.active ORDER BY t.name')->fetchAll();
$daysByTemplate = [];
$dayRows = $pdo->query('SELECT template_id,weekday,start_time,lunch_start,lunch_end,end_time FROM schedule_template_days ORDER BY template_id,weekday')->fetchAll();
foreach ($dayRows as $day) $daysByTemplate[(int)$day['template_id']][] = $day;
$employees = $pdo->query('SELECT e.id,e.name,e.employment_status,e.vacation_ends_on,e.schedule_template_id,t.name AS schedule_name FROM employees e LEFT JOIN schedule_templates t ON t.id=e.schedule_template_id ORDER BY e.name')->fetchAll();
$dayNames = [1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado', 7 => 'Domingo'];
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Escalas de trabalho · Ponto Jornada</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
    <script defer src="app.js"></script>
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>ESCALAS DE TRABALHO</small></span></a>
    <nav>
        <a href="index.php">Painel RH</a>
        <a href="appointments.php">Agendamentos</a>
        <a href="hr_admin.php">Administração RH</a>
        <form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form>
    </nav>
</header>
<main class="container schedule-management">
    <section class="welcome">
        <div><p class="eyebrow">JORNADA ORGANIZADA</p><h1>Escalas de trabalho</h1><p class="muted">Crie modelos reutilizáveis e associe uma escala a cada funcionário. Alterações na escala atualizam todos os funcionários vinculados.</p></div>
        <a class="button secondary" href="index.php#funcionarios">Voltar aos funcionários</a>
    </section>
    <?php if ($notice): ?><div class="notice <?=e($notice[1])?>" role="status"><?=e($notice[0])?></div><?php endif; ?>
    <section class="panel schedule-create-panel">
        <div class="section-head"><div><p class="eyebrow">NOVO MODELO</p><h2>Criar uma escala</h2><p class="muted">Defina os dias e horários uma vez para reutilizar em toda a equipe.</p></div></div>
        <form method="post" class="schedule-form schedule-template-form">
            <input type="hidden" name="csrf" value="<?=e(csrfToken())?>">
            <input type="hidden" name="action" value="create_template">
            <label>Nome da escala<input name="name" maxlength="120" required placeholder="Ex.: Administrativo — segunda a sexta"></label>
            <fieldset><legend>Dias de trabalho</legend><div class="day-options"><?php foreach ($dayNames as $weekday => $dayName): ?><label><input type="checkbox" name="weekdays[]" value="<?=$weekday?>"> <?=e(substr($dayName, 0, 3))?></label><?php endforeach; ?></div></fieldset>
            <div class="time-fields">
                <label>Início<input type="time" name="start_time" required></label>
                <label>Saída para almoço<input type="time" name="lunch_start" required></label>
                <label>Volta do almoço<input type="time" name="lunch_end" required></label>
                <label>Fim<input type="time" name="end_time" required></label>
            </div>
            <button class="button primary" type="submit">Criar modelo de escala</button>
        </form>
    </section>
    <section class="schedule-template-grid">
        <?php if (!$templates): ?><article class="panel schedule-empty"><span class="schedule-empty-mark" aria-hidden="true">+</span><h2>Sua primeira escala começa aqui</h2><p class="muted">Crie um modelo acima; depois associe-o aos funcionários que seguem essa jornada.</p></article><?php endif; ?>
        <?php foreach ($templates as $template): ?>
            <article class="panel schedule-template-card">
                <div class="schedule-template-heading"><div><span class="schedule-template-tag">MODELO DE JORNADA</span><h2><?=e($template['name'])?></h2></div><span class="badge blue"><?=count($daysByTemplate[(int)$template['id']] ?? [])?> dias</span></div>
                <div class="schedule-day-list">
                    <?php foreach ($daysByTemplate[(int)$template['id']] ?? [] as $day): ?>
                        <div class="schedule-day-row"><strong><?=e($dayNames[(int)$day['weekday']] ?? '')?></strong><span><?=e(substr((string)$day['start_time'], 0, 5))?> – <?=e(substr((string)$day['lunch_start'], 0, 5))?></span><span><?=e(substr((string)$day['lunch_end'], 0, 5))?> – <?=e(substr((string)$day['end_time'], 0, 5))?></span></div>
                    <?php endforeach; ?>
                </div>
                <div class="schedule-template-footer"><span class="muted"><?= (int)$template['assigned_count'] ?> funcionário(s) vinculado(s)</span>
                    <?php if ((int)$template['assigned_count'] === 0): ?><form method="post" data-confirm="Excluir este modelo de escala? Esta ação não pode ser desfeita."><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="delete_template"><input type="hidden" name="template_id" value="<?=(int)$template['id']?>"><button type="submit" class="button small secondary">Excluir</button></form><?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
    <section class="panel">
        <div class="section-head"><div><p class="eyebrow">ATRIBUIÇÃO</p><h2>Escala de cada funcionário</h2><p class="muted">Ao trocar ou remover uma escala, solicitações pendentes da escala anterior são canceladas. Férias pausa o envio e mantém o vínculo.</p></div></div>
        <div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Situação</th><th>Escala atual</th><th>Associar escala</th></tr></thead><tbody>
        <?php if (!$employees): ?><tr><td colspan="4" class="empty">Nenhum funcionário cadastrado.</td></tr><?php endif; ?>
        <?php foreach ($employees as $employee): ?>
            <tr>
                <td><strong><?=e($employee['name'])?></strong></td>
                <td><span class="badge <?=$employee['employment_status'] === 'Ativo' ? 'green' : (in_array($employee['employment_status'], ['Ferias','Afastado'], true) ? 'amber' : 'gray')?>"><?=e($employee['employment_status'] === 'Ferias' ? 'Férias até ' . date('d/m/Y', strtotime($employee['vacation_ends_on'])) : $employee['employment_status'])?></span></td>
                <td><?=e($employee['schedule_name'] ?? 'Sem escala')?></td>
                <td><form method="post" class="schedule-assignment-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="assign_template"><input type="hidden" name="employee_id" value="<?=(int)$employee['id']?>"><select name="template_id" aria-label="Escala de <?=e($employee['name'])?>" <?=in_array($employee['employment_status'], ['Afastado','Desativado'], true) ? 'disabled' : ''?>><option value="0">Sem escala</option><?php foreach ($templates as $template): ?><option value="<?=(int)$template['id']?>" <?=(int)$employee['schedule_template_id'] === (int)$template['id'] ? 'selected' : ''?>><?=e($template['name'])?></option><?php endforeach; ?></select><button class="button small secondary" type="submit" <?=in_array($employee['employment_status'], ['Afastado','Desativado'], true) ? 'disabled' : ''?>>Salvar</button></form></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </section>
</main>
</body>
</html>
