# A rodada da noite

Sem minutos de Actions no site, a suíte de tela dos PRs prontos do site roda de madrugada no computador da agência, e o resultado vai ao PR e a um registro que a sessão lê de manhã. Decisão do produtor em 19/12/2026 ("CI menos vezes"); as decisões DCIM1 a DCIM11 estão no `PLAN.md` da API (fora do git), e o texto das regras está no `CLAUDE.md`.

Esta pasta mora na API, que é pública (a CI dela é grátis e a R4 revisa a pasta). **Um PR que mexe nela espera o "pode" do produtor**, como o do revisor: a rodada roda sozinha no PC dele, com a conta dele do GitHub.

## Os arquivos

| Arquivo | Para quê |
|---|---|
| `rodar-noite.sh` | A rodada inteira. Modos: sem nada (a noite), `--agora [--pr N]` (de dia, a pedido do produtor), `--simular [--pr N]` (diz o que faria, sem subir nada). |
| `par.sh` | Diz o par de um PR (ou da `main`) e se ele já tem resultado nas quatro partes. |
| `registrar-nuvem.sh` | Põe no registro o resultado de uma parte que rodou na nuvem do Claude Code, depois de conferir o commit, o branch em dia e os números. |
| `preparar-vez.sh` | Deixa prontas a pasta do site e a da API de uma vez: o merge do PR com a `main`, a API do B0, as dependências. |
| `mysql-noite.sh` | Cria, sobe, confere e para o MySQL 8.0.40 da noite (porta 3317). |
| `resumo-json.cjs` | Lê o relatório json do Playwright: testes, falhas, o teste mais longo, os arquivos que falharam. |
| `instalar-tarefa-noite.ps1` | Cria a tarefa do Windows "Bovino Novo, rodada da noite" (`-Desligar`, `-Ligar`, `-Mostrar`). A ação dá ao bash a entrada `/dev/null` e manda as duas saídas para `logs/tarefa-AAAA-MM-DD.log`: no `conhost --headless` da tarefa, a entrada e a saída de erro do bash não valem, e um `comando >&2` nem roda (a primeira noite, 20/12/2026, parou em "O MySQL da noite não subiu" por isso). Mudou o instalador: rodá-lo de novo, que recria a tarefa. |
| `testes/` | Os testes dos scripts, com `gh`, `git`, `npm` e `composer` falsos. A CI da API os roda (`deploy-script`). |

## O par (DCIM2)

A suíte só lê duas árvores: a do site e a da API. Com as mesmas duas, o teste é o mesmo (o squash troca o commit, mas a árvore fica). O par de um PR é o último commit dele mais a árvore da API que o B0 usaria: o branch de mesmo nome do branch do site, senão a `main`.

- **O artefato da CI** (o `ci.yml` do site): `e2e-<árvore do site testada>-<árvore da API>-<projeto>-<parte>-<verde|vermelho>`, por 30 dias. Dentro vai o `par.txt`, com linhas `chave=valor`: `commit_do_pr`, `commit_testado`, `commit_da_api`, `arvore_site`, `arvore_api`, `projeto`, `parte`, `resultado`. O `par.sh` lê só o nome do artefato e o commit da execução; o `par.txt` fica para quem quiser conferir.
- **O registro da noite**, `laragon/data/bovino-noite/resultados.tsv`, uma linha por parte, separada por tabulação, sempre com as 16 colunas (o que falta vai como `-`): quando, origem (`noite` ou `nuvem`), alvo (`pr<N>` ou `main`), commit do PR, árvore do site testada, ref da API, commit da API, árvore da API, projeto, parte, resultado, testes, falhas, minutos, teste mais longo (s) e pasta dos rastros (na nuvem, o endereço da sessão).
- **O resultado do par** (`par.sh`): `VERDE`, `VERDE_NA_REPETICAO` (não é verde: a sessão acha a causa antes), `VERMELHO`, `SEM_RESULTADO` ou `CONFLITO`. Por parte, vermelho vale mais que verde na repetição, que vale mais que verde. Sai com 0 só no `VERDE`. Verde é o par com resultado nas quatro partes, na CI, na noite ou na nuvem.
- `bash .github/noite/par.sh <pasta do site> <PR>|main [--commit-vermelho]`. Com `--commit-vermelho`, a pergunta é se o commit tem algum vermelho, com qualquer árvore da API (a rodada não roda de novo um commit vermelho).

