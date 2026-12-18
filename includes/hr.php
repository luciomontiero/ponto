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
    ];
}

function ensureEmployeeDocumentChecklist(PDO $pdo, int $employeeId): void {
    $insert = $pdo->prepare("INSERT IGNORE INTO employee_document_checklist(employee_id,document_type,status,updated_at) VALUES(?,?,?,NOW())");
    foreach (employeeDocumentTypes() as $type => $document) {
        $insert->execute([$employeeId, $type, $document['conditional'] ? 'Nao_aplicavel' : 'Pendente']);
    }
}
