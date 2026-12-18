<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
$profileFields = [
    'phone' => 'Telefone', 'email' => 'E-mail', 'address_zip' => 'CEP',
    'address_street' => 'Logradouro', 'address_number' => 'Número',
    'address_complement' => 'Complemento', 'address_district' => 'Bairro',
    'address_city' => 'Cidade', 'address_state' => 'UF',
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'department') {
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) throw new RuntimeException('Informe um departamento de até 100 caracteres.');
            $pdo->prepare('INSERT INTO hr_departments(name,created_at) VALUES(?,NOW())')->execute([$name]);
            auditLog('departamento_criado', $name);
            flash('Departamento cadastrado.');
        } elseif ($action === 'position') {
            $name = trim((string)($_POST['name'] ?? ''));
            $cbo = trim((string)($_POST['cbo'] ?? ''));
            if ($name === '' || mb_strlen($name) > 120 || ($cbo !== '' && !preg_match('/^\d{4,6}$/', $cbo))) throw new RuntimeException('Confira o cargo e o CBO.');
            $existing = $pdo->prepare('SELECT id FROM hr_positions WHERE name=? AND cbo <=> ?');
            $existing->execute([$name, $cbo ?: null]);
            if ($existing->fetchColumn()) throw new RuntimeException('Este cargo com este CBO já existe.');
            $pdo->prepare('INSERT INTO hr_positions(name,cbo) VALUES(?,?)')->execute([$name, $cbo ?: null]);
            auditLog('cargo_criado', $name . ($cbo !== '' ? '; CBO ' . $cbo : ''));
            flash('Cargo cadastrado.');
        } elseif ($action === 'catalog_status') {
            $catalog = (string)($_POST['catalog'] ?? '');
            $id = (int)($_POST['id'] ?? 0);
            $active = (int)($_POST['active'] ?? -1);
            if (!in_array($catalog, ['hr_departments', 'hr_positions'], true) || $id < 1 || !in_array($active, [0, 1], true)) throw new RuntimeException('Alteração de catálogo inválida.');
            $pdo->prepare("UPDATE {$catalog} SET active=? WHERE id=?")->execute([$active, $id]);
            auditLog('catalogo_rh_status_alterado', $catalog . ' ID ' . $id . '; ativo=' . $active);
            flash('Catálogo atualizado.');
        } elseif ($action === 'holiday') {
            $dateValue = (string)($_POST['holiday_date'] ?? '');
            $name = trim((string)($_POST['name'] ?? ''));
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
            if (!$date || $date->format('Y-m-d') !== $dateValue || $name === '' || mb_strlen($name) > 120) {
                throw new RuntimeException('Informe uma data e descrição válidas para o feriado.');
            }
            $pdo->prepare('INSERT INTO company_holidays(holiday_date,name,created_by,created_at) VALUES(?,?,?,NOW())')
                ->execute([$dateValue, $name, (int)currentAdmin()['id']]);
            auditLog('feriado_cadastrado', $dateValue . '; ' . $name);
            flash('Feriado cadastrado; a escala automática será suspensa nessa data.');
        } elseif ($action === 'holiday_status') {
            $holidayId = (int)($_POST['holiday_id'] ?? 0);
            $active = (int)($_POST['active'] ?? -1);
            if ($holidayId < 1 || !in_array($active, [0, 1], true)) throw new RuntimeException('Feriado inválido.');
            $pdo->prepare('UPDATE company_holidays SET active=? WHERE id=?')->execute([$active, $holidayId]);
            auditLog('feriado_status_alterado', 'Feriado ID ' . $holidayId . '; ativo=' . $active);
            flash('Feriado atualizado.');
        } elseif ($action === 'assign_org') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $departmentId = (int)($_POST['department_id'] ?? 0);
            $positionId = (int)($_POST['position_id'] ?? 0);
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT id,department,job_title,cbo FROM employees WHERE id=? FOR UPDATE');
            $find->execute([$employeeId]);
            $original = $find->fetch();
            if (!$original) throw new RuntimeException('Funcionário não encontrado.');
            if ($departmentId > 0) {
                $find = $pdo->prepare('SELECT name FROM hr_departments WHERE id=? AND active=1');
                $find->execute([$departmentId]);
                $departmentName = $find->fetchColumn();
                if ($departmentName === false) throw new RuntimeException('Departamento inválido.');
            } else $departmentName = null;
            if ($positionId > 0) {
                $find = $pdo->prepare('SELECT name,cbo FROM hr_positions WHERE id=? AND active=1');
                $find->execute([$positionId]);
                $position = $find->fetch();
                if (!$position) throw new RuntimeException('Cargo inválido.');
            } else $position = null;
            $pdo->prepare('UPDATE employees SET department_id=?,position_id=?,department=?,job_title=?,cbo=? WHERE id=?')
                ->execute([
                    $departmentId ?: null, $positionId ?: null, $departmentName,
                    $position['name'] ?? null, $position['cbo'] ?? null, $employeeId,
                ]);
            if (($original['department'] ?? '') !== ($departmentName ?? '') || ($original['job_title'] ?? '') !== ($position['name'] ?? '') || ($original['cbo'] ?? '') !== ($position['cbo'] ?? '')) {
                recordEmployeeHrEvent(
                    $pdo,
                    $employeeId,
                    'Mudanca_departamento',
                    date('Y-m-d'),
                    'Departamento e/ou cargo atualizados pelo RH.',
                    ['department' => $original['department'], 'job_title' => $original['job_title'], 'cbo' => $original['cbo']],
                    ['department' => $departmentName, 'job_title' => $position['name'] ?? null, 'cbo' => $position['cbo'] ?? null]
                );
            }
            auditLog('estrutura_organizacional_atualizada', 'Funcionário ID ' . $employeeId);
            $pdo->commit();
            flash('Lotação e cargo atualizados.');
        } elseif ($action === 'review_profile') {
            $requestId = (int)($_POST['request_id'] ?? 0);
            $decision = (string)($_POST['decision'] ?? '');
            if ($requestId < 1 || !in_array($decision, ['Aprovada', 'Rejeitada'], true)) throw new RuntimeException('Solicitação inválida.');
            $pdo->beginTransaction();
            $find = $pdo->prepare("SELECT id,employee_id,field_name,proposed_value,status FROM employee_profile_change_requests WHERE id=? FOR UPDATE");
            $find->execute([$requestId]);
            $request = $find->fetch();
            if (!$request || $request['status'] !== 'Pendente' || !isset($profileFields[$request['field_name']])) throw new RuntimeException('Solicitação não encontrada ou já revisada.');
            if ($decision === 'Aprovada') {
                $field = (string)$request['field_name'];
                $value = (string)($request['proposed_value'] ?? '');
                if ($field === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('O e-mail proposto não é válido.');
                $fieldLimits = ['phone' => 30, 'email' => 190, 'address_zip' => 12, 'address_street' => 160, 'address_number' => 20, 'address_complement' => 100, 'address_district' => 100, 'address_city' => 120, 'address_state' => 2];
                if (mb_strlen($value) > $fieldLimits[$field]) throw new RuntimeException('O valor proposto excede o limite do campo.');
                if ($field === 'phone' && (strlen(preg_replace('/\D+/', '', $value)) < 10 || strlen(preg_replace('/\D+/', '', $value)) > 15)) throw new RuntimeException('O telefone proposto não é válido.');
                if ($field === 'address_state' && $value !== '' && !in_array($value, ['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO'], true)) {
                    throw new RuntimeException('A UF proposta não é válida.');
                }
                $oldValue = $pdo->prepare("SELECT `$field` FROM employees WHERE id=?");
                $oldValue->execute([$request['employee_id']]);
                $before = $oldValue->fetchColumn();
                $pdo->prepare("UPDATE employees SET `$field`=? WHERE id=?")->execute([$value ?: null, $request['employee_id']]);
                recordEmployeeHrEvent(
                    $pdo,
                    (int)$request['employee_id'],
                    'Alteracao_contratual',
                    date('Y-m-d'),
                    'Solicitação de alteração cadastral aprovada pelo RH: ' . $profileFields[$field] . '.',
                    [$field => $before],
                    [$field => $value ?: null]
                );
            }
            $pdo->prepare('UPDATE employee_profile_change_requests SET status=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?')
                ->execute([$decision, (int)currentAdmin()['id'], $requestId]);
            auditLog('alteracao_cadastral_' . strtolower($decision), 'Solicitação ID ' . $requestId . '; funcionário ID ' . $request['employee_id']);
            $pdo->commit();
            flash('Solicitação ' . strtolower($decision) . '.');
        } elseif ($action === 'document_dates') {
            $documentId = (int)($_POST['document_id'] ?? 0);
            $issued = trim((string)($_POST['issued_on'] ?? ''));
            $expires = trim((string)($_POST['expires_on'] ?? ''));
            foreach ([$issued, $expires] as $dateValue) {
                if ($dateValue === '') continue;
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
                if (!$date || $date->format('Y-m-d') !== $dateValue) throw new RuntimeException('Data de documento inválida.');
            }
            if ($issued !== '' && $expires !== '' && $expires < $issued) throw new RuntimeException('A validade não pode ser anterior à emissão.');
            $findDocument = $pdo->prepare('SELECT id FROM employee_documents WHERE id=?');
            $findDocument->execute([$documentId]);
            if (!$findDocument->fetchColumn()) throw new RuntimeException('Documento não encontrado.');
            $pdo->prepare('UPDATE employee_documents SET issued_on=?,expires_on=? WHERE id=?')
                ->execute([$issued ?: null, $expires ?: null, $documentId]);
            auditLog('validade_documento_atualizada', 'Documento ID ' . $documentId);
            flash('Datas do documento atualizadas.');
        } elseif ($action === 'add_event') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $type = (string)($_POST['event_type'] ?? '');
            $effective = (string)($_POST['effective_on'] ?? '');
            $summary = trim((string)($_POST['summary'] ?? ''));
            $allowed = ['Admissao','Alteracao_contratual','Promocao','Mudanca_departamento','Afastamento','Retorno','Desligamento','Recontratacao','Outro'];
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $effective);
            if ($employeeId < 1 || !in_array($type, $allowed, true) || !$date || $date->format('Y-m-d') !== $effective || $summary === '' || mb_strlen($summary) > 500) throw new RuntimeException('Confira funcionário, evento, data e descrição.');
            $pdo->prepare('INSERT INTO employee_hr_events(employee_id,event_type,effective_on,summary,created_by,created_at) VALUES(?,?,?,?,?,NOW())')
                ->execute([$employeeId, $type, $effective, $summary, (int)currentAdmin()['id']]);
            auditLog('evento_historico_funcionario_criado', 'Funcionário ID ' . $employeeId . '; ' . $type);
            flash('Evento registrado no histórico.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    $target = $action === 'document_dates' ? 'hr_admin.php#documentos' : ($action === 'review_profile' ? 'hr_admin.php#alteracoes' : ($action === 'add_event' ? 'hr_admin.php#historico' : 'hr_admin.php'));
    header('Location: ' . $target);
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$departments = $pdo->query('SELECT id,name,active FROM hr_departments ORDER BY name')->fetchAll();
$positions = $pdo->query('SELECT id,name,cbo,active FROM hr_positions ORDER BY name,cbo')->fetchAll();
$employees = $pdo->query('SELECT id,name,department,job_title,department_id,position_id FROM employees ORDER BY name')->fetchAll();
$changes = $pdo->query("SELECT c.*,e.name FROM employee_profile_change_requests c JOIN employees e ON e.id=c.employee_id WHERE c.status='Pendente' ORDER BY c.created_at")->fetchAll();
$events = $pdo->query('SELECT h.*,e.name,a.username FROM employee_hr_events h JOIN employees e ON e.id=h.employee_id LEFT JOIN admins a ON a.id=h.created_by ORDER BY h.effective_on DESC,h.id DESC LIMIT 200')->fetchAll();
$documents = $pdo->query('SELECT d.id,d.document_type,d.issued_on,d.expires_on,d.uploaded_at,e.name FROM employee_documents d JOIN employees e ON e.id=d.employee_id ORDER BY (d.expires_on IS NULL),d.expires_on LIMIT 300')->fetchAll();
$holidays = $pdo->query('SELECT id,holiday_date,name,active FROM company_holidays ORDER BY holiday_date DESC LIMIT 100')->fetchAll();
$today = date('Y-m-d');
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Administração de RH · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><script defer src="app.js"></script></head><body>
<header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>ADMINISTRAÇÃO DE RH</small></span></a><nav><a href="index.php">Painel</a><a href="leaves.php">Ausências</a><a href="timesheets.php">Jornada</a><a href="payroll.php">Folha</a><a href="documents.php">Checklist</a><a href="#feriados">Feriados</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header>
<main class="container"><section class="welcome"><div><p class="eyebrow">CADASTROS, HISTÓRICO E GOVERNANÇA</p><h1>Administração de RH</h1><p class="muted">Gerencie a estrutura, revise alterações solicitadas e acompanhe eventos e documentos a vencer.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<section class="panel"><div class="section-head"><div><p class="eyebrow">ESTRUTURA</p><h2>Departamentos e cargos</h2></div></div><div class="hr-admin-grid"><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="department"><label>Novo departamento<input name="name" maxlength="100" required></label><button class="button secondary">Cadastrar</button></form><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="position"><label>Novo cargo<input name="name" maxlength="120" required></label><label>CBO<input name="cbo" inputmode="numeric" pattern="[0-9]{4,6}" maxlength="6"></label><button class="button secondary">Cadastrar</button></form></div>
<div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Departamento</th><th>Cargo</th><th>Atualizar vínculo</th></tr></thead><tbody><?php foreach ($employees as $employee): ?><tr><td><?=e($employee['name'])?></td><td><?=e($employee['department'] ?? '—')?></td><td><?=e($employee['job_title'] ?? '—')?></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="assign_org"><input type="hidden" name="employee_id" value="<?=(int)$employee['id']?>"><select name="department_id"><option value="0">Sem departamento</option><?php foreach ($departments as $department): if (!(int)$department['active']) continue; ?><option value="<?=(int)$department['id']?>" <?=(int)$employee['department_id']===(int)$department['id']?'selected':''?>><?=e($department['name'])?></option><?php endforeach; ?></select><select name="position_id"><option value="0">Sem cargo</option><?php foreach ($positions as $position): if (!(int)$position['active']) continue; ?><option value="<?=(int)$position['id']?>" <?=(int)$employee['position_id']===(int)$position['id']?'selected':''?>><?=e($position['name'])?><?=!empty($position['cbo'])?' · CBO '.e($position['cbo']):''?></option><?php endforeach; ?></select><button class="button small secondary">Salvar</button></form></td></tr><?php endforeach; ?></tbody></table></div>
<div class="hr-catalogs"><?php foreach ([['hr_departments',$departments],['hr_positions',$positions]] as [$table,$items]): ?><ul><?php foreach ($items as $item): ?><li><?=e($item['name'])?><?=isset($item['cbo'])&&$item['cbo']?' · CBO '.e($item['cbo']):''?> · <?=((int)$item['active'])?'Ativo':'Inativo'?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="catalog_status"><input type="hidden" name="catalog" value="<?=e($table)?>"><input type="hidden" name="id" value="<?=(int)$item['id']?>"><input type="hidden" name="active" value="<?=((int)$item['active'])?0:1?>"><button class="button small secondary"><?=((int)$item['active'])?'Desativar':'Ativar'?></button></form></li><?php endforeach; ?></ul><?php endforeach; ?></div></section>
<section class="panel" id="feriados"><div class="section-head"><div><p class="eyebrow">CALENDÁRIO DA EMPRESA</p><h2>Feriados e datas sem escala automática</h2><p class="muted">O calendário é único para esta instalação; revise feriados estaduais, municipais e acordos aplicáveis.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="holiday"><label>Data<input type="date" name="holiday_date" required></label><label>Descrição<input name="name" maxlength="120" required></label><button class="button secondary">Adicionar feriado</button></form><div class="table-wrap"><table><thead><tr><th>Data</th><th>Descrição</th><th>Status</th><th></th></tr></thead><tbody><?php if (!$holidays): ?><tr><td colspan="4" class="empty">Nenhum feriado cadastrado.</td></tr><?php endif; foreach ($holidays as $holiday): ?><tr><td><?=e(date('d/m/Y',strtotime($holiday['holiday_date'])))?></td><td><?=e($holiday['name'])?></td><td><?=(int)$holiday['active']?'Ativo':'Inativo'?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="holiday_status"><input type="hidden" name="holiday_id" value="<?=(int)$holiday['id']?>"><input type="hidden" name="active" value="<?=(int)$holiday['active']?0:1?>"><button class="button small secondary"><?=(int)$holiday['active']?'Desativar':'Ativar'?></button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel" id="alteracoes"><div class="section-head"><div><p class="eyebrow">AUTOSSERVIÇO</p><h2>Alterações cadastrais aguardando RH</h2></div></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Campo</th><th>Valor proposto</th><th>Solicitado</th><th></th></tr></thead><tbody><?php if (!$changes): ?><tr><td colspan="5" class="empty">Nenhuma alteração aguardando.</td></tr><?php endif; foreach ($changes as $change): ?><tr><td><?=e($change['name'])?></td><td><?=e($profileFields[$change['field_name']] ?? $change['field_name'])?></td><td><?=e($change['proposed_value'] ?? '—')?></td><td><?=e($change['created_at'])?></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="review_profile"><input type="hidden" name="request_id" value="<?=(int)$change['id']?>"><button class="button small primary" name="decision" value="Aprovada">Aprovar</button><button class="button small secondary" name="decision" value="Rejeitada">Rejeitar</button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel" id="documentos"><div class="section-head"><div><p class="eyebrow">PRAZOS DE DOCUMENTOS</p><h2>Validades e vencimentos</h2></div></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Documento</th><th>Emissão</th><th>Validade</th><th>Prazo</th><th>Atualizar</th></tr></thead><tbody><?php if (!$documents): ?><tr><td colspan="6" class="empty">Nenhum arquivo anexado.</td></tr><?php endif; foreach ($documents as $document): $daysLeft = $document['expires_on'] ? (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($document['expires_on']))->format('%r%a') : null; ?><tr><td><?=e($document['name'])?></td><td><?=e($document['document_type'])?></td><td><?=e($document['issued_on'] ?? '—')?></td><td><?=e($document['expires_on'] ?? '—')?></td><td><?=$daysLeft===null?'Sem validade':($daysLeft<0?'Vencido há '.abs($daysLeft).' dias':($daysLeft<=60?'Vence em '.$daysLeft.' dias':'Válido'))?></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="document_dates"><input type="hidden" name="document_id" value="<?=(int)$document['id']?>"><input type="date" name="issued_on" value="<?=e($document['issued_on'] ?? '')?>"><input type="date" name="expires_on" value="<?=e($document['expires_on'] ?? '')?>"><button class="button small secondary">Salvar</button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel" id="historico"><div class="section-head"><div><p class="eyebrow">AUDITORIA DO VÍNCULO</p><h2>Eventos de funcionários</h2></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="add_event"><label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label><label>Evento<select name="event_type"><?php foreach (['Admissao','Alteracao_contratual','Promocao','Mudanca_departamento','Afastamento','Retorno','Desligamento','Recontratacao','Outro'] as $type): ?><option value="<?=e($type)?>"><?=e(str_replace('_',' ',$type))?></option><?php endforeach; ?></select></label><label>Data efetiva<input type="date" name="effective_on" required value="<?=$today?>"></label><label>Descrição<input name="summary" maxlength="500" required></label><button class="button secondary">Registrar evento</button></form><div class="table-wrap"><table><thead><tr><th>Data efetiva</th><th>Funcionário</th><th>Evento</th><th>Descrição</th><th>Registrado por</th></tr></thead><tbody><?php if (!$events): ?><tr><td colspan="5" class="empty">Nenhum evento registrado.</td></tr><?php endif; foreach ($events as $event): ?><tr><td><?=e(date('d/m/Y',strtotime($event['effective_on'])))?></td><td><?=e($event['name'])?></td><td><?=e(str_replace('_',' ',$event['event_type']))?></td><td><?=e($event['summary'])?></td><td><?=e($event['username'] ?? 'Sistema')?></td></tr><?php endforeach; ?></tbody></table></div></section>
</main></body></html>
