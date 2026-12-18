<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/waha.php';
require_once __DIR__ . '/../includes/hr.php';

$pdo = db();
$notice = $_SESSION['portal_flash'] ?? null;
unset($_SESSION['portal_flash']);
$errors = [];
$portalEmployeeId = (int)($_SESSION['employee_portal_id'] ?? 0);
if ($portalEmployeeId > 0 && (int)($_SESSION['employee_portal_last_seen'] ?? 0) < time() - 1800) {
    unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen']);
    $portalEmployeeId = 0;
}
if ($portalEmployeeId > 0) {
    $currentPhone = $pdo->prepare('SELECT phone FROM employees WHERE id=?');
    $currentPhone->execute([$portalEmployeeId]);
    $storedPhone = $currentPhone->fetchColumn();
    if ($storedPhone === false || preg_replace('/\D+/', '', (string)$storedPhone) !== (string)($_SESSION['employee_portal_phone'] ?? '')) {
        unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen'], $_SESSION['employee_portal_phone']);
        $portalEmployeeId = 0;
    }
}

$setNotice = static function (string $message, string $type = 'ok'): void {
    $_SESSION['portal_flash'] = [$message, $type];
};
$normalizePhone = static fn(string $phone): string => preg_replace('/\D+/', '', $phone);
$rateLimit = static function (string $subject, int $limit) use ($pdo): bool {
    $key = hash_hmac('sha256', $subject, envv('DB_PASS', envv('DB_PASSWORD', 'portal-rate-limit')));
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT IGNORE INTO employee_portal_rate_limits(rate_key,window_started_at,attempts) VALUES(?,NOW(),0)")
            ->execute([$key]);
        $stmt = $pdo->prepare('SELECT window_started_at,attempts FROM employee_portal_rate_limits WHERE rate_key=? FOR UPDATE');
        $stmt->execute([$key]);
        $state = $stmt->fetch();
        $window = strtotime((string)$state['window_started_at']);
        if ($window < time() - 3600) {
            $pdo->prepare('UPDATE employee_portal_rate_limits SET window_started_at=NOW(),attempts=1,blocked_until=NULL WHERE rate_key=?')
                ->execute([$key]);
            $allowed = true;
        } elseif ((int)$state['attempts'] >= $limit) {
            $allowed = false;
        } else {
            $pdo->prepare('UPDATE employee_portal_rate_limits SET attempts=attempts+1 WHERE rate_key=?')->execute([$key]);
            $allowed = true;
        }
        $pdo->commit();
        return $allowed;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $storedLeavePath = null;
    try {
        checkCsrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'request_code') {
            $phoneValue = $_POST['phone'] ?? '';
            if (!is_scalar($phoneValue)) throw new RuntimeException('Número inválido.');
            $phone = $normalizePhone((string)$phoneValue);
            if (strlen($phone) < 10 || strlen($phone) > 15) throw new RuntimeException('Informe o número de WhatsApp com DDI e DDD.');
            if (!$rateLimit('ip:' . clientIp(), 10) || !$rateLimit('phone:' . $phone, 3)) {
                throw new RuntimeException('Limite de solicitações atingido. Aguarde uma hora antes de tentar novamente.');
            }
            $find = $pdo->prepare("SELECT id,name,phone FROM employees WHERE REGEXP_REPLACE(phone,'[^0-9]','')=?");
            $find->execute([$phone]);
            $matches = $find->fetchAll();
            $employee = count($matches) === 1 ? $matches[0] : null;
            if ($employee) {
                $recent = $pdo->prepare('SELECT id FROM employee_portal_codes WHERE employee_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 60 SECOND) LIMIT 1');
                $recent->execute([(int)$employee['id']]);
                if (!$recent->fetchColumn()) {
                    $code = (string)random_int(100000, 999999);
                    $pdo->prepare('UPDATE employee_portal_codes SET consumed_at=NOW() WHERE employee_id=? AND consumed_at IS NULL')
                        ->execute([(int)$employee['id']]);
                    $pdo->prepare('INSERT INTO employee_portal_codes(employee_id,code_hash,expires_at,request_ip,created_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 10 MINUTE),?,NOW())')
                        ->execute([(int)$employee['id'], password_hash($code, PASSWORD_DEFAULT), clientIp()]);
                    $sent = wahaSendText((string)$employee['phone'], "Seu código de acesso ao Portal do Funcionário é {$code}. Ele expira em 10 minutos e só pode ser usado uma vez. Se você não solicitou este código, ignore esta mensagem.");
                    if (!$sent['ok']) {
                        $pdo->prepare('UPDATE employee_portal_codes SET consumed_at=NOW() WHERE employee_id=? AND consumed_at IS NULL')
                            ->execute([(int)$employee['id']]);
                        error_log('Falha ao enviar código do portal do funcionário: ' . $sent['error']);
                        throw new RuntimeException('Não foi possível enviar o código agora. Tente novamente mais tarde.');
                    }
                }
            }
            $setNotice('Se o número estiver cadastrado, enviaremos um código pelo WhatsApp. O código expira em 10 minutos.');
        } elseif ($action === 'verify_code') {
            $phoneValue = $_POST['phone'] ?? '';
            $codeValue = $_POST['code'] ?? '';
            if (!is_scalar($phoneValue) || !is_scalar($codeValue)) throw new RuntimeException('Código inválido ou expirado.');
            $phone = $normalizePhone((string)$phoneValue);
            $code = trim((string)$codeValue);
            if (strlen($phone) < 10 || strlen($phone) > 15 || !preg_match('/^\d{6}$/', $code)) throw new RuntimeException('Código inválido ou expirado.');
            if (!$rateLimit('verify-ip:' . clientIp(), 20)) throw new RuntimeException('Muitas tentativas. Aguarde uma hora antes de tentar novamente.');
            $find = $pdo->prepare("SELECT id,phone FROM employees WHERE REGEXP_REPLACE(phone,'[^0-9]','')=?");
            $find->execute([$phone]);
            $matches = $find->fetchAll();
            if (count($matches) !== 1) throw new RuntimeException('Código inválido ou expirado.');
            $employeeId = (int)$matches[0]['id'];
            $pdo->beginTransaction();
            try {
                $findCode = $pdo->prepare('SELECT id,code_hash,attempts FROM employee_portal_codes WHERE employee_id=? AND consumed_at IS NULL AND expires_at>NOW() ORDER BY id DESC LIMIT 1 FOR UPDATE');
                $findCode->execute([$employeeId]);
                $storedCode = $findCode->fetch();
                if (!$storedCode || (int)$storedCode['attempts'] >= 5 || !password_verify($code, (string)$storedCode['code_hash'])) {
                    if ($storedCode) {
                        $attempts = (int)$storedCode['attempts'] + 1;
                        $pdo->prepare('UPDATE employee_portal_codes SET attempts=?,consumed_at=IF(? >= 5,NOW(),consumed_at) WHERE id=?')
                            ->execute([$attempts, $attempts, $storedCode['id']]);
                    }
                    $pdo->commit();
                    throw new RuntimeException('Código inválido ou expirado.');
                }
                $pdo->prepare('UPDATE employee_portal_codes SET consumed_at=NOW() WHERE id=?')->execute([$storedCode['id']]);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            unset($_SESSION['admin_id']);
            session_regenerate_id(true);
            $_SESSION['employee_portal_id'] = $employeeId;
            $_SESSION['employee_portal_last_seen'] = time();
            $_SESSION['employee_portal_phone'] = preg_replace('/\D+/', '', (string)$matches[0]['phone']);
            $setNotice('Acesso ao portal iniciado.');
        } elseif ($action === 'request_leave') {
            if ($portalEmployeeId < 1) throw new RuntimeException('Entre no portal para continuar.');
            $type = (string)($_POST['leave_type'] ?? '');
            $startsOn = (string)($_POST['starts_on'] ?? '');
            $endsOn = (string)($_POST['ends_on'] ?? '');
            $reasonValue = $_POST['reason'] ?? '';
            if (!is_scalar($reasonValue) || !in_array($type, ['Ferias', 'Medica', 'Familiar', 'Licenca', 'Outro'], true)) {
                throw new RuntimeException('Confira o tipo e o motivo da solicitação.');
            }
            foreach ([$startsOn, $endsOn] as $dateValue) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
                if (!$date || $date->format('Y-m-d') !== $dateValue) throw new RuntimeException('Informe um período válido.');
            }
            if ($endsOn < $startsOn) throw new RuntimeException('A data final deve ser igual ou posterior à inicial.');
            $reason = trim((string)$reasonValue);
            if (mb_strlen($reason) > 1000) throw new RuntimeException('O motivo ultrapassa o limite permitido.');
            $overlap = $pdo->prepare("SELECT id FROM employee_leave_requests WHERE employee_id=? AND status IN ('Solicitada','Aprovada') AND starts_on<=? AND ends_on>=? LIMIT 1");
            $overlap->execute([$portalEmployeeId, $endsOn, $startsOn]);
            if ($overlap->fetchColumn()) throw new RuntimeException('Já existe uma solicitação ou período aprovado que conflita com estas datas.');
            $leaveFile = null;
            $upload = $_FILES['supporting_document'] ?? null;
            if (is_array($upload) && isset($upload['error'])) {
                if (!is_scalar($upload['error'])) throw new RuntimeException('Anexo inválido.');
                $uploadError = (int)$upload['error'];
                if ($uploadError !== UPLOAD_ERR_NO_FILE) {
                    if ($uploadError !== UPLOAD_ERR_OK) throw new RuntimeException('Não foi possível receber o documento. Tente novamente.');
                    $tmpName = $upload['tmp_name'] ?? '';
                    $size = $upload['size'] ?? 0;
                    if (!is_scalar($tmpName) || !is_scalar($size) || (int)$size < 1 || (int)$size > 10 * 1024 * 1024 || !is_uploaded_file((string)$tmpName)) {
                        throw new RuntimeException('O anexo deve ter até 10 MB e ser enviado pelo formulário.');
                    }
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$tmpName);
                    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) throw new RuntimeException('O anexo deve ser PDF, JPEG ou PNG.');
                    $leaveFile = ['tmp_name' => (string)$tmpName, 'size' => (int)$size, 'mime' => $mime];
                }
            } elseif (isset($_FILES['supporting_document'])) {
                throw new RuntimeException('Não foi possível ler o documento anexado.');
            }
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO employee_leave_requests(employee_id,leave_type,starts_on,ends_on,reason,status,created_at,updated_at) VALUES(?,?,?,?,?,'Solicitada',NOW(),NOW())")
                ->execute([$portalEmployeeId, $type, $startsOn, $endsOn, $reason ?: null]);
            $leaveId = (int)$pdo->lastInsertId();
            if ($leaveFile !== null) {
                $storageDirectory = dirname(__DIR__) . '/storage/employee-documents';
                if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
                    throw new RuntimeException('Não foi possível preparar o armazenamento privado.');
                }
                chmod($storageDirectory, 0700);
                $storageKey = bin2hex(random_bytes(32));
                $storedLeavePath = $storageDirectory . '/' . $storageKey;
                if (!move_uploaded_file($leaveFile['tmp_name'], $storedLeavePath)) throw new RuntimeException('Falha ao armazenar o documento.');
                chmod($storedLeavePath, 0600);
                $pdo->prepare('INSERT INTO employee_leave_documents(leave_request_id,storage_key,content_type,file_size,uploaded_at) VALUES(?,?,?,?,NOW())')
                    ->execute([$leaveId, $storageKey, $leaveFile['mime'], $leaveFile['size']]);
            }
            $pdo->commit();
            $setNotice('Solicitação enviada ao RH para análise.');
        } elseif ($action === 'request_profile_change') {
            if ($portalEmployeeId < 1) throw new RuntimeException('Entre no portal para continuar.');
            $allowedFields = ['phone', 'email', 'address_zip', 'address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state'];
            $fieldLimits = ['phone' => 30, 'email' => 190, 'address_zip' => 12, 'address_street' => 160, 'address_number' => 20, 'address_complement' => 100, 'address_district' => 100, 'address_city' => 120, 'address_state' => 2];
            $field = (string)($_POST['field_name'] ?? '');
            $valueInput = $_POST['proposed_value'] ?? '';
            if (!in_array($field, $allowedFields, true) || !is_scalar($valueInput)) throw new RuntimeException('Campo inválido.');
            $value = trim((string)$valueInput);
            if (mb_strlen($value) > $fieldLimits[$field]) throw new RuntimeException('O valor informado é muito longo para este campo.');
            if ($field === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail válido.');
            if ($field === 'phone' && (strlen($normalizePhone($value)) < 10 || strlen($normalizePhone($value)) > 15)) throw new RuntimeException('Informe um telefone com DDI e DDD.');
            if ($field === 'address_state' && $value !== '' && !in_array(strtoupper($value), ['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO'], true)) {
                throw new RuntimeException('Informe uma UF válida.');
            }
            if ($field === 'address_state') $value = strtoupper($value);
            $pending = $pdo->prepare("SELECT id FROM employee_profile_change_requests WHERE employee_id=? AND field_name=? AND status='Pendente' LIMIT 1");
            $pending->execute([$portalEmployeeId, $field]);
            if ($pending->fetchColumn()) throw new RuntimeException('Já existe uma solicitação pendente para este campo.');
            $pdo->prepare("INSERT INTO employee_profile_change_requests(employee_id,field_name,proposed_value,created_at) VALUES(?,?,?,NOW())")
                ->execute([$portalEmployeeId, $field, $value ?: null]);
            $setNotice('Alteração encaminhada ao RH para aprovação.');
        } else {
            throw new RuntimeException('Ação inválida.');
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($storedLeavePath !== null && is_file($storedLeavePath)) unlink($storedLeavePath);
        $errors[] = $error instanceof RuntimeException ? $error->getMessage() : 'Não foi possível concluir a operação.';
    }
    if (!$errors && isset($_SESSION['employee_portal_id'])) {
        header('Location: employee_portal.php');
        exit;
    }
    if (!$errors && isset($_SESSION['portal_flash'])) {
        $notice = $_SESSION['portal_flash'];
        unset($_SESSION['portal_flash']);
    }
}

