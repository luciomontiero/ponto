<<<<<<< HEAD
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
=======
# ponto



## Getting started

To make it easy for you to get started with GitLab, here's a list of recommended next steps.

Already a pro? Just edit this README.md and make it your own. Want to make it easy? [Use the template at the bottom](#editing-this-readme)!

## Add your files

* [Create](https://docs.gitlab.com/user/project/repository/web_editor/#create-a-file) or [upload](https://docs.gitlab.com/user/project/repository/web_editor/#upload-a-file) files
* [Add files using the command line](https://docs.gitlab.com/topics/git/add_files/#add-files-to-a-git-repository) or push an existing Git repository with the following command:

```
cd existing_repo
git remote add origin https://gitlab.com/limasilvamonteiro/ponto.git
git branch -M main
git push -uf origin main
```

## Integrate with your tools

* [Set up project integrations](https://gitlab.com/limasilvamonteiro/ponto/-/settings/integrations)

## Collaborate with your team

* [Invite team members and collaborators](https://docs.gitlab.com/user/project/members/)
* [Create a new merge request](https://docs.gitlab.com/user/project/merge_requests/creating_merge_requests/)
* [Automatically close issues from merge requests](https://docs.gitlab.com/user/project/issues/managing_issues/#closing-issues-automatically)
* [Enable merge request approvals](https://docs.gitlab.com/user/project/merge_requests/approvals/)
* [Set auto-merge](https://docs.gitlab.com/user/project/merge_requests/auto_merge/)

## Test and Deploy

Use the built-in continuous integration in GitLab.

* [Get started with GitLab CI/CD](https://docs.gitlab.com/ci/quick_start/)
* [Analyze your code for known vulnerabilities with Static Application Security Testing (SAST)](https://docs.gitlab.com/user/application_security/sast/)
* [Deploy to Kubernetes, Amazon EC2, or Amazon ECS using Auto Deploy](https://docs.gitlab.com/topics/autodevops/requirements/)
* [Use pull-based deployments for improved Kubernetes management](https://docs.gitlab.com/user/clusters/agent/)
* [Set up protected environments](https://docs.gitlab.com/ci/environments/protected_environments/)

***

# Editing this README

When you're ready to make this README your own, just edit this file and use the handy template below (or feel free to structure it however you want - this is just a starting point!). Thanks to [makeareadme.com](https://www.makeareadme.com/) for this template.

## Suggestions for a good README

Every project is different, so consider which of these sections apply to yours. The sections used in the template are suggestions for most open source projects. Also keep in mind that while a README can be too long and detailed, too long is better than too short. If you think your README is too long, consider utilizing another form of documentation rather than cutting out information.

## Name
Choose a self-explaining name for your project.

## Description
Let people know what your project can do specifically. Provide context and add a link to any reference visitors might be unfamiliar with. A list of Features or a Background subsection can also be added here. If there are alternatives to your project, this is a good place to list differentiating factors.

## Badges
On some READMEs, you may see small images that convey metadata, such as whether or not all the tests are passing for the project. You can use Shields to add some to your README. Many services also have instructions for adding a badge.

## Visuals
Depending on what you are making, it can be a good idea to include screenshots or even a video (you'll frequently see GIFs rather than actual videos). Tools like ttygif can help, but check out Asciinema for a more sophisticated method.

## Installation
Within a particular ecosystem, there may be a common way of installing things, such as using Yarn, NuGet, or Homebrew. However, consider the possibility that whoever is reading your README is a novice and would like more guidance. Listing specific steps helps remove ambiguity and gets people to using your project as quickly as possible. If it only runs in a specific context like a particular programming language version or operating system or has dependencies that have to be installed manually, also add a Requirements subsection.

## Usage
Use examples liberally, and show the expected output if you can. It's helpful to have inline the smallest example of usage that you can demonstrate, while providing links to more sophisticated examples if they are too long to reasonably include in the README.

## Support
Tell people where they can go to for help. It can be any combination of an issue tracker, a chat room, an email address, etc.

## Roadmap
If you have ideas for releases in the future, it is a good idea to list them in the README.

## Contributing
State if you are open to contributions and what your requirements are for accepting them.

For people who want to make changes to your project, it's helpful to have some documentation on how to get started. Perhaps there is a script that they should run or some environment variables that they need to set. Make these steps explicit. These instructions could also be useful to your future self.

You can also document commands to lint the code or run tests. These steps help to ensure high code quality and reduce the likelihood that the changes inadvertently break something. Having instructions for running tests is especially helpful if it requires external setup, such as starting a Selenium server for testing in a browser.

## Authors and acknowledgment
Show your appreciation to those who have contributed to the project.

## License
For open source projects, say how it is licensed.

## Project status
If you have run out of energy or time for your project, put a note at the top of the README saying that development has slowed down or stopped completely. Someone may choose to fork your project or volunteer to step in as a maintainer or owner, allowing your project to keep going. You can also make an explicit request for maintainers.
>>>>>>> a4ba74f7c62c8e6b20b43bbfdbcfa97a5b33431d
