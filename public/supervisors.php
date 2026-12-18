<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'create') {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $role = (string)($_POST['role'] ?? '');
            $phone = preg_replace('/\s+/', '', trim((string)($_POST['phone'] ?? '')));
            if (!preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $username)) throw new RuntimeException('O usuário deve ter de 3 a 80 caracteres: letras, números, ponto, traço ou sublinhado.');
            if (strlen($password) < 12) throw new RuntimeException('A senha deve ter no mínimo 12 caracteres.');
            if (!in_array($role, ['rh', 'supervisor'], true)) throw new RuntimeException('Selecione um perfil de acesso válido.');
            if ($phone !== '' && strlen(preg_replace('/\D+/', '', $phone)) < 10) throw new RuntimeException('Informe um telefone com DDI e DDD.');
            $existing = $pdo->prepare('SELECT id FROM admins WHERE username=?');
            $existing->execute([$username]);
            if ($existing->fetchColumn()) throw new RuntimeException('Já existe uma conta com esse nome de usuário.');
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('INSERT INTO admins(username,password_hash,phone,role) VALUES(?,?,?,?)');
                $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $phone ?: null, $role]);
                auditLog('conta_administrativa_criada', 'Conta ' . $username . '; perfil ' . $role);
                $pdo->commit();
            } catch (PDOException $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($error->getCode() === '23000') throw new RuntimeException('Já existe uma conta com esse nome de usuário.', 0, $error);
                throw $error;
            }
            flash($role === 'rh' ? 'Conta de RH criada.' : 'Conta de supervisor criada.');
        } elseif ($action === 'assign') {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $supervisorId = (int)($_POST['supervisor_id'] ?? 0);
            $employee = $pdo->prepare('SELECT id FROM employees WHERE id=?');
            $employee->execute([$employeeId]);
            if (!$employee->fetchColumn()) throw new RuntimeException('Funcionário não encontrado.');
            if ($supervisorId > 0) {
                $supervisor = $pdo->prepare("SELECT id FROM admins WHERE id=? AND role='supervisor'");
                $supervisor->execute([$supervisorId]);
                if (!$supervisor->fetchColumn()) throw new RuntimeException('Supervisor não encontrado.');
            }
            $pdo->prepare('UPDATE employees SET supervisor_id=? WHERE id=?')->execute([$supervisorId ?: null, $employeeId]);
            auditLog('supervisor_funcionario_associado', 'Funcionário ID ' . $employeeId . '; supervisor ID ' . ($supervisorId ?: 'nenhum'));
            flash('Associação atualizada.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (RuntimeException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash($error->getMessage(), 'error');
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Falha ao gerenciar contas e supervisores: ' . $error->getMessage());
        flash('Não foi possível concluir a operação. Confira os dados e tente novamente.', 'error');
    }
    header('Location: supervisors.php');
    exit;
}

$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$accounts = $pdo->query('SELECT id,username,role,phone,created_at FROM admins ORDER BY role,username')->fetchAll();
$supervisors = $pdo->query("SELECT id,username,phone FROM admins WHERE role='supervisor' ORDER BY username")->fetchAll();
$employees = $pdo->query('SELECT e.id,e.name,e.phone,e.supervisor_id,a.username AS supervisor_name FROM employees e LEFT JOIN admins a ON a.id=e.supervisor_id ORDER BY e.name')->fetchAll();
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Usuários e equipes · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"></head><body><header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>USUÁRIOS E EQUIPES</small></span></a><nav><a href="index.php">Painel RH</a><a href="appointments.php">Agendamentos</a><a href="documents.php">Documentos</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header><main class="container"><section class="welcome"><div><p class="eyebrow">ACESSO RESTRITO AO RH</p><h1>Usuários e equipes</h1><p class="muted">Crie contas para RH e supervisores. Associe cada funcionário ao supervisor responsável.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<section class="panel"><div class="section-head"><div><p class="eyebrow">NOVA CONTA</p><h2>Cadastrar usuário do sistema</h2><p class="muted">A senha inicial deve ter pelo menos 12 caracteres. Compartilhe-a diretamente com a pessoa.</p></div></div><form method="post" class="admin-account-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="create"><label>Usuário<input name="username" required minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}" autocomplete="off" autocapitalize="none"></label><label>Senha inicial<input type="password" name="password" required minlength="12" autocomplete="new-password"></label><label>Perfil<select name="role" required><option value="supervisor">Supervisor — equipe associada</option><option value="rh">RH — administrador</option></select></label><label>WhatsApp para relatórios (opcional)<input name="phone" placeholder="+55 11 99999-9999"></label><button class="button primary align-end" type="submit">Criar conta</button></form></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">CONTAS CADASTRADAS</p><h2>Usuários do sistema</h2></div></div><div class="table-wrap"><table><thead><tr><th>Usuário</th><th>Perfil</th><th>WhatsApp</th><th>Criado em</th></tr></thead><tbody><?php if (!$accounts): ?><tr><td colspan="4" class="empty">Nenhuma conta cadastrada.</td></tr><?php endif; foreach ($accounts as $account): ?><tr><td><?=e($account['username'])?></td><td><span class="badge <?=$account['role'] === 'rh' ? 'green' : 'gray'?>"><?= $account['role'] === 'rh' ? 'RH' : 'Supervisor' ?></span></td><td><?=e($account['phone'] ?? '—')?></td><td><?=e(date('d/m/Y', strtotime($account['created_at'])))?></td></tr><?php endforeach; ?></tbody></table></div></section>
<section class="panel"><div class="section-head"><div><p class="eyebrow">VÍNCULOS</p><h2>Associar funcionários</h2><p class="muted">Supervisores podem gerenciar escalas e solicitações apenas dos funcionários associados.</p></div></div><div class="table-wrap"><table><thead><tr><th>Funcionário</th><th>WhatsApp</th><th>Supervisor atual</th><th>Alterar associação</th></tr></thead><tbody><?php if (!$employees): ?><tr><td colspan="4" class="empty">Nenhum funcionário cadastrado.</td></tr><?php endif; foreach ($employees as $employee): ?><tr><td><?=e($employee['name'])?></td><td><?=e($employee['phone'])?></td><td><?=e($employee['supervisor_name'] ?? 'Sem supervisor')?></td><td><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="assign"><input type="hidden" name="employee_id" value="<?=(int)$employee['id']?>"><select name="supervisor_id"><option value="0">Sem supervisor</option><?php foreach ($supervisors as $supervisor): ?><option value="<?=(int)$supervisor['id']?>" <?=(int)$employee['supervisor_id'] === (int)$supervisor['id'] ? 'selected' : ''?>><?=e($supervisor['username'])?></option><?php endforeach; ?></select><button class="button small secondary">Salvar</button></form></td></tr><?php endforeach; ?></tbody></table></div></section></main></body></html>
