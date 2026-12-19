# Bovino Novo: regras do projeto

Toda sessão que mexe no Bovino Novo lê este arquivo:
- a API (este repositório);
- o site (`bovino-novo-web`), que o importa;
- o laboratório (`bovino-lab`), que também o importa.

As regras da agência continuam valendo: `_Agencia/claude-code/CLAUDE.md`, ligado ao `~/.claude`, e a raiz `F:\Cunha-Engenharia-Digital\CLAUDE.md`. Onde este arquivo abre uma exceção a elas, ele diz.

**Regra #0:** documento diz onde olhar, nunca o que é verdade agora. Commit, número de testes e versão no ar se conferem por comando (R5).

## Onde está cada coisa

| O quê | Onde |
|---|---|
| API (Laravel 13, PHP 8.3) | `laragon/www/bovino-novo`; worktrees em `laragon/www/bovino-novo-wt/<nome>` |
| Site (Next.js 16.4, React 19.2, Playwright 1.64) | `laragon/www/bovino-novo-web`; worktrees em `laragon/www/bovino-novo-web-wt/<nome>`. Este Next é diferente do que se conhece: ler `node_modules/next/dist/docs/` antes de escrever código (`AGENTS.md` do site). |
| Laboratório (provas em MySQL) | `laragon/www/bovino-lab`, em `spikes/007-concorrencia-real-mysql/` |
| Prova em MySQL na CI | `.github/workflows/prova-mysql.yml` da API, no MySQL 8.0.46 (a versão da homologação). Ele roda as provas de `spikes/007-concorrencia-real-mysql/ci/lista-de-provas.json` do laboratório (o branch de mesmo nome, ou a `main`). O registro público traz só uma linha por prova, e o detalhe vai cifrado para a chave do produtor (`spikes/007-concorrencia-real-mysql/CI.md`). |
| Auditoria das invariantes | `.github/workflows/auditoria-invariantes.yml` do laboratório. Roda só por disparo manual na `main`, por grupo e com teto de custo, e entra na Anthropic pela regra de federação `bovino-lab-auditoria`. Os resultados ficam em `bovino/auditoria-modulos/laboratorio/auditoria-invariantes-<mês>/`. |
| Documentos de domínio | `laragon/www/bovino/auditoria-modulos/laboratorio/`: `PRINCIPIOS-`, `INVARIANTES-BOVINO-NOVO.md`, `SCHEMA-CONTRATO-*`, `MAPA-DE-EVIDENCIA.md`, `DECISOES-ABERTAS.md`, os desenhos e `mapa-bovino-novo.html`. A pasta `bovino` é o repositório do sistema antigo: o `CLAUDE.md` de lá é do Bovino velho e não vale aqui. |
| Onde paramos | `laragon/www/bovino/HANDOFF.md`. O `PLAN.md` da API e o do site (fora do git) guardam as tarefas da etapa. O topo do mapa guarda as fases. |
| Organização do processo | `laragon/www/bovino/ROTEIRO-ORGANIZACAO.md` |
| Mapa vivo | https://admin.cunhaengenhariadigital.com.br/documentacao/bovino-novo/mapa. Envio: `bash _Agencia/ferramentas/enviar-documentacao.sh bovino-novo mapa "o que mudou"`. Conferência: `--trazer --para=<pasta nova>` e o sha256 igual ao do disco. Antes de cada envio, na pasta do mapa: `python -B ferramentas-mapa/estado_do_mapa.py --gravar mapa-bovino-novo.html` e `python -B ferramentas-mapa/conferir_mapa.py mapa-bovino-novo.html`, que tem de sair com 0. |
| Homologação (`homolog.bovino.agr.br`, KVM4) | API em `/var/www/bovino-lab/api/current`, site em `/var/www/bovino-lab/web/current`; o PHP roda como `sudo -n -u deploy-bovino-lab php`. Deploy, com a autorização permanente da R1 (as condições estão lá): `sudo -u deploy-bovino-lab -H bash /var/www/bovino-lab/{api,web}/current/deploy/atualizar.sh`. A API copia o banco, cifrado, antes de migrar. Leituras prontas em `bovino/auditoria-modulos/laboratorio/ferramentas-reteste/`. Não há usuário real, só fazendas de teste. |

