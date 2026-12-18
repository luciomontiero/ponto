<?php
declare(strict_types=1);

function loadEnv(string $file): void {
    if (!is_file($file)) return;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key); $value = trim(trim($value), "\"'");
        if (getenv($key) === false) putenv($key . '=' . $value);
    }
}
loadEnv(dirname(__DIR__) . '/.env');
function envv(string $key, string $default = ''): string { $v = getenv($key); return $v === false ? $default : $v; }
date_default_timezone_set(envv('TZ', 'America/Sao_Paulo'));
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
session_set_cookie_params([
    'httponly' => true,
    'secure' => $https,
    'samesite' => 'Lax',
    'path' => '/',
]);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = 'mysql:host=' . envv('DB_HOST', '127.0.0.1') . ';port=' . envv('DB_PORT', '3306') . ';dbname=' . envv('DB_NAME', 'ponto_whatsapp') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, envv('DB_USER', 'root'), envv('DB_PASS', envv('DB_PASSWORD')), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    return $pdo;
}
function e(?string $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function currentAdmin(): array {
    static $admin = null;
    if ($admin !== null) return $admin;
    if (empty($_SESSION['admin_id'])) return [];
    $stmt = db()->prepare('SELECT id,username,role,phone FROM admins WHERE id=?');
    $stmt->execute([(int)$_SESSION['admin_id']]);
    $admin = $stmt->fetch() ?: [];
    return $admin;
}
function requireLogin(): void {
    $admin = empty($_SESSION['admin_id']) ? [] : currentAdmin();
    if (!$admin || !in_array((string)($admin['role'] ?? ''), ['rh','supervisor'], true)) {
        $_SESSION = [];
        header('Location: login.php');
        exit;
    }
}
function requireRole(string $role): void {
    requireLogin();
    if ((string)currentAdmin()['role'] !== $role) {
        http_response_code(403);
        exit('Acesso negado.');
    }
}
function assertEmployeeAccess(PDO $pdo, int $employeeId, ?array $admin = null): array {
    $admin ??= currentAdmin();
    $sql = 'SELECT e.id,e.name,e.phone,e.active,e.supervisor_id FROM employees e WHERE e.id=?';
    $args = [$employeeId];
    if (($admin['role'] ?? '') === 'supervisor') {
        $sql .= ' AND e.supervisor_id=?';
        $args[] = (int)$admin['id'];
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    $employee = $stmt->fetch();
    if (!$employee) throw new RuntimeException('Funcionário não encontrado ou sem acesso.');
    return $employee;
}
function csrfToken(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function checkCsrf(): void { if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) { http_response_code(419); exit('Sessão expirada. Atualize a página e tente novamente.'); } }
function flash(string $message, string $type = 'ok'): void { $_SESSION['flash'] = [$message, $type]; }
function weekdayLabel(int $n): string { return ['','Segunda','Terça','Quarta','Quinta','Sexta','Sábado','Domingo'][$n] ?? ''; }
function eventLabel(string $type): string { return ['inicio'=>'Início da jornada','almoco_saida'=>'Saída para almoço','almoco_volta'=>'Volta do almoço','fim'=>'Fim da jornada'][$type] ?? $type; }
function originLabel(string $origin): string { return ['link'=>'Link','manual'=>'Manual','whatsapp_reply'=>'WhatsApp (resposta)'][$origin] ?? $origin; }
function clientIp(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
function auditLog(string $action, string $details = ''): void {
    $stmt = db()->prepare('INSERT INTO audit_log(usuario_id,acao,detalhes,ip,criado_em) VALUES(?,?,?,?,NOW())');
    $stmt->execute([$_SESSION['admin_id'] ?? null, $action, mb_substr($details, 0, 1000), clientIp()]);
}
function nextProtocol(PDO $pdo): int {
    $stmt = $pdo->query('SELECT proximo FROM protocolo_sequence WHERE id=1 FOR UPDATE');
    $next = (int)$stmt->fetchColumn();
    if ($next < 1) throw new RuntimeException('Contador de protocolo inválido.');
    $update = $pdo->prepare('UPDATE protocolo_sequence SET proximo=? WHERE id=1');
    $update->execute([$next + 1]);
    return $next;
}
function registrationHash(PDO $pdo, int $employeeId, string $type, string $registeredAt, int $protocol): string {
    $previous = (string)($pdo->query('SELECT hash_registro FROM time_requests WHERE hash_registro IS NOT NULL ORDER BY protocolo DESC LIMIT 1')->fetchColumn() ?: '');
    return hash('sha256', $employeeId . $type . $registeredAt . $protocol . $previous);
}