## O que a rodada faz (DCIM6 a DCIM9)

1. **A máquina livre:** as portas 8391, 8392, 3391, 3392 e 3317 sem ninguém ouvindo, nenhum `node.exe` com `playwright` na linha de comando e o processador abaixo de 40% na média de 1 minuto. Ocupada, espera de 10 em 10 min até as 02:30 do PC e desiste, registrando "máquina ocupada". O `--agora` confere só as portas e a trava.
2. **A trava:** `laragon/data/bovino-noite/trava`, com o PID do Windows, a hora e os PIDs que a rodada abriu. Uma trava velha (o processo morreu, ou mais de 8 h) se resolve na rodada seguinte: mata só os PIDs anotados que ainda vivem. **A trava de antes do último início do Windows** (tela azul, falta de luz, reinício; a hora do início sai do `/proc/uptime`) só se limpa, sem matar nada: os PIDs dela morreram com o Windows, e o número de cada um pode ter ido para outro programa, que a rodada mataria. O dono "vivo" dela também não segura a rodada, e a rodada deixa no registro que a anterior parou no reinício. Como a hora do início sai do relógio, uma porta da rodada ocupada (8391, 8392, 3391, 3392 ou 3317) faz a trava ficar: é sinal de uma rodada viva depois de uma correção grande de hora. As variáveis `NOITE_SO_FUNCOES` e `NOITE_INICIO_WINDOWS` só valem no teste, com `source`; com o script executado, ele avisa e segue sem elas (21/12/2026: a tela azul da 01:05 deixou a trava com quatro PIDs; teste em `testes/testar-trava.sh`).
3. **Cada PR pronto, do menor para o maior:** o `par.sh` pula o que já tem resultado, o commit que já tem vermelho e o conflito (que registra `CONFLITO`). Os outros: o rápido (lint, unidade, build, tipos; vermelho para o PR ali) e as quatro partes em duas vezes ao mesmo tempo (`NOITE_TRABALHOS=2`, ou `1` para uma vez só): a vez 1 roda `computador/produtor` e `computador/proprias`, a vez 2 roda `celular/produtor` e `celular/proprias`. Cada parte começa com o banco do zero.
4. **O comando de cada parte:** `CI=1 E2E_PARTE=… E2E_PASTA_API=… E2E_PORTA_API=839<v> E2E_PORTA_WEB=339<v> E2E_DB_PORT=3317 E2E_DB_DATABASE=bovino_novo_e2e_noite_<v> E2E_PHP=<php 8.3.30> npx playwright test --project=… --timeout=120000 --reporter=list,json`. O `CI=1` faz o Playwright não reaproveitar servidor de outra sessão. **O teste tem 120 s, o dobro da CI:** este computador é mais lento. Um teste acima de 60 s vira aviso no registro.
5. **Falha:** os rastros vão antes para `rastros/<data>/<alvo>-<commit7>-<projeto>-<parte>/` (R3), e só os arquivos que falharam rodam de novo uma vez. `VERDE` (nada falhou), `VERDE_NA_REPETICAO` ou `VERMELHO`. Uma parte tem até 75 min; às 06:30 o vigia mata o que roda (`taskkill //T //F`) e registra `INTERROMPIDA`.
6. **O comentário da noite no PR:** um por par, com a marca `<!-- rodada-da-noite commit=… api=… resultado=… -->`. A sessão não o edita nem o escreve à mão.
7. **A revisão local** (DCIM8): só com a suíte `VERDE`, da cópia `bovino-novo-wt/noite` na `main`, com `revisao-local.sh <site> <PR>`. O próprio script confere o plano B e se o commit já tem revisão. Se o `revisao-local.sh` da `origin/main` mudou durante a noite, a revisão não roda e o registro diz o motivo.
8. **No fim, se sobrar tempo:** a `main` do site, sem o rápido e sem revisão, só quando o par dela não tem resultado e a rodada do GitHub da noite não está andando.
9. **Os prazos:** não começa PR depois das 05:00 do PC; não começa quando a estimativa (a maior das três últimas rodadas, em `duracoes.txt`, ou 120 min sem histórico) passa das 06:30.

