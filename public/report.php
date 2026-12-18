<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
requireLogin();
$admin = currentAdmin();

$from = (string)($_GET['from'] ?? date('Y-m-01'));
$to = (string)($_GET['to'] ?? date('Y-m-d'));
$employeeId = (int)($_GET['employee_id'] ?? 0);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
    http_response_code(400);
    exit('Período inválido.');
}

$sql = "SELECT r.id,r.work_date,e.name,e.phone,r.event_type,r.status,r.requested_at,r.registrado_em,
        r.whatsapp_status,r.erro_envio,r.protocolo,r.origem,r.location_latitude,r.location_longitude,r.location_received_at,
        (SELECT GROUP_CONCAT(CONCAT(a.justificativa,' (',a.criado_em,')') ORDER BY a.criado_em SEPARATOR ' | ')
         FROM ajustes_ponto a WHERE a.marcacao_id=r.id) AS ajustes
        FROM time_requests r JOIN employees e ON e.id=r.employee_id
        WHERE r.work_date BETWEEN ? AND ?";
$args = [$from, $to];
if ($admin['role'] === 'supervisor') {
    $sql .= ' AND e.supervisor_id=?';
    $args[] = (int)$admin['id'];
}
if ($employeeId > 0) {
    $sql .= ' AND e.id=?';
    $args[] = $employeeId;
}
$sql .= ' ORDER BY r.work_date,e.name,r.horario_previsto,r.id';
$stmt = db()->prepare($sql);
$stmt->execute($args);
$rows = $stmt->fetchAll();
foreach ($rows as &$row) $row['origem'] = originLabel((string)$row['origem']);
unset($row);
$employeeOptionsQuery = $admin['role'] === 'supervisor'
    ? db()->prepare('SELECT id,name FROM employees WHERE supervisor_id=? ORDER BY name')
    : db()->prepare('SELECT id,name FROM employees ORDER BY name');
if ($admin['role'] === 'supervisor') $employeeOptionsQuery->execute([(int)$admin['id']]);
else $employeeOptionsQuery->execute();
$employeeOptions = $employeeOptionsQuery->fetchAll();

if (($_GET['download'] ?? '') === 'csv') {
    $filename = 'relatorio-ponto-' . $from . '-' . $to . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Data', 'Funcionário', 'WhatsApp', 'Etapa', 'Status', 'Solicitado em', 'Registrado em', 'Protocolo', 'Origem', 'Localização', 'Localização recebida em', 'Ajustes', 'Envio WhatsApp', 'Erro de envio'], ';');
    foreach ($rows as $row) {
        $values = [
            date('d/m/Y', strtotime($row['work_date'])),
            $row['name'],
            $row['phone'],
            eventLabel($row['event_type']),
            $row['status'],
            $row['requested_at'],
            $row['registrado_em'] ?? '',
            $row['protocolo'] ?? '',
            $row['origem'],
            $row['location_latitude'] !== null && $row['location_longitude'] !== null
                ? 'https://maps.google.com/?q=' . $row['location_latitude'] . ',' . $row['location_longitude']
                : '',
            $row['location_received_at'] !== null
                ? date('d/m/Y H:i:s', strtotime($row['location_received_at']))
                : '',
            $row['ajustes'] ?? '',
            $row['whatsapp_status'],
            $row['erro_envio'] ?? '',
        ];
        foreach ($values as &$value) {
            $value = (string)$value;
            if (preg_match('/^[=+\-@]/', $value)) $value = "'" . $value;
        }
        unset($value);
        fputcsv($out, $values, ';');
    }
    fclose($out);
    exit;
}
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Relatório · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"></head><body><header class="topbar"><a class="brand" href="<?= $admin['role'] === 'supervisor' ? 'supervisor.php' : 'index.php' ?>"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>RELATÓRIOS</small></span></a><nav><a href="<?= $admin['role'] === 'supervisor' ? 'supervisor.php' : 'index.php' ?>">Voltar ao painel</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header><main class="container"><section class="welcome"><div><p class="eyebrow">RELATÓRIO SOB SOLICITAÇÃO</p><h1>Marcações no período</h1><p class="muted"><?=e(date('d/m/Y', strtotime($from)))?> a <?=e(date('d/m/Y', strtotime($to)))?> · <?=count($rows)?> registros</p></div><a class="button primary" href="?<?=e(http_build_query(['from' => $from, 'to' => $to, 'employee_id' => $employeeId ?: '', 'download' => 'csv']))?>">Baixar CSV</a></section><section class="panel"><form class="report-filter" method="get"><label>De<input type="date" name="from" value="<?=e($from)?>" required></label><label>Até<input type="date" name="to" value="<?=e($to)?>" required></label><label>Funcionário<select name="employee_id"><option value="">Todos</option><?php foreach ($employeeOptions as $employee): ?><option value="<?=(int)$employee['id']?>" <?=$employeeId === (int)$employee['id'] ? 'selected' : ''?>><?=e($employee['name'])?></option><?php endforeach; ?></select></label><button class="button secondary">Atualizar</button></form><div class="table-wrap"><table><thead><tr><th>Data</th><th>Funcionário</th><th>Etapa</th><th>Registrado</th><th>Protocolo</th><th>Origem</th><th>Localização</th><th>Status</th><th>Ajustes</th></tr></thead><tbody><?php if (!$rows): ?><tr><td colspan="9" class="empty">Nenhum registro nesse filtro.</td></tr><?php endif; foreach ($rows as $row): ?><tr><td><?=e(date('d/m/Y', strtotime($row['work_date'])))?></td><td><?=e($row['name'])?></td><td><?=e(eventLabel($row['event_type']))?></td><td><?=$row['registrado_em'] ? e(date('d/m/Y H:i:s', strtotime($row['registrado_em']))) : '—'?></td><td><?=e((string)($row['protocolo'] ?? '—'))?></td><td><?=e($row['origem'])?></td><td><?php if ($row['location_latitude'] !== null && $row['location_longitude'] !== null): ?><a href="https://maps.google.com/?q=<?=e((string)$row['location_latitude'])?>,<?=e((string)$row['location_longitude'])?>" target="_blank" rel="noopener noreferrer">Mapa · <?=e(date('H:i:s', strtotime($row['location_received_at'])))?></a><?php else: ?>—<?php endif; ?></td><td><span class="badge <?=$row['status'] === 'Ativo' ? 'green' : 'amber'?>"><?=e($row['status'])?></span></td><td><?=e($row['ajustes'] ?? '—')?></td></tr><?php endforeach; ?></tbody></table></div></section></main></body></html>