$employee = null;
$myLeaves = $myPayroll = $myTimesheets = $myChanges = $myDocuments = [];
if ($portalEmployeeId > 0 && isset($_SESSION['employee_portal_id'])) {
    $_SESSION['employee_portal_last_seen'] = time();
    $find = $pdo->prepare('SELECT id,name,phone,email,job_title,department,employment_status FROM employees WHERE id=?');
    $find->execute([$portalEmployeeId]);
    $employee = $find->fetch();
    if (!$employee) {
        unset($_SESSION['employee_portal_id'], $_SESSION['employee_portal_last_seen']);
        $portalEmployeeId = 0;
    } else {
        $query = $pdo->prepare('SELECT l.*,d.id AS document_id FROM employee_leave_requests l LEFT JOIN employee_leave_documents d ON d.leave_request_id=l.id WHERE l.employee_id=? ORDER BY l.created_at DESC LIMIT 30');
        $query->execute([$portalEmployeeId]);
        $myLeaves = $query->fetchAll();
        $query = $pdo->prepare("SELECT e.id,e.employee_name,e.base_salary,e.gross_amount,e.deduction_amount,e.net_amount,p.name,p.payment_date,p.period_start,p.period_end,p.status FROM payroll_entries e JOIN payroll_periods p ON p.id=e.payroll_period_id WHERE e.employee_id=? AND p.status='Paga' ORDER BY p.period_end DESC LIMIT 24");
        $query->execute([$portalEmployeeId]);
        $myPayroll = $query->fetchAll();
        foreach ($myPayroll as &$payroll) {
            $query = $pdo->prepare('SELECT item_type,description,amount FROM payroll_items WHERE payroll_entry_id=? ORDER BY id');
            $query->execute([(int)$payroll['id']]);
            $payroll['items'] = $query->fetchAll();
        }
        unset($payroll);
        $query = $pdo->prepare('SELECT period_start,period_end,worked_minutes,missing_punch_days,status,approved_at FROM timesheet_closures WHERE employee_id=? ORDER BY period_end DESC LIMIT 24');
        $query->execute([$portalEmployeeId]);
        $myTimesheets = $query->fetchAll();
        $query = $pdo->prepare('SELECT field_name,proposed_value,status,created_at FROM employee_profile_change_requests WHERE employee_id=? ORDER BY created_at DESC LIMIT 20');
        $query->execute([$portalEmployeeId]);
        $myChanges = $query->fetchAll();
        $query = $pdo->prepare('SELECT id,document_type,issued_on,expires_on,uploaded_at FROM employee_documents WHERE employee_id=? ORDER BY uploaded_at DESC,id DESC');
        $query->execute([$portalEmployeeId]);
        $myDocuments = $query->fetchAll();
    }
}
$csrf = csrfToken();
?><!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Portal do funcionário · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"></head>
<body class="login-page"><main class="login-card employee-portal">
<a href="login.php" class="brand"><span class="brand-mark">PJ</span><span>Ponto Jornada<small>PORTAL DO FUNCIONÁRIO</small></span></a>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<?php foreach ($errors as $error): ?><div class="notice error"><?=e($error)?></div><?php endforeach; ?>
<?php if (!$employee): ?>
    <p class="eyebrow">ACESSO PESSOAL</p><h1>Entrar com WhatsApp</h1><p class="muted">Informe o telefone cadastrado. Enviaremos um código temporário pelo WhatsApp.</p>
    <form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="request_code"><label>WhatsApp com DDI e DDD<input name="phone" type="tel" autocomplete="tel" required maxlength="30" placeholder="+55 11 99999-9999"></label><button class="button primary full">Enviar código</button></form>
    <form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="verify_code"><label>Telefone usado na solicitação<input name="phone" type="tel" autocomplete="tel" required maxlength="30"></label><label>Código de 6 dígitos<input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label><button class="button secondary full">Validar código</button></form>
    <p class="small muted">O código expira em 10 minutos, é de uso único e o acesso termina após 30 minutos de inatividade.</p>
