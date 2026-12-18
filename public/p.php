<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/waha.php';

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$validToken = preg_match('/^[a-f0-9]{64}$/', $token) === 1;
$stmt = db()->prepare("SELECT r.*,e.name,e.phone,e.pin_hash,e.waha_chat_id FROM time_requests r JOIN employees e ON e.id=r.employee_id WHERE r.token=? AND r.status='Solicitado' AND r.registrado_em IS NULL");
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
        if ($pinRequired && !$pinLocked) {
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
                $lock = $pdo->prepare("SELECT id,employee_id,event_type,status FROM time_requests WHERE id=? AND token=? AND status='Solicitado' AND token_expira>NOW() AND registrado_em IS NULL FOR UPDATE");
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
                    $update = $pdo->prepare("UPDATE time_requests SET status='Ativo',token=NULL,registrado_em=?,confirmed_at=?,ip=?,user_agent=?,protocolo=?,hash_registro=?,origem='link' WHERE id=? AND token=? AND status='Solicitado'");
                    $update->execute([
                        $registeredAt,
                        $registeredAt,
                        clientIp(),
                        mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                        $protocol,
                        $hash,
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
                    ];
                    db()->prepare('DELETE FROM token_pin_attempts WHERE token_hash=?')->execute([hash('sha256', $token)]);
                    $confirmation = sprintf('Marcação registrada: %s, %s, %s às %s. Protocolo %d.', $receipt['name'], $receipt['event'], $receipt['date'], $receipt['time'], $protocol);
                    $sent = wahaSendText($request['phone'], $confirmation, $request['waha_chat_id']);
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
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Confirmar marcação · Ponto Jornada</title><link rel="stylesheet" href="style.css"></head><body class="login-page"><main class="login-card"><div class="brand-mark">PJ</div><p class="eyebrow">PONTO JORNADA</p><?php if ($receipt): ?><h1>Marcação registrada</h1><p class="muted"><?=e($receipt['name'])?> · <?=e($receipt['event'])?></p><div class="notice ok">Data <?=e($receipt['date'])?> às <?=e($receipt['time'])?><br>Protocolo <strong><?=e((string)$receipt['protocol'])?></strong></div><?php elseif ($request): ?><h1><?=e(eventLabel($request['event_type']))?></h1><p class="muted">Olá, <?=e($request['name'])?>. Confirme sua marcação de <?=e(date('d/m/Y', strtotime($request['work_date'])))?>.</p><?php if ($message !== ''): ?><div class="notice error"><?=e($message)?></div><?php endif; ?><?php if ($pinLocked): ?><div class="notice error">Limite de tentativas atingido. Solicite um novo link ao gestor.</div><?php else: ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="t" value="<?=e($token)?>"><?php if ($pinRequired): ?><label>PIN pessoal<input name="pin" type="password" inputmode="numeric" autocomplete="one-time-code" required maxlength="20"></label><?php endif; ?><button class="button primary full">Confirmar registro</button></form><?php endif; ?><?php else: ?><h1>Link indisponível</h1><div class="notice error"><?=e($message)?></div><?php endif; ?></main></body></html>
