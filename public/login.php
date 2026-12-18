<?php
require_once __DIR__ . '/../includes/bootstrap.php';
if (!empty($_SESSION['admin_id'])) {
    requireLogin();
    header('Location: ' . (currentAdmin()['role'] === 'supervisor' ? 'supervisor.php' : 'index.php'));
    exit;
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $pdo = db();
    $ip = clientIp();
    $attempt = $pdo->prepare('SELECT tentativas,inicio,bloqueado_ate FROM login_attempts WHERE ip=?');
    $attempt->execute([$ip]);
    $state = $attempt->fetch();
    if ($state && $state['bloqueado_ate'] !== null && strtotime($state['bloqueado_ate']) > time()) {
        $error = 'Muitas tentativas. Aguarde 15 minutos antes de tentar novamente.';
    } else {
        if ($state && strtotime($state['inicio']) < time() - 900) {
            $pdo->prepare('DELETE FROM login_attempts WHERE ip=?')->execute([$ip]);
            $state = false;
        }
        $stmt = $pdo->prepare('SELECT id,password_hash,role FROM admins WHERE username=?');
        $stmt->execute([trim((string)($_POST['username'] ?? ''))]);
        $admin = $stmt->fetch();
        if ($admin && password_verify((string)($_POST['password'] ?? ''), $admin['password_hash'])) {
            $pdo->prepare('DELETE FROM login_attempts WHERE ip=?')->execute([$ip]);
            unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen'], $_SESSION['employee_portal_phone']);
            session_regenerate_id(true);
            $_SESSION['admin_id'] = $admin['id'];
            auditLog('login_sucesso');
            header('Location: ' . ($admin['role'] === 'supervisor' ? 'supervisor.php' : 'index.php'));
            exit;
        }
        $upsert = $pdo->prepare('INSERT INTO login_attempts(ip,tentativas,inicio,bloqueado_ate) VALUES(?,1,NOW(),NULL) ON DUPLICATE KEY UPDATE tentativas=tentativas+1');
        $upsert->execute([$ip]);
        $attempt->execute([$ip]);
        $state = $attempt->fetch();
        if ((int)$state['tentativas'] >= 5) {
            $pdo->prepare('UPDATE login_attempts SET bloqueado_ate=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE ip=?')->execute([$ip]);
            $error = 'Muitas tentativas. Aguarde 15 minutos antes de tentar novamente.';
        } else {
            $error = 'Usuário ou senha inválidos.';
        }
        auditLog('login_falhou');
    }
}
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Entrar · Ponto Jornada</title><link rel="stylesheet" href="style.css"></head><body class="login-page"><main class="login-card"><div class="brand-mark">PJ</div><p class="eyebrow">GESTÃO DE JORNADA</p><h1>Entrar no sistema</h1><p class="muted">Acesse o painel administrativo.</p><?php if ($error): ?><div class="notice error"><?=e($error)?></div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><label>Usuário<input name="username" required autocomplete="username"></label><label>Senha<input name="password" type="password" required autocomplete="current-password"></label><button class="button primary full">Entrar</button></form><p class="small muted">Ponto Jornada · Administração</p><p><a href="employee_portal.php">Acessar portal do funcionário</a></p></main></body></html>
