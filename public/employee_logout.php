<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Método não permitido.');
}
checkCsrf();
unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen'], $_SESSION['employee_portal_phone']);
session_regenerate_id(true);
$_SESSION['portal_flash'] = ['Você saiu do portal.', 'ok'];
header('Location: employee_portal.php');
exit;