## Onde ficam as coisas

`laragon/data/bovino-noite/` (fora do `www`, que é o que o backup do disco leva): `ultima-noite.md` (a manhã lê), `noites/AAAA-MM-DD.md`, `resultados.tsv`, `duracoes.txt`, `rastros/` e `logs/` (a saída da tarefa, `tarefa-AAAA-MM-DD.log`, e os logs de cada parte; os de mais de 14 dias saem), `mysql-8.0/` (os dados do MySQL da noite) e `trava/`.

Os recursos da noite são só dela, e nenhuma sessão os usa: o MySQL 8.0.40 da porta 3317; os bancos `bovino_novo_e2e_noite_1` e `_2`; as portas 8391, 8392, 3391 e 3392; as cópias `bovino-novo-wt/noite` (solta, na `origin/main`, atualizada no começo de cada rodada, nunca à força), `bovino-novo-wt/noite-api-1` e `-2`, `bovino-novo-web-wt/noite-1` e `-2`. O `npm ci` e o `composer install` só rodam quando o `package-lock.json` ou o `composer.lock` mudou desde a última vez daquela pasta.

O MySQL da noite é o 8.0.40, e não o 8.0.46 da CI e da homologação: a diferença é de correções, não de recursos. Ele roda em UTC, como o contêiner da CI.

## De manhã

1. Ler `laragon/data/bovino-noite/ultima-noite.md`. Sem registro da noite, ela não rodou.
2. Para cada PR: `bash .github/noite/par.sh <pasta do site> <PR>` tem de dizer `VERDE`, e o comentário da revisão do último commit é lido inteiro. Só então o merge e a publicação pela R1.
3. `VERDE_NA_REPETICAO` e `VERMELHO`: achar a causa no rastro guardado e escrevê-la na descrição do PR.
4. Se o registro diz que o comentário da revisão não foi ao PR, a sessão o publica sem mudar nada, pelo comando que o script mostrou.

## Na nuvem (produtor, 23/12/2026)

As mesmas quatro partes rodam na nuvem do Claude Code, cada uma na sua máquina, em menos de 20 minutos, sem carregar este computador. Como montar e disparar: `_Agencia/playbooks/suite-na-nuvem.md`, no repositório da agência.

1. O branch do PR está em dia com a `main` do site, e o rápido (lint, unidade, tipos e build) passou.
2. Uma tarefa por parte. Cada uma confere os dois commits antes de rodar e, na falha, copia os rastros, lê a causa e repete uma vez só os arquivos que falharam.
3. A sessão lê o registro de cada execução (não o aviso, nem o resumo) e grava: `bash .github/noite/registrar-nuvem.sh <pasta do site> <PR> <commit do site> <commit da API> <projeto> <parte> <total> <passaram> <falharam> <pulados> <passou|falhou|-> <minutos> <sessão>`.
4. O `par.sh` dá o veredito, como na noite. A revisão local da R4 roda à parte.
5. Os quatro resultados e os endereços das sessões vão num comentário do PR.

A máquina da nuvem traz um Chromium de outra versão que não a do Playwright do projeto, e o download da certa é bloqueado. O comentário do PR diz a versão usada.

## Quando os minutos voltam

A CI faz tudo no PR pronto; a noite acha o par com o resultado da CI e não roda nada. A tarefa fica ligada: sem nada para fazer, só registra que não havia PR sem resultado. Para desligar: `instalar-tarefa-noite.ps1 -Desligar`.

## Os testes dos scripts

`bash .github/noite/testes/testar-par.sh`, `testar-registrar-nuvem.sh`, `testar-preparar-vez.sh` (repositórios locais de mentira, sem rede) e `testar-rodar-noite.sh` (o `--simular`). Nenhum sobe MySQL nem roda a suíte de tela. O `mysql-noite.sh` se prova de verdade: `bash .github/noite/mysql-noite.sh iniciar`, `estado`, `parar` (porta 3317, pasta própria).
