# Recursos administrativos

## Contas e permissões

- A primeira conta de RH é criada uma única vez pelo terminal com `docker compose exec web php /var/www/html/bin/create_admin.php usuario`; informe a senha quando o terminal solicitar. Essa conta inicializa o acesso sem permitir cadastro público.
- Depois do primeiro login, RH pode criar contas de RH ou supervisor em **Usuários e equipes**. A senha inicial deve ter pelo menos 12 caracteres e ser compartilhada diretamente com a pessoa.
- RH associa cada funcionário a um supervisor principal. Supervisores podem gerenciar somente os funcionários associados.
- Supervisores podem consultar relatórios e escalas, criar pedidos e cancelar solicitações somente dos funcionários associados. Cadastro de modelos e associação de escalas ficam restritos ao RH.
- Apenas RH pode cadastrar/desativar funcionários, manter o checklist documental e registrar correções manuais de ponto.

## Agendamentos e funcionários inativos

- **Agendamentos** lista as escalas recorrentes, confirmações WhatsApp abertas (inclusive pedidos avulsos) e solicitações de ponto. Escalas, confirmações e pedidos ainda não registrados podem ser cancelados.
- O cadastro possui as situações **Ativo**, **Férias**, **Afastado** e **Desativado**. Para férias, informe início e fim; solicitações e confirmações pendentes são canceladas, a escala reutilizável permanece associada e o cron retoma o envio automaticamente no dia seguinte ao fim informado. Marcações concluídas são preservadas.
- **Afastado** e **Desativado** cancelam solicitações pendentes e removem a associação à escala. Afastamento aprovado pelo portal também bloqueia os envios nas datas aprovadas.
- Em **Escalas de trabalho**, o RH cadastra modelos semanais nomeados e os associa aos funcionários. Um modelo pode ser reutilizado por várias pessoas; a troca de vínculo cancela tarefas pendentes da escala anterior. Funcionários em férias não recebem novos jobs, mas mantêm a escala para retorno automático.

## Confirmação e localização

- A localização não é obtida silenciosamente. O funcionário deve compartilhá-la no WhatsApp e responder `1`; a ordem pode ser qualquer uma, e o registro só ocorre quando os dois eventos chegam dentro do prazo.
- Links antigos de confirmação solicitam permissão de geolocalização do navegador antes de registrar.
- Coordenadas e horário de recebimento ficam vinculados à marcação. RH e o supervisor associado podem abrir o mapa pelo relatório; o comprovante enviado no WhatsApp também inclui o mapa.
- O sistema registra a localização que o funcionário compartilha, mas não consegue provar que ela veio de GPS em tempo real nem impedir coordenadas escolhidas manualmente. Defina e comunique a política de privacidade e retenção da empresa; a aplicação não apaga automaticamente esses dados.

## Checklist documental

- O formulário **Cadastrar funcionário** e a tela da ficha cadastral são restritos ao RH. A ficha inclui dados pessoais, endereço, documentos fiscais, dependentes, pagamento, benefícios, contrato, ASO e contato de emergência.
- Arquivos podem ser anexados em PDF, JPEG ou PNG (até 10 MB por arquivo e 40 MB por envio). Eles ficam no volume dedicado `employee_documents`, montado somente no serviço `web` em `storage/employee-documents`, fora da raiz pública do Apache e não compartilhado com o cron. O RH e o próprio funcionário autenticado podem baixar seus arquivos.
- **Documentos** permite marcar cada item como pendente, recebido, validado ou não aplicável (itens condicionais). Apagar o último arquivo de uma categoria retorna os status recebido/validado para pendente.
- A aplicação não valida dados junto ao eSocial/Receita Federal. O CPF é verificado apenas pelo formato e dígitos verificadores.
- Dados cadastrais e documentos são sensíveis. Restrinja contas RH, use HTTPS, proteja backups e defina/avise a política de retenção e exclusão. A aplicação não apaga automaticamente os dados nem os arquivos.
- A interface usa modais acessíveis para ações que pedem confirmação; o status do funcionário informa quando a operação também cancela agendamentos.

## Operações de RH

- **Administração RH** mantém departamentos, cargos/CBO, lotação de funcionários, eventos de vínculo e feriados. A instalação representa uma empresa/calendário único; filiais e convenções diferentes ainda exigem configuração específica.
- O cadastro de funcionário cria eventos de admissão e registra alterações de vínculo/situação. O RH também pode lançar eventos históricos com data efetiva.
- **Férias e afastamentos** permite que o funcionário solicite período e anexe um comprovante privado. O RH aprova ou rejeita; aprovar cancela pedidos e confirmações de ponto no intervalo, sem apagar a escala recorrente. Enquanto aprovado, nenhum novo ponto é criado/enviado nas datas da ausência.
- **Fechamento de jornada** soma dias com as quatro etapas completas, compara com a escala e sinaliza dias incompletos. O RH revisa e aprova; diferenças acima/abaixo da escala são apenas indicadores, não cálculo legal de hora extra.
- **Folha interna** permite criar competência, incluir funcionários, lançar proventos/descontos, totalizar bruto/descontos/líquido, revisar, aprovar e marcar como paga. A verba de salário-base é copiada do cadastro e deve ser ajustada quanto a proporcionalidade.
- A folha não calcula automaticamente INSS, IRRF, FGTS, encargos, férias, rescisão ou regras de convenção coletiva, e não envia eventos ao eSocial. O CSV é um extrato dos lançamentos, não arquivo oficial de folha/eSocial; valide os valores com a contabilidade antes de pagar.
- O **Portal do funcionário** autentica pelo WhatsApp cadastrado com código único de seis dígitos, validade de 10 minutos, limite de tentativas e sessão encerrada após 30 minutos de inatividade. Permite consultar holerites já marcados como pagos, jornada, documentos, pedir ausências e encaminhar alterações cadastrais ao RH. Código por e-mail não está habilitado.
- O RH informa validade de documentos em **Administração RH**; a tela lista vencidos e vencimentos próximos. A aplicação não envia alertas automáticos de vencimento.
- Códigos temporários do portal são removidos pelo cron após expirarem. Dados de vínculo, documentos, holerites, localização e registros legais não são eliminados automaticamente; configure retenção e descarte com orientação jurídica/contábil.

## Implantação

As migrações `005_hr_roles_location_and_checklist.php` a `009_reusable_schedules_and_vacation_status.php` adicionam papéis, associação de supervisor, localização, checklist, ficha cadastral, dependentes, situações, escalas reutilizáveis e férias com retorno automático. A migração 009 preserva as escalas existentes, convertendo-as em modelos atribuídos aos funcionários atuais. Para reconstruir os containers com o código atual, execute `docker compose up -d --build web cron`; a inicialização do serviço `web` executa `php bin/migrate.php`. Faça backup também do volume `employee_documents`.
