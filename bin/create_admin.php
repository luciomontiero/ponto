<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
if (PHP_SAPI !== 'cli') { exit("Execute este arquivo pelo terminal.\n"); }
$user = $argv[1] ?? '';
if ($user === '' || !preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $user)) { fwrite(STDERR, "Uso: php bin/create_admin.php usuario\n"); exit(1); }
fwrite(STDOUT, 'Nova senha (mínimo 12 caracteres): ');
if (function_exists('shell_exec')) { $stty = shell_exec('stty -g 2>/dev/null'); if ($stty) shell_exec('stty -echo'); }
$password = trim((string)fgets(STDIN));
if (!empty($stty)) shell_exec('stty ' . escapeshellarg(trim($stty)));
fwrite(STDOUT, "\n");
if (strlen($password) < 12) { fwrite(STDERR, "A senha deve ter no mínimo 12 caracteres.\n"); exit(1); }
$stmt = db()->prepare("INSERT INTO admins (username,password_hash,role) VALUES (?,?,'rh')");
try { $stmt->execute([$user, password_hash($password, PASSWORD_DEFAULT)]); fwrite(STDOUT, "Administrador criado.\n"); }
catch (PDOException $e) { fwrite(STDERR, "Não foi possível criar a conta. Verifique se o usuário já existe e se o banco está configurado.\n"); exit(1); }
