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
?><!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#f5f7fb">
    <title>Entrar · Ponto Jornada</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="login.css">
</head>
<body class="login-page">
    <main class="login-layout">
        <section class="login-intro" aria-labelledby="login-welcome">
            <a class="login-brand" href="login.php" aria-label="Ponto Jornada, página de acesso">
                <span class="brand-mark">PJ</span>
                <span>Ponto Jornada<small>GESTÃO DE PESSOAS</small></span>
            </a>
            <div class="login-intro-copy">
                <p class="eyebrow">SUA ROTINA, MAIS ORGANIZADA</p>
                <h1 id="login-welcome">Pessoas e jornada em um só lugar.</h1>
                <p>Acesse as ferramentas de gestão de jornada e RH da sua organização.</p>
            </div>
            <div class="login-access-list" aria-label="Áreas do sistema">
                <div><span class="login-access-icon" aria-hidden="true">01</span><span><strong>Painel de RH</strong><small>Equipe, jornada e rotinas administrativas</small></span></div>
                <div><span class="login-access-icon" aria-hidden="true">02</span><span><strong>Acesso de supervisão</strong><small>Acompanhamento das equipes vinculadas</small></span></div>
                <div><span class="login-access-icon" aria-hidden="true">03</span><span><strong>Portal do funcionário</strong><small>Solicitações e informações pessoais</small></span></div>
            </div>
            <p class="login-intro-footer">Acesso protegido para sua equipe.</p>
        </section>

        <section class="login-card" aria-labelledby="login-title">
            <div class="login-card-heading">
                <p class="eyebrow">ÁREA ADMINISTRATIVA</p>
                <h2 id="login-title">Boas-vindas</h2>
                <p class="muted">Entre com seu usuário e senha para continuar.</p>
            </div>
            <?php if ($error): ?><div class="notice error" role="alert"><?=e($error)?></div><?php endif; ?>
            <form method="post" class="login-form">
                <input type="hidden" name="csrf" value="<?=e(csrfToken())?>">
                <label for="username">Usuário</label>
                <input id="username" name="username" required autocomplete="username" autocapitalize="none" spellcheck="false" autofocus>
                <label for="password">Senha</label>
                <input id="password" name="password" type="password" required autocomplete="current-password">
                <button class="button primary full" type="submit">Entrar no sistema</button>
            </form>
            <div class="login-divider"><span>ou</span></div>
            <a class="employee-login-link" href="employee_portal.php">
                <span class="employee-login-icon" aria-hidden="true">↗</span>
                <span><strong>Sou funcionário</strong><small>Acessar com código enviado pelo WhatsApp</small></span>
            </a>
            <p class="login-card-footer">Ponto Jornada <span aria-hidden="true">·</span> Acesso administrativo</p>
        </section>
    </main>
</body>
</html>
