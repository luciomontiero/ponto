# Recursos administrativos

## Contas e permissões

- Contas existentes e contas criadas com `php bin/create_admin.php` são RH e têm acesso administrativo.
- RH cria contas de supervisor em **Supervisores** e associa cada funcionário a um supervisor principal.
- Supervisores podem consultar relatórios, criar/alterar escalas, criar pedidos e cancelar escalas/pedidos somente dos funcionários associados.
- Apenas RH pode cadastrar/desativar funcionários, manter o checklist documental e registrar correções manuais de ponto.

## Agendamentos e funcionários inativos

- **Agendamentos** lista as escalas recorrentes, confirmações WhatsApp abertas (inclusive pedidos avulsos) e solicitações de ponto. Escalas, confirmações e pedidos ainda não registrados podem ser cancelados.
- Desativar funcionário remove as escalas recorrentes e cancela pedidos não registrados e confirmações WhatsApp pendentes. Marcações já registradas são preservadas.
- Ao reativar o funcionário, o RH precisa cadastrar novamente a escala para retomar os envios automáticos. O cron também ignora funcionários inativos.

## Confirmação e localização

- A localização não é obtida silenciosamente. O funcionário deve compartilhá-la no WhatsApp e responder `1`; a ordem pode ser qualquer uma, e o registro só ocorre quando os dois eventos chegam dentro do prazo.
- Links antigos de confirmação solicitam permissão de geolocalização do navegador antes de registrar.
- Coordenadas e horário de recebimento ficam vinculados à marcação. RH e o supervisor associado podem abrir o mapa pelo relatório; o comprovante enviado no WhatsApp também inclui o mapa.
- O sistema registra a localização que o funcionário compartilha, mas não consegue provar que ela veio de GPS em tempo real nem impedir coordenadas escolhidas manualmente. Defina e comunique a política de privacidade e retenção da empresa; a aplicação não apaga automaticamente esses dados.

## Checklist documental

- **Documentos** é restrito ao RH e permite marcar cada item como pendente, recebido, validado ou não aplicável (para itens condicionais).
- O sistema guarda somente o status do checklist e não armazena cópias, números ou conteúdo dos documentos. Dados sobre deficiência, dependentes e filhos devem continuar fora deste painel.

## Implantação

A migração `005_hr_roles_location_and_checklist.php` adiciona papéis, associação de supervisor, status de cancelamento, dados de localização e checklist. Execute a rotina normal de migrações (`php bin/migrate.php`) antes de liberar as novas telas.