## Regras do processo (aprovadas pelo produtor em 07/12/2026)

Quem faz não muda: a sessão principal commita, envia, abre e mescla. O implementador não commita.

### R1. Aprovação por nível de risco
- **Sem pedir:**
  - rodar testes;
  - criar branch e worktree;
  - commitar em branch;
  - enviar o branch e abrir o PR depois dos testes locais do nível da R3.
- **Sem pedir, com a CI verde e a revisão da R4 sem achado grave:** mesclar PR que só mexe em testes, documentos, CI ou no `bovino-lab`. Código do produto não entra aqui, mesmo que seja "interno":
  - na API: `app/`, `routes/`, `config/` e `database/`;
  - no site: `app/`, `components/` e `lib/`.

  Também fica de fora, mesmo sendo mudança de CI: o PR que mexe no próprio revisor (`.github/workflows/revisao.yml`, `.github/revisao/`) ou nas configurações do Claude Code (`.claude/`). Esse pede o "pode" do produtor (decisão de 08/12/2026). O motivo: o GitHub roda o workflow que está no próprio PR, e um PR assim poderia afrouxar a revisão que o aprova.

  A "CI verde" inclui a `prova-mysql`, que é check obrigatório da `main` da API, junto com o `test`. A `auditoria-pacotes` vermelha não trava o merge, mas vai na descrição do PR e no `HANDOFF.md`.
- **Publicar na homologação: autorização permanente** (produtor, 14/12/2026: "vamos colocar uma autorização definitiva pra não ficar parando"). Substitui o "pode publicar o item N" de 07/12/2026. A sessão principal mescla e publica sem pedir quando todas estas condições valem:
  - a CI está verde, com a `prova-mysql` na API;
  - a revisão R4 do último commit está sem achado grave, e nenhum MÉDIO dela ficou sem conserto. O comentário é lido inteiro, não só o veredito;
  - as conversas do produtor que tocam o item estão respondidas, e o código segue as respostas. Isso inclui as frases e os textos de tela. Item com pergunta ainda aberta espera a resposta;
  - a ordem é a de sempre: o PR da API, o deploy da API, a CI do site de novo contra a `main`, o PR do site e o deploy do site. O laboratório vem logo depois da API;
  - depois de cada deploy vêm as conferências (o `deployed.txt`, a versão no ar e as leituras de `ferramentas-reteste/`).

  A descrição do PR diz se migração vai junto. O deploy da API copia o banco, cifrado, antes de migrar. No mesmo turno do deploy, o roteiro ganha os passos do que entrou, o mapa é enviado, e o produtor recebe uma mensagem curta: o que entrou e onde testar.

  Deploy que falha, conferência que não bate ou qualquer dúvida sobre as condições: parar e avisar o produtor, sem tentar de novo por outro caminho.

  A autorização não cobre o PR que mexe no próprio revisor (`.github/workflows/revisao.yml`, `.github/revisao/`) nem nas configurações do Claude Code (`.claude/`): esse continua pedindo o "pode" do produtor, como no item de cima. Um item que traga uma mudança assim espera o "pode" inteiro.
- **Pede o "pode" à parte:**
  - mudar uma regra aprovada (invariante), um desenho aprovado ou um texto de tela aprovado;
  - qualquer comando que apague dado.

  Fazer o que o desenho aprovado diz não é mudar o desenho.
- **Sempre com o produtor:** decisões de domínio, publicação em produção (`bovino.agr.br`; a autorização permanente vale só para a homologação), segredos e chaves.
- **Na dúvida sobre o nível:** pede o "pode".
- **Exceção à regra da agência** "nunca dar push sem pedido explícito": no Bovino Novo, esta R1 é o pedido explícito do produtor, por escrito.

### R2. Etapas em paralelo
- Enquanto uma etapa está em código, a conversa e os desenhos da próxima já podem ser preparados e trazidos para o produtor aprovar.
- Nenhum código da próxima etapa antes da aprovação dela.

