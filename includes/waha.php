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

function wahaChatIdForPhone(string $phone): ?string {
    $value = trim($phone);
    if (preg_match('/^\d+@(c\.us|lid)$/', $value)) return $value;
    $digits = preg_replace('/\D+/', '', $value);
    if (str_starts_with($digits, '55') && strlen($digits) === 12 && ($digits[4] ?? '') === '9') {
        throw new RuntimeException('O celular brasileiro selecionado parece incompleto. Confira o DDI, DDD e o número de 9 dígitos.');
    }
    return resolverChatId($value);
}

function wahaSendText(string $phone, string $text): array {
    try {
        $chatId = wahaChatIdForPhone($phone);
    } catch (RuntimeException $error) {
        return ['ok' => false, 'error' => $error->getMessage()];
    }
    if ($chatId === null) return ['ok' => false, 'error' => 'O telefone não está registrado no WhatsApp.'];
    return wahaRequest('POST', '/api/sendText', [
        'chatId' => $chatId,
        'text' => $text,
        'session' => envv('WAHA_SESSION', 'default'),
    ]);
}

function sendWhatsappPointConfirmation(int $employeeId, string $eventType, ?string $requestedWorkDate = null): array {
    $validTypes = ['inicio', 'almoco_saida', 'almoco_volta', 'fim'];
    if (!in_array($eventType, $validTypes, true)) {
        return ['ok' => false, 'error' => 'Selecione uma etapa válida.'];
    }
    $pdo = db();
    $find = $pdo->prepare('SELECT id,name,phone FROM employees WHERE id=? AND active=1');
    $find->execute([$employeeId]);
    $employee = $find->fetch();
    if (!$employee) return ['ok' => false, 'error' => 'Selecione um funcionário ativo.'];
    try {
        $chatId = wahaChatIdForPhone($employee['phone']);
    } catch (RuntimeException $error) {
        return ['ok' => false, 'error' => $error->getMessage()];
    }
    if ($chatId === null) return ['ok' => false, 'error' => 'O telefone selecionado não está registrado no WhatsApp.'];

    $lockName = 'wa-reply-' . substr(hash('sha256', $chatId), 0, 54);
    $lock = $pdo->prepare('SELECT GET_LOCK(?,5)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        return ['ok' => false, 'error' => 'Já há outro pedido de confirmação sendo iniciado para esse telefone. Tente novamente.'];
    }

    try {
        $workDate = $requestedWorkDate ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
            throw new RuntimeException('Data da solicitação inválida.');
        }
        $minutes = max(1, (int)envv('TOKEN_MINUTOS', '15'));
        try {
            $pdo->beginTransaction();
            $existing = $pdo->prepare('SELECT id,status,registrado_em FROM time_requests WHERE employee_id=? AND work_date=? AND event_type=? FOR UPDATE');
            $existing->execute([$employeeId, $workDate, $eventType]);
            $request = $existing->fetch();
            if ($request && ($request['status'] === 'Ativo' || $request['registrado_em'] !== null)) {
                throw new RuntimeException('Esta etapa já foi registrada; não enviarei um pedido que possa duplicar o ponto.');
            }

            $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Expirado' WHERE status='Aguardando' AND expires_at<=NOW()")->execute();
            $pending = $pdo->prepare("SELECT id FROM whatsapp_reply_confirmations WHERE chat_id=? AND status='Aguardando' AND expires_at>NOW() ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $pending->execute([$chatId]);
            if ($pending->fetchColumn()) {
                throw new RuntimeException('Já existe um pedido aguardando resposta deste telefone. Responda 1 ou aguarde a expiração.');
            }
            $confirmation = $pdo->prepare("INSERT INTO whatsapp_reply_confirmations(employee_id,work_date,event_type,chat_id,status,created_at,expires_at) VALUES(?,?,?,?,'Aguardando',NOW(),DATE_ADD(NOW(),INTERVAL ? MINUTE))");
            $confirmation->execute([$employeeId, $workDate, $eventType, $chatId, $minutes]);
            $confirmationId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'error' => $error->getMessage()];
        }

        $employeeLockName = 'wa-employee-' . $employeeId;
        $employeeLock = $pdo->prepare('SELECT GET_LOCK(?,5)');
        $employeeLock->execute([$employeeLockName]);
        if ((int)$employeeLock->fetchColumn() !== 1) {
            $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE id=? AND status='Aguardando'")->execute([$confirmationId]);
            return ['ok' => false, 'error' => 'Não foi possível validar a situação do funcionário antes do envio. Tente novamente.'];
        }
        try {
            $activeCheck = $pdo->prepare('SELECT active FROM employees WHERE id=?');
            $activeCheck->execute([$employeeId]);
            if ((int)$activeCheck->fetchColumn() !== 1) {
                $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE id=? AND status='Aguardando'")->execute([$confirmationId]);
                return ['ok' => false, 'error' => 'O funcionário foi desativado antes do envio.'];
            }
            $leaveCheck = $pdo->prepare("SELECT id FROM employee_leave_requests WHERE employee_id=? AND status='Aprovada' AND starts_on<=? AND ends_on>=? LIMIT 1");
            $leaveCheck->execute([$employeeId, $workDate, $workDate]);
            if ($leaveCheck->fetchColumn()) {
                $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE id=? AND status='Aguardando'")->execute([$confirmationId]);
                return ['ok' => false, 'error' => 'O funcionário está em férias ou afastamento aprovado nesta data.'];
            }

            $text = sprintf(
                "Olá %s.\nEtapa do ponto: %s (%s).\nPara registrar este ponto, compartilhe sua localização atual pelo WhatsApp e responda 1. O registro só será feito após recebermos os dois itens. A localização ficará vinculada ao ponto e visível ao RH e ao seu supervisor.\nSem resposta, nenhuma marcação será feita. Este pedido expira em %d minutos.",
                $employee['name'],
                eventLabel($eventType),
                date('d/m/Y', strtotime($workDate)),
                $minutes
            );
            $sent = wahaSendText($chatId, $text);
            if (!$sent['ok']) {
                $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE id=? AND status='Aguardando'")->execute([$confirmationId]);
                auditLog('solicitacao_whatsapp_falhou', 'Funcionário ID ' . $employeeId . '; ' . $sent['error']);
                return ['ok' => false, 'error' => $sent['error']];
            }
            auditLog('solicitacao_whatsapp_resposta_enviada', 'Funcionário ID ' . $employeeId . '; etapa ' . $eventType . '; confirmação ID ' . $confirmationId);
            return [
                'ok' => true,
                'confirmation_id' => $confirmationId,
                'expires_in' => $minutes,
                'name' => $employee['name'],
                'event' => eventLabel($eventType),
            ];
        } finally {
            $releaseEmployee = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $releaseEmployee->execute([$employeeLockName]);
        }
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}

