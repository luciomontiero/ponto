<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        if (($_POST['action'] ?? '') !== 'update') throw new RuntimeException('Ação inválida.');
        $employeeId = (int)($_POST['employee_id'] ?? 0);
        $type = (string)($_POST['document_type'] ?? '');
        $status = (string)($_POST['status'] ?? '');
        if ($employeeId < 1 || !isset(employeeDocumentTypes()[$type])) throw new RuntimeException('Selecione um funcionário e um documento válidos.');
        if (!in_array($status, ['Pendente','Recebido','Validado','Nao_aplicavel'], true)) throw new RuntimeException('Status de documento inválido.');
        if (!employeeDocumentTypes()[$type]['conditional'] && $status === 'Nao_aplicavel') throw new RuntimeException('Este documento está marcado como obrigatório.');
        $exists = $pdo->prepare('SELECT id FROM employees WHERE id=?');
        $exists->execute([$employeeId]);
        if (!$exists->fetchColumn()) throw new RuntimeException('Funcionário não encontrado.');
        ensureEmployeeDocumentChecklist($pdo, $employeeId);
        $stmt = $pdo->prepare('UPDATE employee_document_checklist SET status=?,updated_by=?,updated_at=NOW() WHERE employee_id=? AND document_type=?');
        $stmt->execute([$status, (int)currentAdmin()['id'], $employeeId, $type]);
        auditLog('checklist_documento_atualizado', 'Funcionário ID ' . $employeeId . '; tipo ' . $type . '; status ' . $status);
        flash('Checklist atualizado. Nenhum arquivo ou conteúdo do documento foi armazenado.');
    } catch (Throwable $error) {
        flash($error->getMessage(), 'error');
    }
    header('Location: documents.php?employee_id=' . (int)($_POST['employee_id'] ?? 0));
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$employees = $pdo->query('SELECT id,name FROM employees ORDER BY name')->fetchAll();
$employeeId = (int)($_GET['employee_id'] ?? 0);
$selectedEmployee = null;
$documents = [];
if ($employeeId > 0) {
    $find = $pdo->prepare('SELECT id,name FROM employees WHERE id=?');
    $find->execute([$employeeId]);
    $selectedEmployee = $find->fetch();
    if ($selectedEmployee) {
        ensureEmployeeDocumentChecklist($pdo, $employeeId);
        $stmt = $pdo->prepare('SELECT document_type,status FROM employee_document_checklist WHERE employee_id=?');
        $stmt->execute([$employeeId]);
        foreach ($stmt->fetchAll() as $row) $documents[$row['document_type']] = $row['status'];
    }
}
$documentTypes = employeeDocumentTypes();
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Checklist de documentos · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"></head><body><header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>CHECKLIST RH</small></span></a><nav><a href="index.php">Painel RH</a><a href="appointments.php">Agendamentos</a><a href="supervisors.php">Supervisores</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header><main class="container"><section class="welcome"><div><p class="eyebrow">DADOS RESTRITOS AO RH</p><h1>Documentos do funcionário</h1><p class="muted">Os arquivos enviados ficam em armazenamento privado, fora da pasta pública, e podem ser acessados somente pelo RH. Defina e comunique a política de retenção da empresa.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<section class="panel"><form method="get" class="form-grid"><label>Funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee): ?><option value="<?=(int)$employee['id']?>" <?=$employeeId === (int)$employee['id'] ? 'selected' : ''?>><?=e($employee['name'])?></option><?php endforeach; ?></select></label><button class="button primary align-end">Abrir checklist</button></form></section>
<?php if ($selectedEmployee): ?><section class="panel"><div class="section-head"><div><p class="eyebrow">CHECKLIST</p><h2><?=e($selectedEmployee['name'])?></h2><p class="muted">Para documentos condicionais, marque “Pendente” quando aplicável; caso contrário, mantenha “Não se aplica”.</p></div><a class="button secondary" href="employee.php?id=<?=$employeeId?>">Abrir ficha e arquivos</a></div><div class="table-wrap"><table><thead><tr><th>Documento</th><th>Aplicabilidade</th><th>Status</th><th></th></tr></thead><tbody><?php foreach ($documentTypes as $type => $document): ?><tr><td><?=e($document['label'])?></td><td><?=!$document['conditional'] ? 'Obrigatório' : 'Condicional'?></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="update"><input type="hidden" name="employee_id" value="<?=$employeeId?>"><input type="hidden" name="document_type" value="<?=e($type)?>"><select name="status"><option value="Pendente" <?=($documents[$type] ?? '') === 'Pendente' ? 'selected' : ''?>>Pendente</option><option value="Recebido" <?=($documents[$type] ?? '') === 'Recebido' ? 'selected' : ''?>>Recebido</option><option value="Validado" <?=($documents[$type] ?? '') === 'Validado' ? 'selected' : ''?>>Validado</option><?php if ($document['conditional']): ?><option value="Nao_aplicavel" <?=($documents[$type] ?? '') === 'Nao_aplicavel' ? 'selected' : ''?>>Não se aplica</option><?php endif; ?></select><button class="button small secondary">Salvar</button></form></td><td></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
</main></body></html>