### R3. Testes
- Todo teste de regra de dinheiro, custo ou quantidade usa valores diferentes entre si. Teste só com valores iguais não conta como prova.
- Toda trava, corrida ou restrição de banco tem prova em MySQL na mesma etapa, com controle negativo (Princípio 4b).
  - A prova em MySQL roda na CI da API (`prova-mysql`). As provas da lista rodam em todo PR que muda `app/`, `bootstrap/`, `config/`, `database/`, `routes/` ou `composer.*`. A prova inteira de um item (as entradas com `so_disparo`) roda por disparo manual: `gh workflow run prova-mysql.yml -f provas=<números> -f execucoes=4`. Um roteiro novo entra na lista no mesmo PR do laboratório que o cria.
  - O MySQL local fica para escrever e depurar roteiro, uma prova por vez no `bovino_spike007`.
- Durante a tarefa: só os testes do que mudou, mais os tipos e o lint dos arquivos tocados.
- Antes de cada commit da API: a suíte inteira da API (cerca de 2 min) e o `vendor/bin/pint --test`.
- A suíte de tela inteira roda na CI de cada PR, não no computador local. No local, ela roda inteira só quando a CI não consegue conferir.
  - **Exceção à regra da agência de 02/12/2026**, que pede a suíte lenta inteira no local antes do PR.
  - **No local, durante a tarefa** (produtor, 19/12/2026: tirar a espera do implementador), rodam só os arquivos de tela criados ou mudados, num tamanho só: o `computador`, ou o `celular` quando o conserto é do celular. O outro tamanho e os arquivos vizinhos, mesmo quando a mudança mexe numa peça comum, ficam para a CI do PR, e o que ela achar volta como conserto. O lint, o `npm run unidade`, os tipos e o build continuam inteiros antes do PR.
  - **Sem vídeo** nos testes de tela (`video: "off"`, produtor, 19/12/2026): o `retain-on-failure` gravava todo teste e só apagava depois, sem ganhar tempo. O rastro e a foto da falha continuam.
  - A CI do site testa contra o branch da API de mesmo nome (B0), e contra a `main` quando ele não existe: o branch do site e o da API de um mesmo item têm o mesmo nome. O merge da API apaga o branch dela no GitHub, senão a CI do site continua usando o branch velho (decisão do produtor, 08/12/2026). Depois do merge da API, a CI do site roda de novo, já contra a `main`, antes do merge do site.
- Falha que some ao repetir:
  1. antes de repetir, copiar para fora do projeto a pasta de cada falha em `test-results/` (foto, `error-context.md`, `trace.zip`);
  2. repetir só o arquivo;
  3. procurar a causa no rastro guardado.

### R4. Revisão independente
- Quem escreveu o código não aprova o próprio código.
- Cada PR recebe uma revisão separada, só de leitura, contra o `INVARIANTES-BOVINO-NOVO.md`, rodando junto com a CI. Ela procura:
  - regra furada;
  - teste com valores iguais;
  - acesso a dado de outra fazenda;
  - migração sem volta.
