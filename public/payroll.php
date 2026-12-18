<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
$recalculateEntry = static function (int $entryId) use ($pdo): void {
    $sums = $pdo->prepare("SELECT
        COALESCE(SUM(CASE WHEN item_type='Provento' THEN amount ELSE 0 END),0) AS gross,
        COALESCE(SUM(CASE WHEN item_type='Desconto' THEN amount ELSE 0 END),0) AS deductions
        FROM payroll_items WHERE payroll_entry_id=?");
    $sums->execute([$entryId]);
    $total = $sums->fetch();
    $gross = (float)$total['gross'];
    $deductions = (float)$total['deductions'];
    $pdo->prepare('UPDATE payroll_entries SET gross_amount=?,deduction_amount=?,net_amount=? WHERE id=?')
        ->execute([number_format($gross, 2, '.', ''), number_format($deductions, 2, '.', ''), number_format($gross - $deductions, 2, '.', ''), $entryId]);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $periodId = (int)($_POST['period_id'] ?? 0);
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'create_period') {
            $name = trim((string)($_POST['name'] ?? ''));
            $from = (string)($_POST['period_start'] ?? '');
            $to = (string)($_POST['period_end'] ?? '');
            $paymentDate = trim((string)($_POST['payment_date'] ?? ''));
            foreach ([$from, $to] as $dateValue) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
                if (!$date || $date->format('Y-m-d') !== $dateValue) throw new RuntimeException('Informe datas válidas para a competência.');
            }
            if ($name === '' || mb_strlen($name) > 100 || $to < $from) throw new RuntimeException('Informe nome e período válidos.');
            if ($paymentDate !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
                if (!$date || $date->format('Y-m-d') !== $paymentDate) throw new RuntimeException('Data de pagamento inválida.');
            }
            $overlap = $pdo->prepare("SELECT id FROM payroll_periods WHERE status<>'Cancelada' AND period_start<=? AND period_end>=? LIMIT 1");
            $overlap->execute([$to, $from]);
            if ($overlap->fetchColumn()) throw new RuntimeException('Já existe uma folha ativa que sobrepõe esse período.');
            $pdo->prepare("INSERT INTO payroll_periods(name,period_start,period_end,payment_date,status,created_by,created_at) VALUES(?,?,?,?,'Rascunho',?,NOW())")
                ->execute([$name, $from, $to, $paymentDate ?: null, (int)currentAdmin()['id']]);
            $periodId = (int)$pdo->lastInsertId();
            auditLog('folha_criada', 'Folha ID ' . $periodId);
            flash('Competência criada como rascunho.');
        } elseif ($action === 'add_employee') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $period = $pdo->prepare("SELECT id,status FROM payroll_periods WHERE id=? FOR UPDATE");
            $pdo->beginTransaction();
            $period->execute([$periodId]);
            $periodRow = $period->fetch();
            if (!$periodRow || $periodRow['status'] !== 'Rascunho') throw new RuntimeException('A folha não está aberta para edição.');
            $find = $pdo->prepare('SELECT id,name,cpf,base_salary FROM employees WHERE id=?');
            $find->execute([$employeeId]);
            $employee = $find->fetch();
            if (!$employee) throw new RuntimeException('Funcionário não encontrado.');
            $insert = $pdo->prepare('INSERT INTO payroll_entries(payroll_period_id,employee_id,employee_name,cpf,base_salary,created_at) VALUES(?,?,?,?,?,NOW())');
            $insert->execute([$periodId, $employeeId, $employee['name'], $employee['cpf'], number_format((float)($employee['base_salary'] ?? 0), 2, '.', '')]);
            $entryId = (int)$pdo->lastInsertId();
            if ((float)($employee['base_salary'] ?? 0) > 0) {
                $pdo->prepare("INSERT INTO payroll_items(payroll_entry_id,item_type,code,description,quantity,amount,created_at) VALUES(?,'Provento','SALARIO_BASE','Salário base informado — conferir proporcionalidade',1,?,NOW())")
                    ->execute([$entryId, number_format((float)$employee['base_salary'], 2, '.', '')]);
            }
            $recalculateEntry($entryId);
            auditLog('funcionario_adicionado_a_folha', 'Folha ID ' . $periodId . '; funcionário ID ' . $employeeId);
            $pdo->commit();
            flash('Funcionário adicionado. Revise salário, proporcionalidade e verbas antes de aprovar.');
        } elseif ($action === 'add_item') {
            $entryId = (int)($_POST['entry_id'] ?? 0);
            $type = (string)($_POST['item_type'] ?? '');
            $description = trim((string)($_POST['description'] ?? ''));
            $code = trim((string)($_POST['code'] ?? ''));
            $amountInput = str_replace(',', '.', trim((string)($_POST['amount'] ?? '')));
            if (!in_array($type, ['Provento', 'Desconto'], true) || $description === '' || mb_strlen($description) > 160 || !is_numeric($amountInput) || (float)$amountInput <= 0 || (float)$amountInput > 9999999999) {
                throw new RuntimeException('Confira tipo, descrição e valor da verba.');
            }
            $pdo->beginTransaction();
            $entry = $pdo->prepare('SELECT e.id,e.payroll_period_id,p.status FROM payroll_entries e JOIN payroll_periods p ON p.id=e.payroll_period_id WHERE e.id=? FOR UPDATE');
            $entry->execute([$entryId]);
            $entryRow = $entry->fetch();
            if (!$entryRow || $entryRow['status'] !== 'Rascunho') throw new RuntimeException('A folha não está aberta para edição.');
            $pdo->prepare('INSERT INTO payroll_items(payroll_entry_id,item_type,code,description,amount,created_at) VALUES(?,?,?,?,?,NOW())')
                ->execute([$entryId, $type, $code ?: null, $description, number_format((float)$amountInput, 2, '.', '')]);
            $recalculateEntry($entryId);
            auditLog('verba_folha_adicionada', 'Folha ID ' . $entryRow['payroll_period_id'] . '; funcionário ID do lançamento ' . $entryId);
            $periodId = (int)$entryRow['payroll_period_id'];
            $pdo->commit();
            flash('Verba adicionada e totais recalculados.');
        } elseif ($action === 'delete_item') {
            $itemId = (int)($_POST['item_id'] ?? 0);
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT i.id,i.payroll_entry_id,e.payroll_period_id,p.status FROM payroll_items i JOIN payroll_entries e ON e.id=i.payroll_entry_id JOIN payroll_periods p ON p.id=e.payroll_period_id WHERE i.id=? FOR UPDATE');
            $find->execute([$itemId]);
            $item = $find->fetch();
            if (!$item || $item['status'] !== 'Rascunho') throw new RuntimeException('Verba não encontrada ou folha bloqueada.');
            $pdo->prepare('DELETE FROM payroll_items WHERE id=?')->execute([$itemId]);
            $recalculateEntry((int)$item['payroll_entry_id']);
            $periodId = (int)$item['payroll_period_id'];
            auditLog('verba_folha_removida', 'Verba ID ' . $itemId . '; folha ID ' . $periodId);
            $pdo->commit();
            flash('Verba removida e totais recalculados.');
        } elseif ($action === 'remove_employee') {
            $entryId = (int)($_POST['entry_id'] ?? 0);
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT e.id,e.payroll_period_id,p.status FROM payroll_entries e JOIN payroll_periods p ON p.id=e.payroll_period_id WHERE e.id=? FOR UPDATE');
            $find->execute([$entryId]);
            $entry = $find->fetch();
            if (!$entry || $entry['status'] !== 'Rascunho') throw new RuntimeException('O lançamento não existe ou a folha está bloqueada.');
            $pdo->prepare('DELETE FROM payroll_items WHERE payroll_entry_id=?')->execute([$entryId]);
            $pdo->prepare('DELETE FROM payroll_entries WHERE id=?')->execute([$entryId]);
            $periodId = (int)$entry['payroll_period_id'];
            auditLog('funcionario_removido_da_folha', 'Lançamento ID ' . $entryId . '; folha ID ' . $periodId);
            $pdo->commit();
            flash('Funcionário removido do rascunho da folha.');
        } elseif ($action === 'transition') {
            $next = (string)($_POST['next_status'] ?? '');
            $allowedTransitions = ['Revisao', 'Rascunho', 'Aprovada', 'Paga', 'Cancelada'];
            if (!in_array($next, $allowedTransitions, true) || $periodId < 1) throw new RuntimeException('Transição inválida.');
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT id,status FROM payroll_periods WHERE id=? FOR UPDATE');
            $find->execute([$periodId]);
            $period = $find->fetch();
            if (!$period) throw new RuntimeException('Folha não encontrada.');
            $current = $period['status'];
            if ($next === 'Revisao' && $current === 'Rascunho') {
                $count = $pdo->prepare('SELECT COUNT(*) FROM payroll_entries WHERE payroll_period_id=?');
                $count->execute([$periodId]);
                if ((int)$count->fetchColumn() === 0) throw new RuntimeException('Adicione ao menos um funcionário antes de enviar para revisão.');
                $negative = $pdo->prepare('SELECT COUNT(*) FROM payroll_entries WHERE payroll_period_id=? AND net_amount<0');
                $negative->execute([$periodId]);
                if ((int)$negative->fetchColumn() > 0) throw new RuntimeException('Há lançamentos com líquido negativo; corrija antes da revisão.');
                $pdo->prepare("UPDATE payroll_periods SET status='Revisao' WHERE id=?")->execute([$periodId]);
            } elseif ($next === 'Rascunho' && $current === 'Revisao') {
                $pdo->prepare("UPDATE payroll_periods SET status='Rascunho' WHERE id=?")->execute([$periodId]);
            } elseif ($next === 'Aprovada' && $current === 'Revisao') {
                $pdo->prepare("UPDATE payroll_periods SET status='Aprovada',approved_by=?,approved_at=NOW() WHERE id=?")
                    ->execute([(int)currentAdmin()['id'], $periodId]);
            } elseif ($next === 'Paga' && $current === 'Aprovada') {
                $pdo->prepare("UPDATE payroll_periods SET status='Paga',payment_date=COALESCE(payment_date,CURDATE()),paid_at=NOW() WHERE id=?")->execute([$periodId]);
            } elseif ($next === 'Cancelada' && in_array($current, ['Rascunho', 'Revisao'], true)) {
                $pdo->prepare("UPDATE payroll_periods SET status='Cancelada' WHERE id=?")->execute([$periodId]);
            } else {
                throw new RuntimeException('Esta transição de status não é permitida.');
            }
            auditLog('status_folha_alterado', 'Folha ID ' . $periodId . '; ' . $current . ' -> ' . $next);
            $pdo->commit();
            flash('Status da folha atualizado.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    }
    header('Location: payroll.php' . ($periodId > 0 ? '?id=' . $periodId : ''));
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$periods = $pdo->query('SELECT p.*,a.username AS approver FROM payroll_periods p LEFT JOIN admins a ON a.id=p.approved_by ORDER BY p.period_start DESC,p.id DESC')->fetchAll();
$periodId = (int)($_GET['id'] ?? ($periods[0]['id'] ?? 0));
$selectedPeriod = null;
$entries = [];
$employees = [];
if ($periodId > 0) {
    $find = $pdo->prepare('SELECT * FROM payroll_periods WHERE id=?');
    $find->execute([$periodId]);
    $selectedPeriod = $find->fetch() ?: null;
    if ($selectedPeriod) {
        $findEntries = $pdo->prepare('SELECT e.*,emp.name AS current_name FROM payroll_entries e JOIN employees emp ON emp.id=e.employee_id WHERE e.payroll_period_id=? ORDER BY e.employee_name');
        $findEntries->execute([$periodId]);
        $entries = $findEntries->fetchAll();
        foreach ($entries as &$entry) {
            $findItems = $pdo->prepare('SELECT * FROM payroll_items WHERE payroll_entry_id=? ORDER BY id');
            $findItems->execute([(int)$entry['id']]);
            $entry['items'] = $findItems->fetchAll();
        }
        unset($entry);
        $employees = $pdo->query('SELECT id,name FROM employees ORDER BY name')->fetchAll();
    }
}
$export = (string)($_GET['export'] ?? '');
if ($selectedPeriod && $export === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="folha-' . (int)$periodId . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Competência','Funcionário','CPF','Tipo','Código','Descrição','Quantidade','Valor'], ';');
    $safeCsv = static function (mixed $value): string {
        $value = (string)$value;
        return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
    };
    foreach ($entries as $entry) {
        foreach ($entry['items'] as $item) {
            fputcsv($out, array_map($safeCsv, [
                $selectedPeriod['name'], $entry['employee_name'], $entry['cpf'] ?? '',
                $item['item_type'], $item['code'] ?? '', $item['description'],
                $item['quantity'] ?? '', number_format((float)$item['amount'], 2, '.', ''),
            ]), ';');
        }
    }
    fclose($out);
    exit;
}
$totals = ['gross' => 0.0, 'deductions' => 0.0, 'net' => 0.0];
foreach ($entries as $entry) {
    $totals['gross'] += (float)$entry['gross_amount'];
    $totals['deductions'] += (float)$entry['deduction_amount'];
    $totals['net'] += (float)$entry['net_amount'];
}
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Folha interna · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><script defer src="app.js"></script></head><body>
<header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>FOLHA INTERNA</small></span></a><nav><a href="index.php">Painel RH</a><a href="timesheets.php">Jornada</a><a href="leaves.php">Ausências</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header>
<main class="container"><section class="welcome"><div><p class="eyebrow">PROCESSAMENTO INTERNO</p><h1>Folha de pagamento</h1><p class="muted">Lançamentos e totais são registrados com trilha de auditoria. INSS, IRRF, FGTS, encargos e proporcionalidade não são calculados automaticamente; valide cada verba com a contabilidade antes de aprovar.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<section class="panel"><div class="section-head"><div><p class="eyebrow">COMPETÊNCIAS</p><h2>Criar uma folha</h2></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="create_period"><label>Nome/competência<input name="name" maxlength="100" required placeholder="Ex.: Dezembro 2026"></label><label>Início<input type="date" name="period_start" required></label><label>Fim<input type="date" name="period_end" required></label><label>Pagamento previsto<input type="date" name="payment_date"></label><button class="button primary">Criar rascunho</button></form></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">HISTÓRICO</p><h2>Folhas registradas</h2></div></div><div class="table-wrap"><table><thead><tr><th>Competência</th><th>Período</th><th>Pagamento</th><th>Status</th><th></th></tr></thead><tbody><?php if (!$periods): ?><tr><td colspan="5" class="empty">Nenhuma folha criada.</td></tr><?php endif; foreach ($periods as $period): ?><tr><td><?=e($period['name'])?></td><td><?=e(date('d/m/Y',strtotime($period['period_start'])))?>–<?=e(date('d/m/Y',strtotime($period['period_end'])))?></td><td><?=e($period['payment_date'] ? date('d/m/Y',strtotime($period['payment_date'])) : '—')?></td><td><?=e($period['status'])?></td><td><a class="button small secondary" href="payroll.php?id=<?=(int)$period['id']?>">Abrir</a></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php if ($selectedPeriod): ?><section class="panel"><div class="section-head"><div><p class="eyebrow"><?=e($selectedPeriod['status'])?></p><h2><?=e($selectedPeriod['name'])?></h2><p class="muted">Período <?=e(date('d/m/Y',strtotime($selectedPeriod['period_start'])))?> a <?=e(date('d/m/Y',strtotime($selectedPeriod['period_end'])))?> · Bruto R$ <?=number_format($totals['gross'],2,',','.')?> · Descontos R$ <?=number_format($totals['deductions'],2,',','.')?> · Líquido R$ <?=number_format($totals['net'],2,',','.')?></p></div><a class="button secondary" href="payroll.php?id=<?=$periodId?>&amp;export=csv">Exportar itens CSV</a></div>
<?php if ($selectedPeriod['status'] === 'Rascunho'): ?><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="add_employee"><input type="hidden" name="period_id" value="<?=$periodId?>"><label>Adicionar funcionário<select name="employee_id" required><option value="">Selecione</option><?php foreach ($employees as $employee): ?><option value="<?=(int)$employee['id']?>"><?=e($employee['name'])?></option><?php endforeach; ?></select></label><button class="button secondary">Adicionar com salário-base</button></form><?php endif; ?>
<div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>Base snapshot</th><th>Proventos</th><th>Descontos</th><th>Líquido</th><th>Verbas / ações</th></tr></thead><tbody><?php if (!$entries): ?><tr><td colspan="6" class="empty">Adicione funcionários ao rascunho.</td></tr><?php endif; foreach ($entries as $entry): ?><tr><td><?=e($entry['employee_name'])?> <small><?=e($entry['cpf'] ?? '')?></small></td><td>R$ <?=number_format((float)$entry['base_salary'],2,',','.')?></td><td>R$ <?=number_format((float)$entry['gross_amount'],2,',','.')?></td><td>R$ <?=number_format((float)$entry['deduction_amount'],2,',','.')?></td><td><strong>R$ <?=number_format((float)$entry['net_amount'],2,',','.')?></strong></td><td>
<ul class="payroll-items"><?php foreach ($entry['items'] as $item): ?><li><?=e($item['item_type'])?> · <?=e($item['description'])?>: R$ <?=number_format((float)$item['amount'],2,',','.')?><?php if ($selectedPeriod['status'] === 'Rascunho'): ?> <form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="delete_item"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>"><button class="button small secondary">Remover</button></form><?php endif; ?></li><?php endforeach; ?></ul>
<?php if ($selectedPeriod['status'] === 'Rascunho'): ?><form method="post" class="payroll-item-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="add_item"><input type="hidden" name="period_id" value="<?=$periodId?>"><input type="hidden" name="entry_id" value="<?=(int)$entry['id']?>"><select name="item_type"><option>Provento</option><option>Desconto</option></select><input name="description" maxlength="160" placeholder="Descrição" required><input name="code" maxlength="40" placeholder="Código (opcional)"><input name="amount" type="number" step="0.01" min="0.01" required placeholder="Valor"><button class="button small secondary">Lançar verba</button></form><form method="post" data-confirm="Remover este funcionário do rascunho e excluir seus lançamentos?"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="remove_employee"><input type="hidden" name="entry_id" value="<?=(int)$entry['id']?>"><button class="button small secondary">Remover funcionário</button></form><?php endif; ?>
</td></tr><?php endforeach; ?></tbody></table></div>
<div class="profile-actions"><?php if ($selectedPeriod['status'] === 'Rascunho'): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="transition"><input type="hidden" name="next_status" value="Revisao"><input type="hidden" name="period_id" value="<?=$periodId?>"><button class="button primary">Enviar para revisão</button></form><form method="post" data-confirm="Cancelar este rascunho?"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="transition"><input type="hidden" name="next_status" value="Cancelada"><input type="hidden" name="period_id" value="<?=$periodId?>"><button class="button secondary">Cancelar folha</button></form><?php elseif ($selectedPeriod['status'] === 'Revisao'): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="transition"><input type="hidden" name="next_status" value="Rascunho"><input type="hidden" name="period_id" value="<?=$periodId?>"><button class="button secondary">Voltar ao rascunho</button></form><form method="post" data-confirm="Aprovar os totais desta folha? Revise todos os lançamentos antes."><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="transition"><input type="hidden" name="next_status" value="Aprovada"><input type="hidden" name="period_id" value="<?=$periodId?>"><button class="button primary">Aprovar folha</button></form><?php elseif ($selectedPeriod['status'] === 'Aprovada'): ?><form method="post" data-confirm="Confirmar que o pagamento desta folha foi realizado?"><input type="hidden" name="csrf" value="<?=e($csrf ?? csrfToken())?>"><input type="hidden" name="action" value="transition"><input type="hidden" name="next_status" value="Paga"><input type="hidden" name="period_id" value="<?=$periodId?>"><button class="button primary">Marcar como paga</button></form><?php endif; ?></div>
</section><?php endif; ?>
</main></body></html>
