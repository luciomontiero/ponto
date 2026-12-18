# Ponto Jornada

Sistema de jornada em PHP 8, MySQL e JavaScript puro. Os horários da escala geram solicitações automaticamente; o funcionário recebe no WhatsApp um link individual e confirma a marcação em uma página do sistema. Cada registro confirmado recebe protocolo sequencial, hash de auditoria, origem, horário do servidor, IP e user-agent. Gestores também podem registrar manualmente com justificativa.

## Subir com Docker Compose

1. Copie `.env.example` para `.env` e substitua `DB_PASS`, `MYSQL_ROOT_PASSWORD`, `WAHA_API_KEY` e `WAHA_WEBHOOK_TOKEN` por segredos fortes e exclusivos. Restrinja o acesso ao arquivo (`chmod 600 .env`).
2. Configure `APP_URL` com a URL HTTPS pública que encaminha para este painel, por exemplo `https://ocgtech.com.br/ponto`. Para esse prefixo, configure o proxy para encaminhar `/ponto/*` ao serviço web na porta local 8000, removendo `/ponto` do caminho encaminhado.
3. Execute na pasta do projeto:

   ```sh
   docker compose up -d --build
   ```

   O Compose inicia MySQL, painel, cron e WAHA. As migrações versionadas são aplicadas automaticamente ao iniciar o painel, sem apagar os dados existentes. O MySQL e as sessões do WAHA ficam em volumes persistentes.
4. Crie um administrador se ainda não houver um:

   ```sh
   docker compose exec web php bin/create_admin.php seu_usuario
   ```

   A senha é solicitada sem ser exibida e deve ter ao menos 12 caracteres. O banco existente e as contas de administrador existentes são preservados.
5. Acesse o painel no domínio configurado ou `http://localhost:8000` para teste local. O dashboard WAHA fica em `http://129.121.37.200:3000/dashboard/`, protegido pelas credenciais `WAHA_DASHBOARD_USERNAME` e `WAHA_DASHBOARD_PASSWORD`.

## Conectar o WhatsApp ao WAHA

1. Abra `http://129.121.37.200:3000/dashboard/` e entre com `WAHA_DASHBOARD_USERNAME` e `WAHA_DASHBOARD_PASSWORD` do `.env`. A chave `WAHA_API_KEY` autentica as chamadas da API.
2. Na sessão definida por `WAHA_SESSION` (padrão `default`), solicite a conexão/QR Code e leia-o no WhatsApp do telefone dedicado: **Aparelhos conectados → Conectar aparelho**.
3. Aguarde a sessão ficar `WORKING`. O painel mostra o estado da sessão e o cron mantém as solicitações na fila quando o WAHA estiver offline.
4. Cadastre telefone com DDI e DDD e configure a escala. Por padrão, o sistema consulta `contacts/check-exists` no WAHA e usa o `chatId` retornado. Se necessário, informe um `chatId` manual no cadastro do funcionário (formato `números@c.us` ou `números@lid`); ele terá prioridade sobre a busca pelo telefone. O cron executa a cada minuto; solicitações vencidas são enviadas com link `APP_URL/p.php?t=...`. O token expira após `TOKEN_MINUTOS` (padrão 15) e pode ser usado uma única vez.
5. Opcionalmente, configure `PIN_OBRIGATORIO=true` e cadastre um PIN pessoal para cada funcionário no painel. Após cinco PINs incorretos, o link é bloqueado.

Se a aplicação estiver atrás de proxy HTTPS, encaminhe o cabeçalho `X-Forwarded-Proto: https`. A porta pública do WAHA exige API key e o webhook interno exige segredo. O dashboard informado usa HTTP sem TLS: usuário, senha e QR de sessão podem ser interceptados na rede. Restrinja a porta 3000 no firewall e prefira um proxy HTTPS com autenticação quando possível.

## Operação e auditoria

- Verifique serviços: `docker compose ps`; logs: `docker compose logs -f web cron waha`.
- Gere relatório em tela ou CSV no painel. CSV usa UTF-8 com BOM e `;` como separador.
- Para receber no WhatsApp o relatório dos últimos sete dias, salve o telefone do gestor no painel e envie `relatório` para a sessão WAHA.
- Para reenfileirar uma solicitação, use o botão **Reenviar** no painel. O token anterior é invalidado.
- Em **Solicitar registro pelo WhatsApp**, selecione funcionário/telefone e etapa. A mensagem pede resposta `1`; essa resposta registra o ponto oficialmente com protocolo e origem “WhatsApp (resposta)”. Sem resposta, nenhuma marcação é criada; o pedido expira conforme `TOKEN_MINUTOS`. O botão exige confirmação porque a resposta gera um registro real.
- Uma marcação manual exige justificativa e fica registrada em `ajustes_ponto`; o registro original confirmado não é sobrescrito nem apagado.
- Mantenha o registro manual como plano B para indisponibilidade, perda de acesso ou recusa do WhatsApp.
- Para parar os serviços sem apagar dados: `docker compose down`. Não use `docker compose down -v`, pois isso remove os volumes persistentes.

## Aviso sobre o WhatsApp

O WAHA é um gateway **não oficial** e automatiza o WhatsApp Web. Isso pode violar os termos do WhatsApp, causar instabilidade e levar ao bloqueio temporário ou permanente do número. Não há garantia de entrega nem suporte oficial. Use um chip/número dedicado, avise os funcionários sobre o canal e mantenha outro meio de comunicação e o registro manual como contingência. Não use número pessoal ou essencial para a operação.

O domínio, certificado TLS, proxy reverso e DNS são gerenciados fora destes containers. Antes de usar com funcionários, teste o acesso externo ao link de confirmação e valide as obrigações trabalhistas, políticas internas e retenção de dados com os responsáveis.