- O resultado vai no PR como comentário. Achado grave bloqueia o merge.
- **Plano B, quando falta crédito da API** (produtor, 15/12/2026: "não dá pra ficar 12 dias esperando").
  - **Quando vale:** a revisão da CI usa o crédito mensal da API que vem com o plano: US$ 100, que entram todo dia 27. Quando ele acaba, ela para no 1º turno, com US$ 0,00. Até o crédito voltar, a mesma revisão roda neste computador, pela assinatura do Claude Code. O script só roda num commit cuja revisão da CI terminou com FALHA, sem resposta do revisor (ele lê o veredito no artefato da execução); um veredito da CI, grave ou não, não se troca pela revisão local.
    - **Também vale quando o GitHub não começa a CI por cobrança** (produtor, 19/12/2026: "não dá para esperar"). O site é privado e gasta minutos pagos de Actions; quando eles acabam ou o pagamento falha, o GitHub recusa todos os trabalhos sem rodar nenhum passo. O script aceita essa execução como FALHA só se ela falhou e todos os trabalhos dela falharam sem nenhum passo, cada um com a anotação de cobrança do GitHub. O rodapé diz qual dos dois motivos valeu. Enquanto a CI do site não roda, a suíte de tela inteira, nos dois tamanhos, o lint, o `unidade`, os tipos e o build rodam no computador antes do merge, e a descrição do PR traz o resultado. A API é pública e não gasta minutos.
  - **Como rodar:** da pasta da API, com a `main` em dia (`git pull`): `bash .github/revisao/revisao-local.sh <pasta do repositório> <PR>`, por exemplo `. 125` ou `../bovino-novo-web 62`. Mais de uma revisão pode rodar ao mesmo tempo.
  - **O que não muda:**
    - as instruções, que vêm da base do PR;
    - o modelo, fixo no script;
    - a versão do Claude Code: a do `revisao.yml` da `main`, rodada por `npx`, sem mexer no Claude Code da máquina;
    - os documentos de domínio, que vêm da `origin/main` do `bovino`;
    - as travas: só as ferramentas de leitura (`--tools "Read,Grep,Glob"`), `--restricted`, `--safe-mode`, sem MCP;
    - o código do PR inteiro na pasta do revisor, como no checkout da CI, sem o `.git` e sem a `.claude/` do PR.

    O revisor roda num processo novo, sem as variáveis da sessão que o chamou, e não vê a conversa de quem escreveu o código.
  - **O resultado:** vai no PR como comentário. Para a R1, ele vale no lugar do comentário da CI enquanto falta crédito.
    - **A diferença:** o comentário sai pela conta de quem roda o script, e não pelo robô do GitHub.
    - **As garantias:**
      - o script só roda se for igual ao da `main` da API, e só num PR aberto para a `main`, que não é rascunho;
      - antes de o revisor rodar, o PR recebe um aviso de que a revisão começou: a tentativa interrompida fica à vista e segura outra revisão do mesmo commit;
      - antes de receber o PR, o revisor passa por uma conferência: o script lê as ferramentas, os servidores MCP, o modo de permissão e os plugins que ele recebeu. Com algo além de Read, Grep e Glob, com algum servidor MCP, fora do modo `default` ou com plugin que não seja de fábrica, ele não recebe o PR, e a revisão fica como FALHA. As instruções vão pelo stdin: no Windows, um argumento com quebra de linha fazia as travas se perderem (17/12/2026);
      - toda revisão vai ao PR, qualquer que seja o resultado, antes de o veredito aparecer na tela;
      - um commit tem uma revisão só, mesmo se ela for interrompida ou der FALHA: o script anota no `.git` da API cada revisão que começa. Para outra revisão, um commit novo (pode ser vazio);
      - o rodapé traz o commit revisado, o veredito, o modelo que respondeu, a versão do Claude Code e o hash do script e das instruções.
    - **A regra:** a sessão não edita esse comentário, não escreve um à mão e não roda o revisor por outro caminho.
    - **O que sobra:** quem escreveu o código é quem roda o script, e a conta que comenta é a mesma. O script não impede uma sessão de burlar isso: o que segura é a regra acima. A revisão da CI não tem esse risco.
  - A revisão da CI continua ligada e volta a valer quando o crédito volta.

### R5. Mapa e documentos
- O estado (commits, número de testes, versão na homologação) sai de comando (git, suíte, servidor), nunca copiado à mão de outro documento.
- O mapa vai ao admin nos marcos: deploy, decisão que precisa do produtor, item ou etapa fechada. Não vai a cada passo intermediário.
- Ao atualizar o mapa, conferir que nenhuma seção contradiz o topo. Contradição achada é corrigida ou marcada como "histórico".
- Antes de cada envio do mapa: o `estado_do_mapa.py --gravar` (o estado sai de comando) e o `conferir_mapa.py`, que tem de sair com 0 (comandos em "Onde está cada coisa").
- **Roteiro de teste com respostas** (regra da agência, 07/12/2026; como fazer em `_Agencia/playbooks/roteiro-de-teste.md`):
  - cada parte que entra no ar para o produtor testar ganha os seus passos no roteiro da etapa, na Documentação do admin (`bovino-novo/roteiro-teste-<etapa>`);
  - cada passo tem um código fixo, o "Esperado" com o texto exato da tela e as opções A (funcionou), B (estranhei) e C (não consegui testar);
  - no início de cada sessão, ler as respostas com `bash _Agencia/ferramentas/enviar-documentacao.sh --respostas bovino-novo roteiro-teste-<etapa>`;
  - erro vira correção, que vai ao ar pela autorização permanente da R1; pergunta vira resposta escrita no próprio passo; recomendação fica guardada para o produtor decidir.
  - Roteiro em markdown solto ou no chat não conta.

