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
if (!$isRh && (!$isPortalSession || $portalEmployeeId < 1)) {
    http_response_code(403);
    exit('Acesso negado.');
}

$documentId = (int)($_GET['id'] ?? 0);
if ($documentId < 1) {
    http_response_code(404);
    exit('Documento não encontrado.');
}
$sql = 'SELECT id,employee_id,storage_key,content_type,file_size FROM employee_documents WHERE id=?';
$args = [$documentId];
if (!$isRh) {
    $sql .= ' AND employee_id=?';
    $args[] = $portalEmployeeId;
}
$stmt = db()->prepare($sql);
$stmt->execute($args);
$document = $stmt->fetch();
if (!$document || !preg_match('/^[a-f0-9]{64}$/', (string)$document['storage_key'])) {
    http_response_code(404);
    exit('Documento não encontrado.');
}
auditLog('documento_funcionario_acessado', 'Documento ID ' . $documentId . '; funcionário ID ' . $document['employee_id']);

$extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
$contentType = (string)$document['content_type'];
if (!isset($extensions[$contentType])) {
    error_log('Tipo MIME inválido no documento privado ' . $documentId);
    http_response_code(500);
    exit('Não foi possível disponibilizar este documento.');
}
$path = dirname(__DIR__) . '/storage/employee-documents/' . $document['storage_key'];
if (!is_file($path) || !is_readable($path)) {
    error_log('Arquivo físico ausente para documento privado ' . $documentId);
    http_response_code(404);
    exit('Documento não encontrado.');
}

header('Content-Type: ' . $contentType);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: attachment; filename="documento-' . $documentId . '.' . $extensions[$contentType] . '"');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
$handle = fopen($path, 'rb');
if ($handle === false) {
    error_log('Falha ao abrir documento privado ' . $documentId);
    http_response_code(500);
    exit('Não foi possível disponibilizar este documento.');
}
fpassthru($handle);
fclose($handle);
