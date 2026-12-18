<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Método não permitido.');
}
$admin = currentAdmin();
$isRh = ($admin['role'] ?? '') === 'rh';
$portalEmployeeId = (int)($_SESSION['employee_portal_id'] ?? 0);
$isPortalSession = !$admin && $portalEmployeeId > 0;
if ($portalEmployeeId > 0 && (int)($_SESSION['employee_portal_last_seen'] ?? 0) < time() - 1800) {
    unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen'], $_SESSION['employee_portal_phone']);
    $portalEmployeeId = 0;
    $isPortalSession = false;
}
if ($isPortalSession) {
    $currentPhone = db()->prepare('SELECT phone FROM employees WHERE id=?');
    $currentPhone->execute([$portalEmployeeId]);
    $storedPhone = $currentPhone->fetchColumn();
    if ($storedPhone === false || preg_replace('/\D+/', '', (string)$storedPhone) !== (string)($_SESSION['employee_portal_phone'] ?? '')) {
        unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen'], $_SESSION['employee_portal_phone']);
        $portalEmployeeId = 0;
        $isPortalSession = false;
    } else {
        $_SESSION['employee_portal_last_seen'] = time();
    }
}
$documentId = (int)($_GET['id'] ?? 0);
if ($documentId < 1 || (!$isRh && (!$isPortalSession || $portalEmployeeId < 1))) {
    http_response_code(403);
    exit('Acesso negado.');
}
$sql = 'SELECT d.id,d.storage_key,d.content_type,d.file_size,r.employee_id FROM employee_leave_documents d JOIN employee_leave_requests r ON r.id=d.leave_request_id WHERE d.id=?';
$args = [$documentId];
if (!$isRh) {
    $sql .= ' AND r.employee_id=?';
    $args[] = $portalEmployeeId;
}
$stmt = db()->prepare($sql);
$stmt->execute($args);
$document = $stmt->fetch();
if (!$document || !preg_match('/^[a-f0-9]{64}$/', (string)$document['storage_key'])) {
    http_response_code(404);
    exit('Documento não encontrado.');
}
$extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
$contentType = (string)$document['content_type'];
if (!isset($extensions[$contentType])) {
    error_log('MIME inválido no documento de afastamento ' . $documentId);
    http_response_code(500);
    exit('Não foi possível disponibilizar o documento.');
}
$path = dirname(__DIR__) . '/storage/employee-documents/' . $document['storage_key'];
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Documento não encontrado.');
}
auditLog('documento_afastamento_acessado', 'Documento ID ' . $documentId . '; funcionário ID ' . $document['employee_id']);
header('Content-Type: ' . $contentType);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: attachment; filename="comprovante-afastamento-' . $documentId . '.' . $extensions[$contentType] . '"');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
$handle = fopen($path, 'rb');
if ($handle === false) {
    error_log('Falha ao abrir documento de afastamento ' . $documentId);
    http_response_code(500);
    exit('Não foi possível disponibilizar o documento.');
}
fpassthru($handle);
fclose($handle);