### R6. Segredos
- Chave de API só por variável de ambiente ou segredo da CI.
- Nunca em arquivo do repositório, nunca em log, nunca no mapa.
- A senha de entrada da homologação mora em `_Agencia/segredos/` e nunca aparece numa linha de comando nem na saída.

## Como testar
- **API:**
  - `php artisan test`, sem `--parallel`, que não existe aqui. Durante a tarefa: `php artisan test tests/Feature/<pasta>`.
  - Antes do commit: `vendor/bin/pint --test`. Um hook da agência formata o PHP editado.
  - O `tests/Unit/HojeSoNaAjudaTest.php` proíbe em `app/` o "hoje" do servidor.
- **Site:**
  - `npm run lint`, `npm run unidade` e `npm run build`. A CI roda os três, e o `unidade` traz regras do código que o lint não pega (a DSr1: nome de horário só em `lib/horario.ts`). Ele ficou de fora do PR #45 e quebrou a CI (09/12/2026).
  - `npm run typecheck`: num worktree novo, só passa depois de um `npm run build`, que gera os tipos.
  - Testes de tela: ver `e2e/LEIA-ME.md`. Num worktree, usar `E2E_PASTA_API`, `E2E_PORTA_API`, `E2E_PORTA_WEB` e `E2E_DB_DATABASE` próprios. Uma suíte por vez em cada banco e porta, com o MySQL do Laragon de pé.
  - Na CI, a suíte de tela roda em quatro trabalhos ao mesmo tempo: os dois tamanhos, cada um em duas partes (`produtor` e `proprias`, `e2e/partes.ts` do site), cada trabalho com o seu MySQL 8.0.46 (produtor, 19/12/2026; PR #73 do site). Um arquivo de tela novo cai na `proprias` e usa uma fazenda própria; se depender do que outro arquivo deixou na fazenda do produtor, entra na lista da `produtor`.
- **MySQL de verdade:** no `bovino-lab`, com um banco próprio por spike e `CACHE_STORE=database`, como na homologação. A CI da API roda as mesmas provas (R3).
- **Fim de linha:** o site e o laboratório usam `core.autocrlf=true`. Lá, o disco tem CRLF de propósito: conferir o CR no que entrou no commit (`git show HEAD:<arquivo>`), não no disco.

## Convenções do código da API
- Toda ação é um serviço que grava todos os efeitos numa transação, e cada efeito vira evento no histórico (`_Agencia/playbooks/vinculos-entre-modulos.md`).
- Recusa de regra é `DomainException`. Num pedido a `api/*`, ela vira uma linha INFO no registro, sem rastro (`bootstrap/app.php`).
- O "hoje" da fazenda vem de `App\Support\HojeDaFazenda::de($fazenda)` (`agora()`, `data()`, `dia()` e `diaDe($instante)`), no horário da própria fazenda (`fazendas.fuso`, tirado do estado; DAr13, INV-071). O objeto nasce ANTES do `DB::transaction`. Num negócio entre duas fazendas, cada lado usa o horário dele. O app roda em UTC.
- As rotas de cada domínio ficam num arquivo próprio, incluído pelo `routes/api.php` (exemplo: `routes/conta.php`).
- **Limites:**
  - sempre com nome (`RateLimiter::for` no `AppServiceProvider`), nunca `throttle:x,y`;
  - o apelido `throttle` é o `LimiteAtomico`, e o `RateLimiter` é a `ContagemAtomica` (DA5b): os dois contam antes de conferir;
  - contagem que decide fica fora da transação da ação;
  - a cada versão maior do Laravel, rodar de novo o `run_entrar.php` do spike 007.
- O endereço real de quem pede vem do `ProxyDaCloudflare`, que usa o `CF-Connecting-IP` só quando o pedido chega das faixas da Cloudflare.
- Não instalar o Laravel Boost. Este arquivo substituiu o texto de instalação dele.

## Quem faz o quê (padrão da agência)
- O arquiteto planeja e grava as tarefas da etapa aprovada no `PLAN.md`.
- O implementador executa no worktree, marca `[x]` e não commita.
- A sessão principal orquestra, revisa, commita, abre e mescla os PRs (R1), e atualiza o `HANDOFF.md`, o `AGORA.md` e o mapa.
- O pedido ao implementador diz o worktree, as tarefas do `PLAN.md` e o nível de teste da R3. O resto está neste arquivo.