function processWhatsappReply(string $chatId, string $message, ?array $location = null): ?array {
    if (!preg_match('/^\d+@(c\.us|lid)$/', $chatId)) return null;
    if ($message !== '1' && $location === null) return null;
    if ($location !== null) {
        $latitude = $location['latitude'] ?? null;
        $longitude = $location['longitude'] ?? null;
        if (!is_numeric($latitude) || !is_numeric($longitude)
            || (float)$latitude < -90 || (float)$latitude > 90
            || (float)$longitude < -180 || (float)$longitude > 180) {
            throw new RuntimeException('Localização inválida recebida do WhatsApp.');
        }
        $location = ['latitude' => (float)$latitude, 'longitude' => (float)$longitude];
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Expirado' WHERE status='Aguardando' AND expires_at<=NOW()")->execute();
        $find = $pdo->prepare("SELECT c.*,e.name FROM whatsapp_reply_confirmations c JOIN employees e ON e.id=c.employee_id WHERE c.chat_id=? AND c.status='Aguardando' AND c.expires_at>NOW() AND e.active=1 AND NOT EXISTS (SELECT 1 FROM employee_leave_requests l WHERE l.employee_id=c.employee_id AND l.status='Aprovada' AND l.starts_on<=c.work_date AND l.ends_on>=c.work_date) ORDER BY c.id DESC LIMIT 1 FOR UPDATE");
        $find->execute([$chatId]);
        $confirmation = $find->fetch();
        if (!$confirmation) {
            $pdo->commit();
            return null;
        }

        if ($location !== null) {
            $pdo->prepare('UPDATE whatsapp_reply_confirmations SET location_latitude=?,location_longitude=?,location_received_at=NOW() WHERE id=? AND status=\'Aguardando\'')
                ->execute([$location['latitude'], $location['longitude'], $confirmation['id']]);
            $confirmation['location_latitude'] = $location['latitude'];
            $confirmation['location_longitude'] = $location['longitude'];
            $confirmation['location_received_at'] = date('Y-m-d H:i:s');
        }
        if ($message === '1') {
            $pdo->prepare('UPDATE whatsapp_reply_confirmations SET answer_received_at=COALESCE(answer_received_at,NOW()) WHERE id=? AND status=\'Aguardando\'')
                ->execute([$confirmation['id']]);
            $confirmation['answer_received_at'] = $confirmation['answer_received_at'] ?: date('Y-m-d H:i:s');
        }
        if (empty($confirmation['answer_received_at']) || empty($confirmation['location_received_at'])) {
            $pdo->commit();
            return [
                'status' => empty($confirmation['location_received_at']) ? 'awaiting_location' : 'awaiting_answer',
                'name' => $confirmation['name'],
            ];
        }

        $existing = $pdo->prepare('SELECT id,status,registrado_em,protocolo FROM time_requests WHERE employee_id=? AND work_date=? AND event_type=? FOR UPDATE');
        $existing->execute([$confirmation['employee_id'], $confirmation['work_date'], $confirmation['event_type']]);
        $request = $existing->fetch();
        if ($request && ($request['status'] === 'Ativo' || $request['registrado_em'] !== null)) {
            $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Ja_registrado',answered_at=NOW() WHERE id=? AND status='Aguardando'")->execute([$confirmation['id']]);
            $pdo->commit();
            return [
                'status' => 'already_registered',
                'already_registered' => true,
                'name' => $confirmation['name'],
                'event' => eventLabel($confirmation['event_type']),
                'protocol' => (int)$request['protocolo'],
                'registered_at' => (string)$request['registrado_em'],
            ];
        }

        $protocol = nextProtocol($pdo);
        $registeredAt = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $hash = registrationHash($pdo, (int)$confirmation['employee_id'], $confirmation['event_type'], $registeredAt, $protocol);
        if ($request) {
            if ($request['status'] === 'Cancelado') {
                $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE id=? AND status='Aguardando'")->execute([$confirmation['id']]);
                $pdo->commit();
                return null;
            }
            $update = $pdo->prepare("UPDATE time_requests SET status='Ativo',token=NULL,token_expira=NULL,registrado_em=?,confirmed_at=?,ip=NULL,user_agent='WAHA webhook reply',protocolo=?,hash_registro=?,origem='whatsapp_reply',location_latitude=?,location_longitude=?,location_received_at=? WHERE id=? AND status<>'Ativo' AND status<>'Cancelado' AND registrado_em IS NULL");
            $update->execute([$registeredAt, $registeredAt, $protocol, $hash, $confirmation['location_latitude'], $confirmation['location_longitude'], $confirmation['location_received_at'], $request['id']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('A marcação mudou enquanto a resposta era processada.');
            $requestId = (int)$request['id'];
        } else {
            $insert = $pdo->prepare("INSERT INTO time_requests(employee_id,work_date,event_type,status,token,requested_at,horario_previsto,registrado_em,confirmed_at,ip,user_agent,protocolo,hash_registro,origem,location_latitude,location_longitude,location_received_at) VALUES(?,?,?,'Ativo',NULL,?,?,?,?,NULL,'WAHA webhook reply',?,?, 'whatsapp_reply',?,?,?)");
            $insert->execute([
                $confirmation['employee_id'],
                $confirmation['work_date'],
                $confirmation['event_type'],
                $confirmation['created_at'],
                $confirmation['created_at'],
                $registeredAt,
                $registeredAt,
                $protocol,
                $hash,
                $confirmation['location_latitude'],
                $confirmation['location_longitude'],
                $confirmation['location_received_at'],
            ]);
            $requestId = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Confirmado',answered_at=NOW() WHERE id=? AND status='Aguardando'")->execute([$confirmation['id']]);
        auditLog('marcacao_confirmada_whatsapp', 'Protocolo ' . $protocol . '; solicitação de confirmação ' . $confirmation['id']);
        $pdo->commit();
        return [
            'status' => 'registered',
            'already_registered' => false,
            'request_id' => $requestId,
            'name' => $confirmation['name'],
            'event' => eventLabel($confirmation['event_type']),
            'protocol' => $protocol,
            'registered_at' => $registeredAt,
            'latitude' => (float)$confirmation['location_latitude'],
            'longitude' => (float)$confirmation['location_longitude'],
            'location_received_at' => (string)$confirmation['location_received_at'],
        ];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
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
    $stmt = $pdo->prepare('SELECT r.employee_id,r.event_type,r.status,r.registrado_em,r.work_date,e.active FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.id=?');
    $stmt->execute([$requestId]);
    $request = $stmt->fetch();
    if (!$request) return ['ok' => false, 'error' => 'Solicitação não encontrada.'];
    if (!(int)$request['active']) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE time_requests SET status='Cancelado',token=NULL,token_expira=NULL WHERE id=? AND registrado_em IS NULL AND status IN ('Solicitado','Expirado')")->execute([$requestId]);
            $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND status='Aguardando'")->execute([$request['employee_id']]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        return ['ok' => false, 'error' => 'Funcionário afastado ou desativado; solicitação cancelada.'];
    }
    if ($request['status'] !== 'Solicitado' || $request['registrado_em'] !== null) {
        return ['ok' => false, 'error' => 'A solicitação não está mais aguardando confirmação.'];
    }

    $result = sendWhatsappPointConfirmation((int)$request['employee_id'], (string)$request['event_type'], (string)$request['work_date']);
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
