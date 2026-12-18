<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/waha.php';

header('Content-Type: application/json; charset=UTF-8');
$secret = envv('WAHA_WEBHOOK_TOKEN');
$provided = (string)($_GET['token'] ?? $_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? '');
if ($secret === '' || !hash_equals($secret, $provided)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$body = file_get_contents('php://input');
$event = json_decode($body === false ? '' : $body, true);
if (!is_array($event) || !in_array(($event['event'] ?? ''), ['message', 'message.any'], true)) {
    http_response_code(202);
    echo json_encode(['status' => 'ignored']);
    exit;
}
$payload = $event['payload'] ?? [];
$senderChatId = trim((string)($payload['from'] ?? ''));
$sender = preg_replace('/\D+/', '', $senderChatId);
$message = mb_strtolower(trim((string)($payload['body'] ?? '')));
if (($payload['fromMe'] ?? false) === true) {
    http_response_code(202);
    echo json_encode(['status' => 'ignored']);
    exit;
}

if ($message === '1') {
    try {
        $registration = confirmWhatsappPointRequest($senderChatId);
    } catch (Throwable $error) {
        error_log('Falha ao confirmar marcação por resposta WAHA: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to confirm attendance']);
        exit;
    }
    if ($registration === null) {
        http_response_code(202);
        echo json_encode(['status' => 'no_pending_confirmation']);
        exit;
    }
    if ($registration['already_registered']) {
        $reply = 'Esta etapa já estava registrada hoje; nenhum ponto duplicado foi criado.';
        $responseStatus = 'already_registered';
    } else {
        $registeredAt = strtotime($registration['registered_at']);
        $reply = sprintf(
            'Marcação registrada: %s, %s, %s às %s. Protocolo %d.',
            $registration['name'],
            $registration['event'],
            date('d/m/Y', $registeredAt),
            date('H:i:s', $registeredAt),
            $registration['protocol']
        );
        $responseStatus = 'registered';
    }
    $receiptSent = wahaSendText($senderChatId, $reply);
    if (!$receiptSent['ok']) error_log('Falha ao enviar comprovante WAHA: ' . $receiptSent['error']);
    echo json_encode(['status' => $responseStatus, 'receipt_sent' => $receiptSent['ok']]);
    exit;
}

if (!in_array($message, ['relatório', 'relatorio'], true)) {
    http_response_code(202);
    echo json_encode(['status' => 'ignored']);
    exit;
}

$admins = db()->query('SELECT phone FROM admins WHERE phone IS NOT NULL AND phone<>""')->fetchAll(PDO::FETCH_COLUMN);
$authorized = false;
foreach ($admins as $phone) {
    if (hash_equals(preg_replace('/\D+/', '', (string)$phone), $sender)) {
        $authorized = true;
        break;
    }
}
if (!$authorized || $sender === '') {
    http_response_code(403);
    echo json_encode(['error' => 'Sender not authorized']);
    exit;
}

$start = date('Y-m-d', strtotime('-6 days'));
$end = date('Y-m-d');
$stmt = db()->prepare("SELECT e.name,r.event_type,r.status,r.registrado_em,r.protocolo FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.work_date BETWEEN ? AND ? ORDER BY r.work_date DESC,r.registrado_em DESC LIMIT 25");
$stmt->execute([$start, $end]);
$lines = ['Relatório de ponto (' . date('d/m', strtotime($start)) . ' a ' . date('d/m', strtotime($end)) . '):'];
foreach ($stmt as $row) {
    $lines[] = $row['name'] . ' — ' . eventLabel($row['event_type']) . ' — ' . ($row['registrado_em'] ? date('d/m H:i', strtotime($row['registrado_em'])) : $row['status']) . ($row['protocolo'] ? ' — #' . $row['protocolo'] : '');
}
if (count($lines) === 1) $lines[] = 'Nenhuma marcação no período.';
$sent = wahaSendText($senderChatId, implode("\n", $lines));
if (!$sent['ok']) {
    http_response_code(502);
    echo json_encode(['error' => 'Unable to send report']);
    exit;
}
auditLog('relatorio_whatsapp', 'Relatório de 7 dias enviado ao gestor.');
echo json_encode(['status' => 'sent']);
