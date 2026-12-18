<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

function wahaRequest(string $method, string $path, ?array $payload = null, int $timeout = 8): array {
    $base = rtrim(envv('WAHA_URL', 'http://waha:3000'), '/');
    $key = envv('WAHA_API_KEY');
    if ($key === '') return ['ok' => false, 'error' => 'WAHA_API_KEY não está configurada.'];
    $headers = ['X-Api-Key: ' . $key, 'Content-Type: application/json'];
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    if ($payload !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $body = curl_exec($curl);
    $error = curl_error($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($body === false) return ['ok' => false, 'error' => 'WAHA indisponível: ' . $error];
    $decoded = json_decode($body, true);
    if ($status < 200 || $status >= 300) return ['ok' => false, 'error' => 'WAHA HTTP ' . $status . ': ' . mb_substr((string)($decoded['message'] ?? $body), 0, 200)];
    return ['ok' => true, 'data' => is_array($decoded) ? $decoded : []];
}

function wahaSessionStatus(): array {
    if (envv('WAHA_API_KEY') === '') return ['ok' => false, 'status' => 'NOT_CONFIGURED'];
    $session = rawurlencode(envv('WAHA_SESSION', 'default'));
    $result = wahaRequest('GET', '/api/sessions/' . $session, null, 2);
    if (!$result['ok']) return ['ok' => false, 'status' => 'OFFLINE', 'error' => $result['error']];
    return ['ok' => true, 'status' => strtoupper((string)($result['data']['status'] ?? 'UNKNOWN'))];
}

function resolverChatId(string $telefone): ?string {
    $digits = preg_replace('/\D+/', '', $telefone);
    if (strlen($digits) < 10 || strlen($digits) > 15) return null;
    $query = http_build_query([
        'phone' => $digits,
        'session' => envv('WAHA_SESSION', 'default'),
    ]);
    $result = wahaRequest('GET', '/api/contacts/check-exists?' . $query, null, 15);
    if (!$result['ok']) throw new RuntimeException($result['error']);
    if (empty($result['data']['numberExists'])) return null;
    $chatId = $result['data']['chatId'] ?? null;
    if (!is_string($chatId) || !preg_match('/^\d+@(c\.us|lid)$/', trim($chatId))) {
        throw new RuntimeException('WAHA confirmou o contato, mas não retornou um chatId válido.');
    }
    return $chatId;
}

function wahaSendText(string $phone, string $text, ?string $configuredChatId = null): array {
    $chatId = trim((string)$configuredChatId);
    if ($chatId !== '' && !preg_match('/^\d+@(c\.us|lid)$/', $chatId)) {
        return ['ok' => false, 'error' => 'O chatId configurado deve terminar em @c.us ou @lid.'];
    }
    if ($chatId === '' && preg_match('/^\d+@(c\.us|lid)$/', trim($phone))) {
        $chatId = trim($phone);
    }
    if ($chatId === '') {
        try {
            $chatId = resolverChatId($phone);
        } catch (RuntimeException $error) {
            return ['ok' => false, 'error' => $error->getMessage()];
        }
    }
    if ($chatId === null) return ['ok' => false, 'error' => 'O telefone não está registrado no WhatsApp.'];
    return wahaRequest('POST', '/api/sendText', [
        'chatId' => $chatId,
        'text' => $text,
        'session' => envv('WAHA_SESSION', 'default'),
    ]);
}

function timeRequestMessage(array $request, string $token): string {
    $variants = [
        'Olá %s! Está na hora da sua marcação de %s. Confirme aqui: %s',
        'Oi %s, por favor confirme sua etapa (%s) neste link: %s',
        '%s, sua solicitação de %s está pronta. Toque para registrar: %s',
    ];
    $variant = random_int(0, count($variants) - 1);
    $url = rtrim(envv('APP_URL'), '/') . '/p.php?t=' . rawurlencode($token);
    return sprintf($variants[$variant], $request['name'], eventLabel($request['event_type']), $url);
}

function sendRequestToWaha(int $requestId): array {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT r.*,e.name,e.phone,e.waha_chat_id FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.id=?');
    $stmt->execute([$requestId]);
    $request = $stmt->fetch();
    if (!$request) return ['ok' => false, 'error' => 'Solicitação não encontrada.'];
    if ($request['token'] === null) {
        $token = bin2hex(random_bytes(32));
        $minutes = max(1, (int)envv('TOKEN_MINUTOS', '15'));
        $update = $pdo->prepare("UPDATE time_requests SET token=?,token_expira=DATE_ADD(NOW(),INTERVAL ? MINUTE) WHERE id=? AND token IS NULL AND status='Solicitado'");
        $update->execute([$token, $minutes, $requestId]);
        if ($update->rowCount() !== 1) return ['ok' => false, 'error' => 'A solicitação mudou enquanto era preparada para envio.'];
        $request['token'] = $token;
    }
    $result = wahaSendText($request['phone'], timeRequestMessage($request, $request['token']), $request['waha_chat_id']);
    if ($result['ok']) {
        $pdo->prepare('UPDATE time_requests SET enviado_em=NOW(),tentativas_envio=tentativas_envio+1,erro_envio=NULL,whatsapp_status=?,whatsapp_error=NULL WHERE id=?')
            ->execute(['enviado', $requestId]);
        return ['ok' => true];
    }
    $error = mb_substr($result['error'], 0, 255);
    $pdo->prepare("UPDATE time_requests SET tentativas_envio=tentativas_envio+1,erro_envio=?,whatsapp_status='erro',whatsapp_error=? WHERE id=?")
        ->execute([$error, $error, $requestId]);
    return ['ok' => false, 'error' => $error];
}