<?php else: ?>
    <p class="eyebrow">ÁREA DO FUNCIONÁRIO</p><h1>Olá, <?=e($employee['name'])?></h1><p class="muted"><?=e($employee['job_title'] ?? 'Funcionário')?> · Situação: <?=e($employee['employment_status'])?></p>
    <form method="post" action="employee_logout.php" class="portal-logout"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><button class="button secondary">Sair do portal</button></form>
    <section class="portal-section"><h2>Solicitar férias ou afastamento</h2><form method="post" enctype="multipart/form-data" class="portal-form"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="request_leave"><label>Tipo<select name="leave_type" required><option value="Ferias">Férias</option><option value="Medica">Médico</option><option value="Familiar">Familiar</option><option value="Licenca">Licença</option><option value="Outro">Outro</option></select></label><label>De<input type="date" name="starts_on" required></label><label>Até<input type="date" name="ends_on" required></label><label>Motivo (opcional)<textarea name="reason" maxlength="1000"></textarea></label><label>Comprovante (opcional, PDF/JPEG/PNG até 10 MB)<input type="file" name="supporting_document" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></label><button class="button primary">Enviar para aprovação</button></form></section>
    <section class="portal-section"><h2>Meus pedidos de ausência</h2><div class="table-wrap"><table><thead><tr><th>Tipo</th><th>Período</th><th>Status</th><th>Comprovante</th></tr></thead><tbody><?php if (!$myLeaves): ?><tr><td colspan="4" class="empty">Nenhuma solicitação.</td></tr><?php endif; foreach ($myLeaves as $leave): ?><tr><td><?=e($leave['leave_type'])?></td><td><?=e(date('d/m/Y', strtotime($leave['starts_on'])))?>–<?=e(date('d/m/Y', strtotime($leave['ends_on'])))?></td><td><?=e($leave['status'])?></td><td><?=$leave['document_id']?'<a href="download_leave_document.php?id='.(int)$leave['document_id'].'">Baixar</a>':'—'?></td></tr><?php endforeach; ?></tbody></table></div></section>
    <section class="portal-section"><h2>Meus holerites</h2><div class="table-wrap"><table><thead><tr><th>Competência</th><th>Proventos</th><th>Descontos</th><th>Líquido</th><th>Detalhes</th></tr></thead><tbody><?php if (!$myPayroll): ?><tr><td colspan="5" class="empty">Nenhum holerite publicado.</td></tr><?php endif; foreach ($myPayroll as $row): ?><tr><td><?=e($row['name'])?> · <?=e(date('d/m/Y', strtotime($row['payment_date'] ?? $row['period_end'])))?></td><td>R$ <?=number_format((float)$row['gross_amount'],2,',','.')?></td><td>R$ <?=number_format((float)$row['deduction_amount'],2,',','.')?></td><td><strong>R$ <?=number_format((float)$row['net_amount'],2,',','.')?></strong></td><td><ul><?php foreach ($row['items'] as $item): ?><li><?=e($item['item_type'])?>: <?=e($item['description'])?> — R$ <?=number_format((float)$item['amount'],2,',','.')?></li><?php endforeach; ?></ul></td></tr><?php endforeach; ?></tbody></table></div></section>
    <section class="portal-section"><h2>Fechamento de jornada</h2><div class="table-wrap"><table><thead><tr><th>Período</th><th>Horas apuradas</th><th>Dias incompletos</th><th>Status</th></tr></thead><tbody><?php if (!$myTimesheets): ?><tr><td colspan="4" class="empty">Nenhum período fechado.</td></tr><?php endif; foreach ($myTimesheets as $row): ?><tr><td><?=e(date('d/m/Y', strtotime($row['period_start'])))?>–<?=e(date('d/m/Y', strtotime($row['period_end'])))?></td><td><?=intdiv((int)$row['worked_minutes'],60)?>h <?=sprintf('%02d',(int)$row['worked_minutes']%60)?></td><td><?=(int)$row['missing_punch_days']?></td><td><?=e($row['status'])?></td></tr><?php endforeach; ?></tbody></table></div></section>
    <section class="portal-section"><h2>Solicitar correção de dados</h2><form method="post" class="portal-form"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="request_profile_change"><label>Campo<select name="field_name"><option value="phone">Telefone</option><option value="email">E-mail</option><option value="address_zip">CEP</option><option value="address_street">Logradouro</option><option value="address_number">Número</option><option value="address_complement">Complemento</option><option value="address_district">Bairro</option><option value="address_city">Cidade</option><option value="address_state">UF</option></select></label><label>Novo valor<input name="proposed_value" maxlength="190" required></label><button class="button secondary">Enviar ao RH</button></form><ul class="portal-changes"><?php foreach ($myChanges as $change): ?><li><?=e($change['field_name'])?>: <?=e($change['status'])?> · <?=e($change['created_at'])?></li><?php endforeach; ?></ul></section>
    <section class="portal-section"><h2>Meus documentos</h2><ul><?php if (!$myDocuments): ?><li>Nenhum arquivo disponível.</li><?php endif; foreach ($myDocuments as $document): ?><li><a href="download_employee_document.php?id=<?=(int)$document['id']?>"><?=e($document['document_type'])?></a> · enviado <?=e(date('d/m/Y',strtotime($document['uploaded_at'])))?><?=!empty($document['expires_on'])?' · validade '.e(date('d/m/Y',strtotime($document['expires_on']))):''?></li><?php endforeach; ?></ul></section>
    <section class="portal-section"><h2>Solicitar correção de dados</h2><form method="post" class="portal-form"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="request_profile_change"><label>Campo<select name="field_name"><option value="phone">Telefone</option><option value="email">E-mail</option><option value="address_zip">CEP</option><option value="address_street">Logradouro</option><option value="address_number">Número</option><option value="address_complement">Complemento</option><option value="address_district">Bairro</option><option value="address_city">Cidade</option><option value="address_state">UF</option></select></label><label>Novo valor<input name="proposed_value" maxlength="190" required></label><button class="button secondary">Enviar ao RH</button></form><ul class="portal-changes"><?php foreach ($myChanges as $change): ?><li><?=e($change['field_name'])?>: <?=e($change['status'])?> · <?=e($change['created_at'])?></li><?php endforeach; ?></ul></section>
<?php endif; ?>
</main></body></html>
