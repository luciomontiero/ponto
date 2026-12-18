<?php
require_once __DIR__ . '/../includes/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); exit('Método não permitido.'); }
checkCsrf();
auditLog('logout');
$_SESSION = [];
session_destroy();
header('Location: login.php');
exit;
