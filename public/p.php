<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/waha.php';

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$validToken = preg_match('/^[a-f0-9]{64}$/', $token) === 1;
$stmt = db()->prepare("SELECT r.*,e.name,e.phone,e.pin_hash FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.token=? AND r.status='Solicitado' AND r.registrado_em IS NULL AND e.active=1 AND NOT EXISTS (SELECT 1 FROM employee_leave_requests l WHERE l.employee_id=r.employee_id AND l.status='Aprovada' AND l.starts_on<=r.work_date AND l.ends_on>=r.work_date)");
$stmt->execute([$validToken ? $token : '']);
$request = $stmt->fetch();
$message = '';
$receipt = null;
$pinRequired = filter_var(envv('PIN_OBRIGATORIO', 'false'), FILTER_VALIDATE_BOOLEAN);
$pinLocked = false;

if ($request && $request['token_expira'] !== null && strtotime($request['token_expira']) <= time()) {
    db()->prepare("UPDATE time_requests SET status='Expirado',token=NULL WHERE id=? AND status='Solicitado'")->execute([$request['id']]);
    $request = false;
}

if (!$request) {
    http_response_code(410);
    $message = 'Este link não é válido, já foi usado ou expirou. Solicite um novo link ao gestor.';
} else {
    if ($pinRequired) {
        $pinQuery = db()->prepare('SELECT tentativas FROM token_pin_attempts WHERE token_hash=?');
        $pinQuery->execute([hash('sha256', $token)]);
        $pinLocked = (int)($pinQuery->fetchColumn() ?: 0) >= 5;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        checkCsrf();
        $latitude = trim((string)($_POST['location_latitude'] ?? ''));
        $longitude = trim((string)($_POST['location_longitude'] ?? ''));
        if (!is_numeric($latitude) || !is_numeric($longitude)
            || (float)$latitude < -90 || (float)$latitude > 90
            || (float)$longitude < -180 || (float)$longitude > 180) {
            $message = 'Permita o acesso à localização atual do aparelho para registrar o ponto.';
        }
        if ($message === '' && $pinRequired && !$pinLocked) {
            $pin = (string)($_POST['pin'] ?? '');
            if ($request['pin_hash'] === null || !password_verify($pin, $request['pin_hash'])) {
                $attempts = db()->prepare('INSERT INTO token_pin_attempts(token_hash,tentativas,atualizado_em) VALUES(?,1,NOW()) ON DUPLICATE KEY UPDATE tentativas=tentativas+1,atualizado_em=NOW()');
                $attempts->execute([hash('sha256', $token)]);
                $pinQuery->execute([hash('sha256', $token)]);
                $pinLocked = (int)$pinQuery->fetchColumn() >= 5;
                $message = $pinLocked
                    ? 'Limite de tentativas atingido. Solicite um novo link ao gestor.'
                    : ($request['pin_hash'] === null ? 'Não há PIN cadastrado para este funcionário. Fale com o gestor.' : 'PIN inválido. Confira e tente novamente.');
            }
        }

        if ($message === '') {
            $pdo = db();
            try {
                $pdo->beginTransaction();
                $lock = $pdo->prepare("SELECT r.id,r.employee_id,r.event_type,r.status FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.id=? AND r.token=? AND r.status='Solicitado' AND r.token_expira>NOW() AND r.registrado_em IS NULL AND e.active=1 AND NOT EXISTS (SELECT 1 FROM employee_leave_requests l WHERE l.employee_id=r.employee_id AND l.status='Aprovada' AND l.starts_on<=r.work_date AND l.ends_on>=r.work_date) FOR UPDATE");
                $lock->execute([$request['id'], $token]);
                $current = $lock->fetch();
                if (!$current) {
                    $pdo->rollBack();
                    http_response_code(410);
                    $request = false;
                    $message = 'Este link não é mais válido ou já foi utilizado.';
                } else {
                    $protocol = nextProtocol($pdo);
                    $registeredAt = (string)$pdo->query('SELECT NOW()')->fetchColumn();
                    $hash = registrationHash($pdo, (int)$current['employee_id'], $current['event_type'], $registeredAt, $protocol);
                    $update = $pdo->prepare("UPDATE time_requests SET status='Ativo',token=NULL,registrado_em=?,confirmed_at=?,ip=?,user_agent=?,protocolo=?,hash_registro=?,origem='link',location_latitude=?,location_longitude=?,location_received_at=NOW() WHERE id=? AND token=? AND status='Solicitado'");
                    $update->execute([
                        $registeredAt,
                        $registeredAt,
                        clientIp(),
                        mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                        $protocol,
                        $hash,
                        (float)$latitude,
                        (float)$longitude,
                        $current['id'],
                        $token,
                    ]);
                    if ($update->rowCount() !== 1) throw new RuntimeException('Não foi possível registrar a marcação.');
                    $pdo->commit();
                    $receipt = [
                        'name' => $request['name'],
                        'event' => eventLabel($current['event_type']),
                        'date' => date('d/m/Y', strtotime($registeredAt)),
                        'time' => date('H:i:s', strtotime($registeredAt)),
                        'protocol' => $protocol,
                        'latitude' => (float)$latitude,
                        'longitude' => (float)$longitude,
                        'location_time' => date('H:i:s'),
                    ];
                    db()->prepare('DELETE FROM token_pin_attempts WHERE token_hash=?')->execute([hash('sha256', $token)]);
                    $confirmation = sprintf(
                        "Marcação registrada: %s, %s, %s às %s. Protocolo %d.\nLocalização recebida às %s: https://maps.google.com/?q=%s,%s",
                        $receipt['name'],
                        $receipt['event'],
                        $receipt['date'],
                        $receipt['time'],
                        $protocol,
                        $receipt['location_time'],
                        $receipt['latitude'],
                        $receipt['longitude']
                    );
                    $sent = wahaSendText($request['phone'], $confirmation);
                    if (!$sent['ok']) {
                        $logDir = dirname(__DIR__) . '/storage';
                        if (!is_dir($logDir)) mkdir($logDir, 0770, true);
                        file_put_contents($logDir . '/send_requests.log', date('c') . ' Falha ao enviar comprovante protocolo ' . $protocol . ': ' . $sent['error'] . PHP_EOL, FILE_APPEND | LOCK_EX);
                    }
                    $request = false;
                }
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
    }
}
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Confirmar marcação · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"></head><body class="login-page"><main class="login-card"><div class="brand-mark">PJ</div><p class="eyebrow">PONTO JORNADA</p><?php if ($receipt): ?><h1>Marcação registrada</h1><p class="muted"><?=e($receipt['name'])?> · <?=e($receipt['event'])?></p><div class="notice ok">Data <?=e($receipt['date'])?> às <?=e($receipt['time'])?><br>Protocolo <strong><?=e((string)$receipt['protocol'])?></strong><br><a href="https://maps.google.com/?q=<?=e((string)$receipt['latitude'])?>,<?=e((string)$receipt['longitude'])?>" target="_blank" rel="noopener noreferrer">Localização recebida às <?=e($receipt['location_time'])?></a></div><?php elseif ($request): ?><h1><?=e(eventLabel($request['event_type']))?></h1><p class="muted">Olá, <?=e($request['name'])?>. Confirme sua marcação de <?=e(date('d/m/Y', strtotime($request['work_date'])))?>.</p><p class="muted">Ao confirmar, permita o acesso à localização do aparelho. Ela será vinculada ao ponto e visível ao RH e ao seu supervisor.</p><?php if ($message !== ''): ?><div class="notice error"><?=e($message)?></div><?php endif; ?><?php if ($pinLocked): ?><div class="notice error">Limite de tentativas atingido. Solicite um novo link ao gestor.</div><?php else: ?><form method="post" onsubmit="return submitWithLocation(event,this)"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="t" value="<?=e($token)?>"><input type="hidden" name="location_latitude" value=""><input type="hidden" name="location_longitude" value=""><?php if ($pinRequired): ?><label>PIN pessoal<input name="pin" type="password" inputmode="numeric" autocomplete="one-time-code" required maxlength="20"></label><?php endif; ?><button class="button primary full">Confirmar registro</button><p class="small muted" id="location-status" aria-live="polite"></p></form><?php endif; ?><?php else: ?><h1>Link indisponível</h1><div class="notice error"><?=e($message)?></div><?php endif; ?></main><script>
function submitWithLocation(event, form) {
    if (form.dataset.locationReady === 'true') return true;
    event.preventDefault();
    const status = document.getElementById('location-status');
    if (!navigator.geolocation) {
        status.textContent = 'Este navegador não permite acessar a localização. Use o compartilhamento de localização no WhatsApp.';
        return false;
    }
    status.textContent = 'Aguardando permissão para obter a localização atual...';
    navigator.geolocation.getCurrentPosition((position) => {
        form.elements.location_latitude.value = position.coords.latitude;
        form.elements.location_longitude.value = position.coords.longitude;
        form.dataset.locationReady = 'true';
        form.requestSubmit();
    }, () => {
        status.textContent = 'Localização não recebida. Permita o acesso à localização para registrar o ponto.';
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
    return false;
}
</script></body></html>
