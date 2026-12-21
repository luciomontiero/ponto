<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

function employeeDocumentTypes(): array {
    return [
        'cpf' => ['label' => 'CPF (situação regular)', 'conditional' => false],
        'rg_cin' => ['label' => 'RG ou CIN (frente e verso)', 'conditional' => false],
        'residencia' => ['label' => 'Comprovante de residência (últimos 3 meses, com CEP)', 'conditional' => false],
        'pis_pasep_nit' => ['label' => 'PIS/PASEP/NIT', 'conditional' => false],
        'ctps_digital' => ['label' => 'Carteira de Trabalho Digital', 'conditional' => false],
        'titulo_eleitor' => ['label' => 'Título de Eleitor ou quitação eleitoral', 'conditional' => false],
        'reservista' => ['label' => 'Certificado de Reservista (homens de 18 a 45 anos)', 'conditional' => true],
        'escolaridade' => ['label' => 'Comprovante de escolaridade (se exigido pelo cargo)', 'conditional' => true],
        'cnh' => ['label' => 'CNH válida (se o cargo exigir direção)', 'conditional' => true],
        'conselho_classe' => ['label' => 'Registro no Conselho de Classe (se aplicável)', 'conditional' => true],
        'casamento' => ['label' => 'Certidão de Casamento (se aplicável)', 'conditional' => true],
        'dependentes' => ['label' => 'Certidão de nascimento e CPF dos dependentes (se aplicável)', 'conditional' => true],
        'vacina_filhos' => ['label' => 'Vacinação dos filhos menores de 7 anos (se aplicável)', 'conditional' => true],
        'escola_filhos' => ['label' => 'Comprovante escolar dos filhos de 7 a 14 anos (se aplicável)', 'conditional' => true],
        'laudo_pcd' => ['label' => 'Laudo caracterizador de deficiência (se aplicável)', 'conditional' => true],
        'aso' => ['label' => 'ASO admissional', 'conditional' => false],
    ];
}

function ensureEmployeeDocumentChecklist(PDO $pdo, int $employeeId): void {
    $insert = $pdo->prepare("INSERT IGNORE INTO employee_document_checklist(employee_id,document_type,status,updated_at) VALUES(?,?,?,NOW())");
    foreach (employeeDocumentTypes() as $type => $document) {
        $insert->execute([$employeeId, $type, $document['conditional'] ? 'Nao_aplicavel' : 'Pendente']);
    }
}

function acquireEmployeeAttendanceLock(PDO $pdo, int $employeeId, int $timeout = 15): string {
    if ($employeeId < 1) throw new RuntimeException('Funcionário inválido.');
    $lockName = 'wa-employee-' . $employeeId;
    $lock = $pdo->prepare('SELECT GET_LOCK(?,?)');
    $lock->execute([$lockName, $timeout]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Não foi possível bloquear os agendamentos deste funcionário. Tente novamente.');
    return $lockName;
}

function releaseEmployeeAttendanceLock(PDO $pdo, string $lockName): void {
    $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $release->execute([$lockName]);
}

function cancelEmployeePendingAttendance(PDO $pdo, int $employeeId): array {
    $requests = $pdo->prepare("UPDATE time_requests SET status='Cancelado',token=NULL,token_expira=NULL WHERE employee_id=? AND registrado_em IS NULL AND status<>'Cancelado'");
    $requests->execute([$employeeId]);
    $confirmations = $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND status='Aguardando'");
    $confirmations->execute([$employeeId]);
    return ['requests' => $requests->rowCount(), 'confirmations' => $confirmations->rowCount()];
}

function cancelEmployeeAttendance(PDO $pdo, int $employeeId): array {
    $pending = cancelEmployeePendingAttendance($pdo, $employeeId);
    $schedules = $pdo->prepare('DELETE FROM schedules WHERE employee_id=?');
    $schedules->execute([$employeeId]);
    $pdo->prepare('UPDATE employees SET schedule_template_id=NULL WHERE id=?')->execute([$employeeId]);
    return ['requests' => $pending['requests'], 'confirmations' => $pending['confirmations'], 'schedules' => $schedules->rowCount()];
}

function employeeHasApprovedLeave(PDO $pdo, int $employeeId, string $workDate): bool {
    $stmt = $pdo->prepare("SELECT id FROM employee_leave_requests WHERE employee_id=? AND status='Aprovada' AND starts_on<=? AND ends_on>=? LIMIT 1");
    $stmt->execute([$employeeId, $workDate, $workDate]);
    return (bool)$stmt->fetchColumn();
}

function cancelEmployeeAttendanceForLeave(PDO $pdo, int $employeeId, string $startsOn, string $endsOn): array {
    $requests = $pdo->prepare("UPDATE time_requests SET status='Cancelado',token=NULL,token_expira=NULL WHERE employee_id=? AND work_date BETWEEN ? AND ? AND registrado_em IS NULL AND status<>'Cancelado'");
    $requests->execute([$employeeId, $startsOn, $endsOn]);
    $confirmations = $pdo->prepare("UPDATE whatsapp_reply_confirmations SET status='Cancelado' WHERE employee_id=? AND work_date BETWEEN ? AND ? AND status='Aguardando'");
    $confirmations->execute([$employeeId, $startsOn, $endsOn]);
    return ['requests' => $requests->rowCount(), 'confirmations' => $confirmations->rowCount()];
}

function recordEmployeeHrEvent(PDO $pdo, int $employeeId, string $type, string $effectiveOn, string $summary, ?array $before = null, ?array $after = null): void {
    $stmt = $pdo->prepare('INSERT INTO employee_hr_events(employee_id,event_type,effective_on,summary,before_data,after_data,created_by,created_at) VALUES(?,?,?,?,?,?,?,NOW())');
    $stmt->execute([
        $employeeId,
        $type,
        $effectiveOn,
        mb_substr($summary, 0, 500),
        $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        currentAdmin()['id'] ?? null,
    ]);
}
