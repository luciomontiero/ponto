<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/hr.php';
requireRole('rh');

$pdo = db();
$states = [
    'AC' => 'Acre', 'AL' => 'Alagoas', 'AP' => 'Amapá', 'AM' => 'Amazonas',
    'BA' => 'Bahia', 'CE' => 'Ceará', 'DF' => 'Distrito Federal', 'ES' => 'Espírito Santo',
    'GO' => 'Goiás', 'MA' => 'Maranhão', 'MT' => 'Mato Grosso', 'MS' => 'Mato Grosso do Sul',
    'MG' => 'Minas Gerais', 'PA' => 'Pará', 'PB' => 'Paraíba', 'PR' => 'Paraná',
    'PE' => 'Pernambuco', 'PI' => 'Piauí', 'RJ' => 'Rio de Janeiro', 'RN' => 'Rio Grande do Norte',
    'RS' => 'Rio Grande do Sul', 'RO' => 'Rondônia', 'RR' => 'Roraima', 'SC' => 'Santa Catarina',
    'SP' => 'São Paulo', 'SE' => 'Sergipe', 'TO' => 'Tocantins',
];
$yesNo = ['1' => 'Sim', '0' => 'Não'];
$employmentStatuses = ['Ativo' => 'Ativo', 'Ferias' => 'Férias', 'Afastado' => 'Afastado', 'Desativado' => 'Desativado'];
$sections = [
    'Identificação e dados pessoais' => [
        ['name' => 'name', 'label' => 'Nome completo (sem abreviações)', 'type' => 'text', 'required' => true, 'max' => 160],
        ['name' => 'social_name', 'label' => 'Nome social (se houver)', 'type' => 'text', 'max' => 160],
        ['name' => 'birth_date', 'label' => 'Data de nascimento', 'type' => 'date', 'required' => true],
        ['name' => 'sex', 'label' => 'Sexo', 'type' => 'select', 'required' => true, 'options' => ['Masculino' => 'Masculino', 'Feminino' => 'Feminino', 'Nao_informado' => 'Não informado']],
        ['name' => 'race_color', 'label' => 'Raça/cor (eSocial)', 'type' => 'select', 'required' => true, 'options' => ['Branca' => 'Branca', 'Preta' => 'Preta', 'Parda' => 'Parda', 'Amarela' => 'Amarela', 'Indigena' => 'Indígena', 'Nao_informada' => 'Não informada']],
        ['name' => 'marital_status', 'label' => 'Estado civil', 'type' => 'select', 'required' => true, 'options' => ['Solteiro' => 'Solteiro(a)', 'Casado' => 'Casado(a)', 'Divorciado' => 'Divorciado(a)', 'Separado' => 'Separado(a)', 'Viuvo' => 'Viúvo(a)', 'Uniao_estavel' => 'União estável', 'Outro' => 'Outro']],
        ['name' => 'education_level', 'label' => 'Grau de escolaridade', 'type' => 'select', 'required' => true, 'options' => ['Fundamental_incompleto' => 'Fundamental incompleto', 'Fundamental_completo' => 'Fundamental completo', 'Medio_incompleto' => 'Médio incompleto', 'Medio_completo' => 'Médio completo', 'Superior_incompleto' => 'Superior incompleto', 'Superior_completo' => 'Superior completo', 'Pos_graduacao' => 'Pós-graduação', 'Outro' => 'Outro']],
        ['name' => 'birth_city', 'label' => 'Cidade de nascimento', 'type' => 'text', 'required' => true, 'max' => 120],
        ['name' => 'birth_state', 'label' => 'UF de nascimento', 'type' => 'state', 'required' => true],
        ['name' => 'nationality', 'label' => 'Nacionalidade', 'type' => 'text', 'required' => true, 'max' => 100, 'default' => 'Brasileira'],
        ['name' => 'country_of_origin', 'label' => 'País de origem', 'type' => 'text', 'max' => 100],
        ['name' => 'arrival_date', 'label' => 'Data de chegada ao Brasil (estrangeiro)', 'type' => 'date'],
        ['name' => 'visa_type', 'label' => 'Tipo de visto/autorização (estrangeiro)', 'type' => 'text', 'max' => 100],
        ['name' => 'mother_name', 'label' => 'Nome completo da mãe', 'type' => 'text', 'required' => true, 'max' => 160],
        ['name' => 'father_name', 'label' => 'Nome completo do pai', 'type' => 'text', 'max' => 160],
        ['name' => 'phone', 'label' => 'Telefone/WhatsApp com DDI e DDD', 'type' => 'tel', 'required' => true, 'max' => 30],
        ['name' => 'email', 'label' => 'E-mail pessoal', 'type' => 'email', 'max' => 190],
    ],
    'Endereço' => [
        ['name' => 'address_zip', 'label' => 'CEP', 'type' => 'text', 'required' => true, 'max' => 12],
        ['name' => 'address_street', 'label' => 'Logradouro', 'type' => 'text', 'required' => true, 'max' => 160],
        ['name' => 'address_number', 'label' => 'Número', 'type' => 'text', 'required' => true, 'max' => 20],
        ['name' => 'address_complement', 'label' => 'Complemento', 'type' => 'text', 'max' => 100],
        ['name' => 'address_district', 'label' => 'Bairro', 'type' => 'text', 'required' => true, 'max' => 100],
        ['name' => 'address_city', 'label' => 'Cidade', 'type' => 'text', 'required' => true, 'max' => 120],
        ['name' => 'address_state', 'label' => 'UF', 'type' => 'state', 'required' => true],
    ],
    'Documentação legal e fiscal' => [
        ['name' => 'cpf', 'label' => 'CPF', 'type' => 'cpf', 'required' => true, 'max' => 14],
        ['name' => 'pis_pasep_nit', 'label' => 'PIS/PASEP/NIT', 'type' => 'text', 'max' => 30],
        ['name' => 'ctps_number', 'label' => 'CTPS digital (número/CPF)', 'type' => 'text', 'max' => 30],
        ['name' => 'ctps_series', 'label' => 'CTPS (série, se houver)', 'type' => 'text', 'max' => 30],
        ['name' => 'identity_number', 'label' => 'RG ou CIN (número)', 'type' => 'text', 'required' => true, 'max' => 40],
        ['name' => 'identity_issuer', 'label' => 'Órgão emissor', 'type' => 'text', 'max' => 60],
        ['name' => 'identity_state', 'label' => 'UF do RG/CIN', 'type' => 'state'],
        ['name' => 'identity_issue_date', 'label' => 'Data de expedição do RG/CIN', 'type' => 'date'],
        ['name' => 'voter_title', 'label' => 'Título de eleitor', 'type' => 'text', 'max' => 30],
        ['name' => 'voter_zone', 'label' => 'Zona eleitoral', 'type' => 'text', 'max' => 10],
        ['name' => 'voter_section', 'label' => 'Seção eleitoral', 'type' => 'text', 'max' => 10],
        ['name' => 'reservist_number', 'label' => 'Certificado de reservista (se aplicável)', 'type' => 'text', 'max' => 40],
        ['name' => 'requires_cnh', 'label' => 'O cargo exige CNH?', 'type' => 'select', 'options' => $yesNo],
        ['name' => 'cnh_number', 'label' => 'CNH (número)', 'type' => 'text', 'max' => 40],
        ['name' => 'cnh_category', 'label' => 'CNH (categoria)', 'type' => 'text', 'max' => 20],
        ['name' => 'cnh_expiry', 'label' => 'CNH (validade)', 'type' => 'date'],
    ],
    'Dependentes para IRRF/benefícios' => [],
    'Dados bancários e benefícios' => [
        ['name' => 'bank_name', 'label' => 'Banco', 'type' => 'text', 'max' => 100],
        ['name' => 'bank_branch', 'label' => 'Agência', 'type' => 'text', 'max' => 30],
        ['name' => 'bank_account', 'label' => 'Número da conta', 'type' => 'text', 'max' => 40],
        ['name' => 'bank_account_type', 'label' => 'Tipo de conta', 'type' => 'select', 'options' => ['corrente' => 'Corrente', 'salario' => 'Salário', 'poupanca' => 'Poupança']],
        ['name' => 'pix_key', 'label' => 'Chave PIX (se utilizada)', 'type' => 'text', 'max' => 120],
        ['name' => 'vt_uses', 'label' => 'Utiliza vale-transporte?', 'type' => 'select', 'required' => true, 'options' => $yesNo],
        ['name' => 'vt_lines', 'label' => 'Linhas/operadoras de transporte', 'type' => 'textarea', 'max' => 1000],
        ['name' => 'vt_daily_fare', 'label' => 'Valor diário da passagem (R$)', 'type' => 'decimal', 'max' => 13],
        ['name' => 'other_benefits', 'label' => 'Plano de saúde/odonto, alimentação/refeição e outros benefícios', 'type' => 'textarea', 'max' => 2000],
    ],
    'Dados contratuais e saúde ocupacional (RH)' => [
        ['name' => 'job_title', 'label' => 'Cargo/função', 'type' => 'text', 'required' => true, 'max' => 120],
        ['name' => 'cbo', 'label' => 'CBO', 'type' => 'text', 'max' => 10],
        ['name' => 'department', 'label' => 'Departamento', 'type' => 'text', 'max' => 100],
        ['name' => 'hire_date', 'label' => 'Data de admissão', 'type' => 'date', 'required' => true],
        ['name' => 'base_salary', 'label' => 'Salário base (R$)', 'type' => 'decimal', 'required' => true, 'max' => 13],
        ['name' => 'pay_frequency', 'label' => 'Periodicidade de pagamento', 'type' => 'select', 'required' => true, 'options' => ['Mensal' => 'Mensal', 'Quinzenal' => 'Quinzenal', 'Semanal' => 'Semanal', 'Outra' => 'Outra']],
        ['name' => 'work_schedule', 'label' => 'Jornada, horários e escala contratual', 'type' => 'textarea', 'required' => true, 'max' => 2000],
        ['name' => 'contract_type', 'label' => 'Tipo de contrato', 'type' => 'select', 'required' => true, 'options' => ['Indeterminado' => 'Prazo indeterminado', 'Experiencia' => 'Experiência', 'Determinado' => 'Prazo determinado', 'Intermitente' => 'Intermitente', 'Temporario' => 'Temporário', 'Aprendiz' => 'Aprendiz', 'Estagio' => 'Estágio', 'Outro' => 'Outro']],
        ['name' => 'contract_end_date', 'label' => 'Término do contrato (se aplicável)', 'type' => 'date'],
        ['name' => 'aso_fit_status', 'label' => 'ASO admissional', 'type' => 'select', 'options' => ['Pendente' => 'Pendente', 'Apto' => 'Apto', 'Inapto' => 'Inapto', 'Apto_com_restricoes' => 'Apto com restrições']],
        ['name' => 'aso_date', 'label' => 'Data de emissão do ASO', 'type' => 'date'],
    ],
    'Contato de emergência' => [
        ['name' => 'emergency_contact_name', 'label' => 'Nome do contato', 'type' => 'text', 'max' => 160],
        ['name' => 'emergency_contact_phone', 'label' => 'Telefone do contato', 'type' => 'tel', 'max' => 30],
    ],
];
$fieldMap = [];
foreach ($sections as $sectionFields) {
    foreach ($sectionFields as $field) $fieldMap[$field['name']] = $field;
}
$isValidCpf = static function (string $cpf): bool {
    if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) return false;
    for ($position = 9; $position <= 10; $position++) {
        $sum = 0;
        for ($i = 0; $i < $position; $i++) $sum += (int)$cpf[$i] * (($position + 1) - $i);
        $digit = ($sum * 10) % 11;
        if ($digit === 10) $digit = 0;
        if ($digit !== (int)$cpf[$position]) return false;
    }
    return true;
};
$documentTypes = employeeDocumentTypes();
$relationshipOptions = ['Filho(a)', 'Enteado(a)', 'Cônjuge', 'Outro'];
$employeeIdInput = $_GET['id'] ?? $_POST['employee_id'] ?? '';
if (!is_scalar($employeeIdInput) || ((string)$employeeIdInput !== '' && !ctype_digit((string)$employeeIdInput))) {
    http_response_code(404);
    exit('Funcionário não encontrado.');
}
$employeeId = (int)$employeeIdInput;
if ($employeeId < 0) {
    http_response_code(404);
    exit('Funcionário não encontrado.');
}
$employee = [];
$existingDependents = [];
$existingDocuments = [];
$errors = [];
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if ($employeeId > 0) {
    $find = $pdo->prepare('SELECT * FROM employees WHERE id=?');
    $find->execute([$employeeId]);
    $employee = $find->fetch() ?: [];
    if (!$employee) {
        http_response_code(404);
        exit('Funcionário não encontrado.');
    }
}
$supervisors = $pdo->query("SELECT id,username FROM admins WHERE role='supervisor' ORDER BY username")->fetchAll();
$formData = $employee;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $formData = array_replace($employee, $_POST);
    $formData['active'] = isset($_POST['active']) ? '1' : '0';
    try {
        checkCsrf();
        $statusInput = $_POST['employment_status'] ?? ($employee['employment_status'] ?? 'Ativo');
        if (!is_scalar($statusInput) || !array_key_exists((string)$statusInput, $employmentStatuses)) throw new RuntimeException('Selecione uma situação cadastral válida.');
        $employmentStatus = (string)$statusInput;
        $vacationStartsInput = $_POST['vacation_starts_on'] ?? '';
        $vacationEndsInput = $_POST['vacation_ends_on'] ?? '';
        if (!is_scalar($vacationStartsInput) || !is_scalar($vacationEndsInput)) throw new RuntimeException('Informe um período de férias válido.');
        $vacationStartsOn = trim((string)$vacationStartsInput);
        $vacationEndsOn = trim((string)$vacationEndsInput);
        if ($employmentStatus === 'Ferias') {
            foreach (['início' => $vacationStartsOn, 'fim' => $vacationEndsOn] as $label => $dateValue) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
                if (!$date || $date->format('Y-m-d') !== $dateValue) throw new RuntimeException('Informe a data de ' . $label . ' das férias.');
            }
            if ($vacationEndsOn < $vacationStartsOn) throw new RuntimeException('A data de fim das férias deve ser igual ou posterior à data de início.');
        } else {
            $vacationStartsOn = '';
            $vacationEndsOn = '';
        }
        $values = [];
        foreach ($fieldMap as $name => $field) {
            $raw = $_POST[$name] ?? '';
            if (is_array($raw)) throw new RuntimeException('Valor inválido no campo ' . $field['label'] . '.');
            $value = trim((string)$raw);
            if (($field['required'] ?? false) && $value === '') throw new RuntimeException('Preencha o campo obrigatório: ' . $field['label'] . '.');
            if (isset($field['max']) && mb_strlen($value) > $field['max']) throw new RuntimeException('O campo ' . $field['label'] . ' ultrapassa o limite permitido.');
            if ($value !== '' && $field['type'] === 'select' && !array_key_exists($value, $field['options'])) throw new RuntimeException('Seleção inválida no campo ' . $field['label'] . '.');
            if ($value !== '' && $field['type'] === 'state' && !isset($states[$value])) throw new RuntimeException('Selecione uma UF válida em ' . $field['label'] . '.');
            if ($value !== '' && $field['type'] === 'date') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) throw new RuntimeException('Informe uma data válida em ' . $field['label'] . '.');
            }
            if ($value !== '' && $field['type'] === 'decimal' && !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $value)) throw new RuntimeException('Informe um valor numérico válido em ' . $field['label'] . '.');
            if ($field['type'] === 'cpf' && $value !== '') {
                $value = preg_replace('/\D+/', '', $value);
                if (!$isValidCpf($value)) throw new RuntimeException('O CPF informado é inválido.');
            }
            if ($name === 'phone' && $value !== '') {
                $value = preg_replace('/\s+/', '', $value);
                $digits = preg_replace('/\D+/', '', $value);
                if (strlen($digits) < 10 || strlen($digits) > 15) throw new RuntimeException('Informe um telefone com DDI e DDD.');
            }
            if ($name === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Informe um e-mail válido.');
            $values[$name] = $value === '' ? null : $value;
        }

        $nationality = mb_strtolower((string)($values['nationality'] ?? ''));
        if ($nationality !== '' && !str_contains($nationality, 'brasil') && !str_contains($nationality, 'brasileir')) {
            foreach (['country_of_origin' => 'País de origem', 'arrival_date' => 'Data de chegada ao Brasil', 'visa_type' => 'Tipo de visto/autorização'] as $name => $label) {
                if (empty($values[$name])) throw new RuntimeException('Preencha ' . $label . ' para funcionário estrangeiro.');
            }
        }
        if ((string)($values['requires_cnh'] ?? '') === '1' && (empty($values['cnh_number']) || empty($values['cnh_category']) || empty($values['cnh_expiry']))) {
            throw new RuntimeException('Informe número, categoria e validade da CNH quando o cargo exigir condução.');
        }
        if (in_array((string)($values['contract_type'] ?? ''), ['Experiencia', 'Determinado'], true) && empty($values['contract_end_date'])) {
            throw new RuntimeException('Informe o término do contrato de experiência/prazo determinado.');
        }
        if (in_array((string)($values['aso_fit_status'] ?? ''), ['Apto', 'Inapto', 'Apto_com_restricoes'], true)) {
            if (empty($values['aso_date'])) throw new RuntimeException('Informe a data de emissão do ASO.');
            if (!empty($values['hire_date']) && $values['aso_date'] > $values['hire_date']) throw new RuntimeException('A data do ASO deve ser anterior ou igual à data de admissão.');
        }
        if ((string)($values['vt_uses'] ?? '') === '1' && (empty($values['vt_lines']) || empty($values['vt_daily_fare']))) {
            throw new RuntimeException('Informe as linhas/operadoras e o valor diário quando houver uso de vale-transporte.');
        }
        if (!empty($values['vt_daily_fare']) && (float)$values['vt_daily_fare'] < 0) throw new RuntimeException('O valor diário da passagem não pode ser negativo.');
        if (!empty($values['cpf'])) {
            $duplicateCpf = $pdo->prepare('SELECT id FROM employees WHERE cpf=? AND id<>? LIMIT 1');
            $duplicateCpf->execute([$values['cpf'], $employeeId]);
            if ($duplicateCpf->fetchColumn()) throw new RuntimeException('Já existe um funcionário cadastrado com este CPF.');
        }

        $supervisorInput = $_POST['supervisor_id'] ?? '';
        if (is_array($supervisorInput)) throw new RuntimeException('Selecione um supervisor válido.');
        $supervisorId = (int)$supervisorInput;
        if ($supervisorId > 0) {
            $checkSupervisor = $pdo->prepare("SELECT id FROM admins WHERE id=? AND role='supervisor'");
            $checkSupervisor->execute([$supervisorId]);
            if (!$checkSupervisor->fetchColumn()) throw new RuntimeException('Selecione um supervisor válido.');
        }

        $dependents = [];
        $postedDependents = $_POST['dependents'] ?? [];
        if (!is_array($postedDependents)) throw new RuntimeException('Dados de dependentes inválidos.');
        foreach ($postedDependents as $dependent) {
            if (!is_array($dependent)) throw new RuntimeException('Dados de dependentes inválidos.');
            foreach (['name', 'birth_date', 'relationship', 'cpf'] as $dependentField) {
                if (isset($dependent[$dependentField]) && !is_scalar($dependent[$dependentField])) throw new RuntimeException('Dados de dependentes inválidos.');
            }
            $name = trim((string)($dependent['name'] ?? ''));
            $birthDate = trim((string)($dependent['birth_date'] ?? ''));
            $relationship = trim((string)($dependent['relationship'] ?? ''));
            $cpf = preg_replace('/\D+/', '', (string)($dependent['cpf'] ?? ''));
            if ($name === '' && $birthDate === '' && $relationship === '' && $cpf === '') continue;
            if ($name === '' || $birthDate === '' || $relationship === '' || $cpf === '') throw new RuntimeException('Preencha todos os dados de cada dependente informado.');
            if (mb_strlen($name) > 160 || !in_array($relationship, $relationshipOptions, true)) throw new RuntimeException('Confira o nome e o parentesco do dependente.');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
            if (!$date || $date->format('Y-m-d') !== $birthDate) throw new RuntimeException('Informe uma data de nascimento válida para cada dependente.');
            if (!$isValidCpf($cpf)) throw new RuntimeException('Informe um CPF válido para cada dependente.');
            $dependents[] = ['name' => $name, 'birth_date' => $birthDate, 'relationship' => $relationship, 'cpf' => $cpf];
        }

        $pendingFiles = [];
        $totalUploadSize = 0;
        $uploads = $_FILES['documents'] ?? null;
        if (is_array($uploads) && isset($uploads['error']) && is_array($uploads['error'])) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeExtensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
            foreach ($uploads['error'] as $type => $uploadError) {
                if (!isset($documentTypes[$type])) throw new RuntimeException('Tipo de documento inválido.');
                if (!is_scalar($uploadError)) throw new RuntimeException('Dados de arquivo inválidos.');
                $uploadError = (int)$uploadError;
                if ($uploadError === UPLOAD_ERR_NO_FILE) continue;
                if ($uploadError !== UPLOAD_ERR_OK) {
                    $message = match ($uploadError) {
                        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'O arquivo excede o limite permitido.',
                        UPLOAD_ERR_PARTIAL => 'O envio do arquivo foi interrompido. Tente novamente.',
                        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Falha temporária ao receber o arquivo.',
                        default => 'Não foi possível receber o arquivo.',
                    };
                    throw new RuntimeException($message);
                }
                $tmpNameValue = $uploads['tmp_name'][$type] ?? '';
                $sizeValue = $uploads['size'][$type] ?? 0;
                if (!is_scalar($tmpNameValue) || !is_scalar($sizeValue)) throw new RuntimeException('Dados de arquivo inválidos.');
                $tmpName = (string)$tmpNameValue;
                $size = (int)$sizeValue;
                if ($size < 1 || $size > 10 * 1024 * 1024 || !is_uploaded_file($tmpName)) throw new RuntimeException('Cada documento deve ter até 10 MB e ser enviado pelo formulário.');
                $mime = $finfo->file($tmpName);
                if (!is_string($mime) || !isset($mimeExtensions[$mime])) throw new RuntimeException('Formato não permitido. Envie somente PDF, JPEG ou PNG.');
                $totalUploadSize += $size;
                if ($totalUploadSize > 40 * 1024 * 1024) throw new RuntimeException('O total dos arquivos enviados nesta gravação deve ser de até 40 MB.');
                $pendingFiles[] = ['type' => $type, 'tmp_name' => $tmpName, 'size' => $size, 'mime' => $mime];
            }
        } elseif (isset($_FILES['documents'])) {
            throw new RuntimeException('Não foi possível ler os arquivos. Verifique o limite de envio do servidor.');
        }
        if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new RuntimeException('O formulário excedeu o limite de envio do servidor. Reduza o tamanho dos arquivos.');

        $pinInput = $_POST['pin'] ?? '';
        if (!is_scalar($pinInput)) throw new RuntimeException('PIN inválido.');
        $pin = trim((string)$pinInput);
        if ($pin !== '' && !preg_match('/^\d{4,20}$/', $pin)) throw new RuntimeException('O PIN deve conter de 4 a 20 dígitos.');
        if ($employeeId === 0 && filter_var(envv('PIN_OBRIGATORIO', 'false'), FILTER_VALIDATE_BOOLEAN) && strlen($pin) < 4) {
            throw new RuntimeException('Cadastre um PIN de pelo menos 4 dígitos para o funcionário.');
        }

        $storageDirectory = dirname(__DIR__) . '/storage/employee-documents';
        if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento privado de documentos.');
        }
        chmod($storageDirectory, 0700);
        $storedPaths = [];
        $isNewEmployee = $employeeId === 0;
        $attendanceLock = $employeeId > 0 ? acquireEmployeeAttendanceLock($pdo, $employeeId) : null;
        try {
            $pdo->beginTransaction();
            $originalEmployee = [];
            if ($employeeId > 0) {
                $currentEmployee = $pdo->prepare('SELECT * FROM employees WHERE id=? FOR UPDATE');
                $currentEmployee->execute([$employeeId]);
                $originalEmployee = $currentEmployee->fetch() ?: [];
                if (!$originalEmployee) throw new RuntimeException('Funcionário não encontrado.');
            }
            $saveValues = $values;
            $saveValues['employment_status'] = $employmentStatus;
            $saveValues['active'] = $employmentStatus === 'Ativo' ? 1 : 0;
            $saveValues['vacation_starts_on'] = $vacationStartsOn !== '' ? $vacationStartsOn : null;
            $saveValues['vacation_ends_on'] = $vacationEndsOn !== '' ? $vacationEndsOn : null;
            $saveValues['supervisor_id'] = $supervisorId > 0 ? $supervisorId : null;
            if ($employeeId === 0) {
                $saveValues['pin_hash'] = $pin === '' ? null : password_hash($pin, PASSWORD_DEFAULT);
                $columns = array_keys($saveValues);
                $quotedColumns = array_map(static fn(string $column): string => '`' . $column . '`', $columns);
                $stmt = $pdo->prepare('INSERT INTO employees (' . implode(',', $quotedColumns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
                $stmt->execute(array_values($saveValues));
                $employeeId = (int)$pdo->lastInsertId();
            } else {
                if ($pin !== '') $saveValues['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
                $assignments = array_map(static fn(string $column): string => '`' . $column . '`=?', array_keys($saveValues));
                $stmt = $pdo->prepare('UPDATE employees SET ' . implode(',', $assignments) . ' WHERE id=?');
                $stmt->execute([...array_values($saveValues), $employeeId]);
            }
            $departmentId = null;
            $departmentName = trim((string)($values['department'] ?? ''));
            if ($departmentName !== '') {
                $pdo->prepare('INSERT IGNORE INTO hr_departments(name,created_at) VALUES(?,NOW())')->execute([$departmentName]);
                $findDepartment = $pdo->prepare('SELECT id FROM hr_departments WHERE name=?');
                $findDepartment->execute([$departmentName]);
                $departmentId = (int)$findDepartment->fetchColumn();
            }
            $positionId = null;
            $jobTitle = trim((string)($values['job_title'] ?? ''));
            $cbo = trim((string)($values['cbo'] ?? ''));
            if ($jobTitle !== '') {
                $findPosition = $pdo->prepare('SELECT id FROM hr_positions WHERE name=? AND cbo <=> ?');
                $findPosition->execute([$jobTitle, $cbo ?: null]);
                $positionId = $findPosition->fetchColumn();
                if (!$positionId) {
                    $pdo->prepare('INSERT INTO hr_positions(name,cbo) VALUES(?,?)')->execute([$jobTitle, $cbo ?: null]);
                    $positionId = (int)$pdo->lastInsertId();
                } else {
                    $positionId = (int)$positionId;
                }
            }
            $pdo->prepare('UPDATE employees SET department_id=?,position_id=? WHERE id=?')
                ->execute([$departmentId, $positionId, $employeeId]);
            ensureEmployeeDocumentChecklist($pdo, $employeeId);
            if ($employmentStatus === 'Ferias') {
                cancelEmployeePendingAttendance($pdo, $employeeId);
            } elseif ($employmentStatus !== 'Ativo') {
                cancelEmployeeAttendance($pdo, $employeeId);
            }

            $trackedFields = ['employment_status','vacation_starts_on','vacation_ends_on','job_title','cbo','department','hire_date','base_salary','contract_type','contract_end_date','work_schedule'];
            $beforeData = [];
            $afterData = [];
            foreach ($trackedFields as $trackedField) {
                $beforeValue = $originalEmployee[$trackedField] ?? null;
                $afterValue = $saveValues[$trackedField] ?? null;
                if ((string)($beforeValue ?? '') !== (string)($afterValue ?? '')) {
                    $beforeData[$trackedField] = $beforeValue;
                    $afterData[$trackedField] = $afterValue;
                }
            }
            if ($isNewEmployee) {
                $effectiveOn = (string)($values['hire_date'] ?? date('Y-m-d'));
                recordEmployeeHrEvent($pdo, $employeeId, 'Admissao', $effectiveOn, 'Admissão cadastrada na ficha do funcionário.', null, $afterData);
            } elseif ($afterData) {
                $oldStatus = (string)($originalEmployee['employment_status'] ?? 'Ativo');
                $eventType = $oldStatus !== $employmentStatus
                    ? match ($employmentStatus) {
                        'Ferias' => 'Afastamento',
                        'Afastado' => 'Afastamento',
                        'Desativado' => 'Desligamento',
                        default => $oldStatus === 'Desativado' ? 'Recontratacao' : 'Retorno',
                    }
                    : (!empty($afterData['department']) ? 'Mudanca_departamento' : 'Alteracao_contratual');
                $summary = $oldStatus !== $employmentStatus
                    ? 'Situação alterada de ' . ($oldStatus === 'Ferias' ? 'Férias' : $oldStatus) . ' para ' . ($employmentStatus === 'Ferias' ? 'Férias' : $employmentStatus) . '.'
                    : 'Dados de vínculo atualizados pela ficha cadastral.';
                if ($employmentStatus === 'Ferias') $summary .= ' Período: ' . $vacationStartsOn . ' a ' . $vacationEndsOn . '.';
                $effectiveOn = $employmentStatus === 'Ferias' ? $vacationStartsOn : date('Y-m-d');
                recordEmployeeHrEvent($pdo, $employeeId, $eventType, $effectiveOn, $summary, $beforeData, $afterData);
            }

            $pdo->prepare('DELETE FROM employee_dependents WHERE employee_id=?')->execute([$employeeId]);
            $insertDependent = $pdo->prepare('INSERT INTO employee_dependents(employee_id,name,birth_date,relationship,cpf) VALUES(?,?,?,?,?)');
            foreach ($dependents as $dependent) {
                $insertDependent->execute([$employeeId, $dependent['name'], $dependent['birth_date'], $dependent['relationship'], $dependent['cpf']]);
            }

            $insertDocument = $pdo->prepare('INSERT INTO employee_documents(employee_id,document_type,storage_key,content_type,file_size,uploaded_by,uploaded_at) VALUES(?,?,?,?,?,?,NOW())');
            $updateChecklist = $pdo->prepare("UPDATE employee_document_checklist SET status='Recebido',updated_by=?,updated_at=NOW() WHERE employee_id=? AND document_type=?");
            foreach ($pendingFiles as $file) {
                $storageKey = bin2hex(random_bytes(32));
                $targetPath = $storageDirectory . '/' . $storageKey;
                if (!move_uploaded_file($file['tmp_name'], $targetPath)) throw new RuntimeException('Falha ao armazenar um documento enviado.');
                chmod($targetPath, 0600);
                $storedPaths[] = $targetPath;
                $insertDocument->execute([$employeeId, $file['type'], $storageKey, $file['mime'], $file['size'], (int)currentAdmin()['id']]);
                $updateChecklist->execute([(int)currentAdmin()['id'], $employeeId, $file['type']]);
            }

            auditLog(isset($employee['id']) ? 'funcionario_ficha_atualizada' : 'funcionario_ficha_criada', 'Funcionário ID ' . $employeeId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($storedPaths as $storedPath) if (is_file($storedPath)) unlink($storedPath);
            throw $error;
        } finally {
            if ($attendanceLock !== null) releaseEmployeeAttendanceLock($pdo, $attendanceLock);
        }

        if ($employmentStatus === 'Ferias') {
            flash('Férias cadastradas até ' . date('d/m/Y', strtotime($vacationEndsOn)) . '. Pedidos pendentes cancelados; a escala será mantida e o funcionário retornará automaticamente após o período.');
        } elseif ($employmentStatus !== 'Ativo') {
            flash('Ficha salva. Escalas, pedidos e confirmações pendentes foram cancelados; marcações concluídas foram preservadas.');
        } elseif (($employee['employment_status'] ?? 'Ativo') !== 'Ativo') {
            flash('Funcionário ativado. Confira a escala associada para retomar os envios automáticos.' . ($pendingFiles ? ' Documento(s) enviado(s) com acesso restrito ao RH.' : ''));
        } else {
            flash('Ficha cadastral salva' . ($pendingFiles ? ' e documento(s) armazenado(s) com acesso restrito ao RH.' : '.'));
        }
        header('Location: employee.php?id=' . $employeeId);
        exit;
    } catch (Throwable $error) {
        error_log('Falha ao salvar ficha de funcionário: ' . $error->getMessage());
        $errors[] = $error instanceof RuntimeException ? $error->getMessage() : 'Não foi possível salvar a ficha. Verifique os dados e tente novamente.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_document') {
    try {
        checkCsrf();
        $documentIdInput = $_POST['document_id'] ?? '';
        if (!is_scalar($documentIdInput)) throw new RuntimeException('Documento inválido.');
        $documentId = (int)$documentIdInput;
        $findDocument = $pdo->prepare('SELECT id,storage_key,document_type FROM employee_documents WHERE id=? AND employee_id=?');
        $findDocument->execute([$documentId, $employeeId]);
        $document = $findDocument->fetch();
        if (!$document) throw new RuntimeException('Documento não encontrado.');
        if (!preg_match('/^[a-f0-9]{64}$/', (string)$document['storage_key'])) throw new RuntimeException('Chave de armazenamento inválida.');
        $storagePath = dirname(__DIR__) . '/storage/employee-documents/' . $document['storage_key'];
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM employee_documents WHERE id=?')->execute([$documentId]);
        $remaining = $pdo->prepare('SELECT COUNT(*) FROM employee_documents WHERE employee_id=? AND document_type=?');
        $remaining->execute([$employeeId, $document['document_type']]);
        if ((int)$remaining->fetchColumn() === 0) {
            $pdo->prepare("UPDATE employee_document_checklist SET status='Pendente',updated_by=?,updated_at=NOW() WHERE employee_id=? AND document_type=? AND status IN ('Recebido','Validado')")
                ->execute([(int)currentAdmin()['id'], $employeeId, $document['document_type']]);
        }
        auditLog('documento_funcionario_removido', 'Documento ID ' . $documentId . '; funcionário ID ' . $employeeId);
        $pdo->commit();
        if (is_file($storagePath) && !unlink($storagePath)) {
            error_log('Arquivo privado não removido após exclusão do registro de documento ' . $documentId);
            flash('Registro removido, mas não foi possível apagar o arquivo físico. Solicite verificação técnica.', 'error');
        } else {
            flash('Documento removido.');
        }
        header('Location: employee.php?id=' . $employeeId);
        exit;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Falha ao remover documento de funcionário: ' . $error->getMessage());
        $errors[] = $error instanceof RuntimeException ? $error->getMessage() : 'Não foi possível remover o documento.';
    }
}

if ($employeeId > 0) {
    $dependentStmt = $pdo->prepare('SELECT name,birth_date,relationship,cpf FROM employee_dependents WHERE employee_id=? ORDER BY id');
    $dependentStmt->execute([$employeeId]);
    $existingDependents = $dependentStmt->fetchAll();
    $documentsStmt = $pdo->prepare('SELECT id,document_type,content_type,file_size,uploaded_at FROM employee_documents WHERE employee_id=? ORDER BY uploaded_at DESC,id DESC');
    $documentsStmt->execute([$employeeId]);
    $existingDocuments = $documentsStmt->fetchAll();
}
$dependentsForForm = $_POST['dependents'] ?? $existingDependents;
if (!is_array($dependentsForForm) || !$dependentsForForm) {
    $dependentsForForm = [['name' => '', 'birth_date' => '', 'relationship' => '', 'cpf' => '']];
} else {
    $dependentsForForm = array_values(array_filter($dependentsForForm, 'is_array'));
    foreach ($dependentsForForm as &$dependent) {
        foreach (['name', 'birth_date', 'relationship', 'cpf'] as $key) {
            if (!isset($dependent[$key]) || !is_scalar($dependent[$key])) $dependent[$key] = '';
        }
    }
    unset($dependent);
    if (!$dependentsForForm) $dependentsForForm = [['name' => '', 'birth_date' => '', 'relationship' => '', 'cpf' => '']];
}
$formData += ['active' => '1'];
?><!doctype html>
<html lang="pt-BR">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $employeeId ? 'Editar funcionário' : 'Cadastrar funcionário' ?> · Ponto Jornada</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="admin.css"><script defer src="app.js"></script></head>
<body>
<header class="topbar"><a class="brand" href="index.php"><span class="brand-mark smallmark">PJ</span><span>Ponto Jornada<small>CADASTRO DE FUNCIONÁRIO</small></span></a><nav><a href="index.php">Painel RH</a><a href="hr_admin.php">Administração RH</a><a href="schedules.php">Escalas</a><a href="appointments.php">Agendamentos</a><a href="documents.php">Documentos</a><a href="supervisors.php">Usuários</a><form method="post" action="logout.php"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><button class="logout-link">Sair</button></form></nav></header>
<main class="container">
<section class="welcome"><div><p class="eyebrow">DADOS RESTRITOS AO RH</p><h1><?=$employeeId ? 'Editar ficha cadastral' : 'Cadastrar funcionário'?></h1><p class="muted">Preencha os dados disponíveis. Supervisores não têm acesso a esta ficha nem aos documentos.</p></div></section>
<?php if ($notice): ?><div class="notice <?=e($notice[1])?>"><?=e($notice[0])?></div><?php endif; ?>
<?php foreach ($errors as $error): ?><div class="notice error"><?=e($error)?></div><?php endforeach; ?>
<form class="employee-profile-form" method="post" enctype="multipart/form-data" action="employee.php<?=$employeeId ? '?id=' . $employeeId : ''?>" data-status-confirm="Ao escolher Férias, Afastado ou Desativado, os pedidos pendentes de ponto serão cancelados. Férias mantém a escala e retorna automaticamente na data prevista; as demais situações removem o vínculo com a escala. Marcações já concluídas serão preservadas.">
<input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="save"><input type="hidden" name="employee_id" value="<?=$employeeId?>">
<?php foreach ($sections as $title => $fields): ?>
<section class="panel profile-section"><div class="section-head"><div><p class="eyebrow">FICHA DO FUNCIONÁRIO</p><h2><?=e($title)?></h2></div></div>
<?php if ($title === 'Dependentes para IRRF/benefícios'): ?>
<div id="dependent-list"><?php foreach ($dependentsForForm as $index => $dependent): ?><div class="dependent-row"><label>Nome completo<input name="dependents[<?=$index?>][name]" maxlength="160" value="<?=e((string)($dependent['name'] ?? ''))?>"></label><label>Data de nascimento<input type="date" name="dependents[<?=$index?>][birth_date]" value="<?=e((string)($dependent['birth_date'] ?? ''))?>"></label><label>Parentesco<select name="dependents[<?=$index?>][relationship]"><option value="">Selecione</option><?php foreach ($relationshipOptions as $relationship): ?><option value="<?=e($relationship)?>" <?=($dependent['relationship'] ?? '') === $relationship ? 'selected' : ''?>><?=e($relationship)?></option><?php endforeach; ?></select></label><label>CPF<input name="dependents[<?=$index?>][cpf]" inputmode="numeric" maxlength="14" value="<?=e((string)($dependent['cpf'] ?? ''))?>"></label><button type="button" class="button small secondary remove-dependent">Remover</button></div><?php endforeach; ?></div>
<button type="button" class="button secondary" id="add-dependent">Adicionar dependente</button><p class="muted profile-help">Cada dependente informado deve ter nome, nascimento, parentesco e CPF. O CPF é validado no formulário.</p>
<template id="dependent-template"><div class="dependent-row"><label>Nome completo<input data-name="name" maxlength="160"></label><label>Data de nascimento<input data-name="birth_date" type="date"></label><label>Parentesco<select data-name="relationship"><option value="">Selecione</option><?php foreach ($relationshipOptions as $relationship): ?><option value="<?=e($relationship)?>"><?=e($relationship)?></option><?php endforeach; ?></select></label><label>CPF<input data-name="cpf" inputmode="numeric" maxlength="14"></label><button type="button" class="button small secondary remove-dependent">Remover</button></div></template>
<?php else: ?>
<div class="profile-grid">
<?php foreach ($fields as $field): $name = $field['name']; $rawValue = $formData[$name] ?? $field['default'] ?? ''; $value = is_scalar($rawValue) ? (string)$rawValue : ''; ?>
<label class="profile-field"><?=e($field['label'])?><?=$field['required'] ?? false ? ' *' : ''?>
<?php if ($field['type'] === 'select' || $field['type'] === 'state'): $options = $field['type'] === 'state' ? $states : $field['options']; ?>
<select name="<?=e($name)?>" <?=($field['required'] ?? false) ? 'required' : ''?>><option value="">Selecione</option><?php foreach ($options as $optionValue => $optionLabel): ?><option value="<?=e((string)$optionValue)?>" <?=$value === (string)$optionValue ? 'selected' : ''?>><?=e((string)$optionLabel)?></option><?php endforeach; ?></select>
<?php elseif ($field['type'] === 'textarea'): ?><textarea name="<?=e($name)?>" maxlength="<?=$field['max']?>" <?=($field['required'] ?? false) ? 'required' : ''?>><?=e($value)?></textarea>
<?php else: ?><input name="<?=e($name)?>" type="<?=$field['type'] === 'decimal' ? 'number' : e($field['type'])?>" <?=$field['type'] === 'decimal' ? 'step="0.01" min="0"' : ''?><?=isset($field['max']) ? ' maxlength="' . (int)$field['max'] . '"' : ''?> value="<?=e($value)?>" <?=($field['required'] ?? false) ? 'required' : ''?>>
<?php endif; ?></label>
<?php endforeach; ?>
</div>
<?php endif; ?></section>
<?php endforeach; ?>
<section class="panel profile-section"><div class="section-head"><div><p class="eyebrow">GESTÃO</p><h2>Vínculo e acesso</h2></div></div><div class="profile-grid">
<label class="profile-field">Situação cadastral<select name="employment_status" required><?php $selectedStatusValue = $formData['employment_status'] ?? 'Ativo'; $selectedStatus = is_scalar($selectedStatusValue) ? (string)$selectedStatusValue : 'Ativo'; foreach ($employmentStatuses as $statusValue => $statusLabel): ?><option value="<?=e($statusValue)?>" <?=$selectedStatus === $statusValue ? 'selected' : ''?>><?=e($statusLabel)?></option><?php endforeach; ?></select></label>
<label class="profile-field">Início das férias<input name="vacation_starts_on" type="date" value="<?=e(is_scalar($formData['vacation_starts_on'] ?? null) ? (string)$formData['vacation_starts_on'] : '')?>"><small class="muted profile-help">Obrigatório quando a situação for Férias.</small></label>
<label class="profile-field">Fim das férias<input name="vacation_ends_on" type="date" value="<?=e(is_scalar($formData['vacation_ends_on'] ?? null) ? (string)$formData['vacation_ends_on'] : '')?>"><small class="muted profile-help">O retorno é automático no dia seguinte.</small></label>
<label class="profile-field">Supervisor<select name="supervisor_id"><option value="">Sem supervisor associado</option><?php $selectedSupervisorValue = $_POST['supervisor_id'] ?? $employee['supervisor_id'] ?? ''; $selectedSupervisor = is_scalar($selectedSupervisorValue) ? (string)$selectedSupervisorValue : ''; foreach ($supervisors as $supervisor): ?><option value="<?=(int)$supervisor['id']?>" <?=$selectedSupervisor === (string)$supervisor['id'] ? 'selected' : ''?>><?=e($supervisor['username'])?></option><?php endforeach; ?></select></label>
<label class="profile-field">PIN do funcionário (4 a 20 dígitos, opcional)<input name="pin" type="password" inputmode="numeric" pattern="[0-9]{4,20}" maxlength="20" autocomplete="new-password" value=""></label>
</div><p class="muted profile-help">Férias cancela pedidos e confirmações pendentes, preserva a escala associada e suspende novos envios até o retorno automático. Afastado ou desativado também remove o vínculo com a escala.</p></section>
<section class="panel profile-section"><div class="section-head"><div><p class="eyebrow">ARQUIVOS PRIVADOS</p><h2>Carregar documentos</h2><p class="muted">PDF, JPEG ou PNG; até 10 MB por arquivo e 40 MB por envio. Arquivos ficam fora da pasta pública e só o RH pode acessá-los.</p></div></div><div class="profile-grid">
<?php foreach ($documentTypes as $type => $document): ?><label class="profile-field"><?=e($document['label'])?><input type="file" name="documents[<?=e($type)?>]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></label><?php endforeach; ?>
</div></section>
<div class="profile-actions"><button class="button primary">Salvar ficha cadastral</button><a class="button secondary" href="index.php#funcionarios">Voltar ao painel</a></div>
</form>
<?php if ($employeeId > 0): ?><section class="panel profile-section"><div class="section-head"><div><p class="eyebrow">ARQUIVOS ARMAZENADOS</p><h2>Documentos anexados</h2></div></div>
<?php if (!$existingDocuments): ?><p class="muted">Nenhum documento anexado.</p><?php else: ?><div class="table-wrap"><table><thead><tr><th>Tipo</th><th>Tamanho</th><th>Enviado em</th><th>Ações</th></tr></thead><tbody><?php foreach ($existingDocuments as $document): $fileType = $documentTypes[$document['document_type']]['label'] ?? $document['document_type']; ?><tr><td><?=e($fileType)?></td><td><?=number_format((int)$document['file_size'] / 1024, 0, ',', '.')?> KB</td><td><?=e(date('d/m/Y H:i', strtotime($document['uploaded_at'])))?></td><td><div class="inline-form"><a class="button small secondary" href="download_employee_document.php?id=<?=(int)$document['id']?>">Baixar</a><form method="post" action="employee.php?id=<?=$employeeId?>" data-confirm="Excluir permanentemente este arquivo?"><input type="hidden" name="csrf" value="<?=e(csrfToken())?>"><input type="hidden" name="action" value="delete_document"><input type="hidden" name="employee_id" value="<?=$employeeId?>"><input type="hidden" name="document_id" value="<?=(int)$document['id']?>"><button class="button small secondary">Excluir</button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><?php endif; ?>
</main>
<script>
(() => {
    const list = document.getElementById('dependent-list');
    const template = document.getElementById('dependent-template');
    const addButton = document.getElementById('add-dependent');
    if (!list || !template || !addButton) return;
    let nextIndex = list.querySelectorAll('.dependent-row').length;
    addButton.addEventListener('click', () => {
        const row = template.content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[data-name]').forEach((input) => {
            input.name = `dependents[${nextIndex}][${input.dataset.name}]`;
        });
        nextIndex += 1;
        list.appendChild(row);
    });
    list.addEventListener('click', (event) => {
        if (event.target.closest('.remove-dependent')) {
            event.target.closest('.dependent-row').remove();
        }
    });
})();
</script>
</body></html>
