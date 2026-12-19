#!/usr/bin/env bash
# Revisão R4 local: o plano B da R4 (produtor, 15/12/2026).
#
# A revisão da CI (.github/workflows/revisao.yml) entra na API da Anthropic com o crédito
# mensal do plano. Quando o crédito acaba, ela para no 1º turno, com US$ 0,00. Aí esta mesma
# revisão roda no computador, pela assinatura do Claude Code, até o crédito voltar.
# É a mesma revisão da CI:
#   - as instruções vêm da base do PR (.github/revisao/instrucoes.md da main);
#   - o mesmo modelo, fixo aqui (não se troca por variável);
#   - os documentos de domínio da origin/main do repositório bovino;
#   - as mesmas travas: só leitura (Read, Grep, Glob), --restricted, --safe-mode, sem MCP;
#   - a mesma versão do Claude Code, lida do revisao.yml da main da API e rodada por npx
#     (o efeito de --restricted e --safe-mode depende da versão);
#   - o revisor é um processo novo, sem as variáveis desta sessão: não vê a conversa
#     de quem escreveu o código.
# O comentário é posto pela conta de quem roda (na CI, pelo robô do GitHub). Por isso:
#   - o script só roda se for igual ao da main da API (menos no PR que o cria);
#   - toda revisão vai ao PR, qualquer que seja o resultado, antes de o veredito aparecer
#     na tela, e um commit tem uma revisão só. O script anota no .git da API cada revisão
#     que começa, e com uma revisão do commit já começada ou já no PR não roda de novo, nem
#     se a anterior foi interrompida ou deu FALHA. Para outra revisão, um commit novo (pode
#     ser vazio). Assim cada tentativa fica registrada no PR, e quem lê vê quantas houve;
#   - o rodapé traz o hash do script e das instruções, o modelo que respondeu e a versão do
#     Claude Code que rodou.
# O que sobra (a revisão da CI não tem esse risco): a sessão que escreveu o código é a
# que roda o script, e a conta que comenta é a mesma dela.
#
# Uso, de dentro de uma cópia da API (a pasta principal ou um worktree), com a pasta do
# repositório revisado e o número do PR:
#   bash .github/revisao/revisao-local.sh <pasta do repositório> <número do PR>
# Exemplos, da pasta laragon/www/bovino-novo:
#   bash .github/revisao/revisao-local.sh . 125
#   bash .github/revisao/revisao-local.sh ../bovino-novo-web 62
# O repositório bovino (os documentos) fica ao lado: <pasta do repositório>/../bovino.
# Mais de uma revisão pode rodar ao mesmo tempo, inclusive no mesmo repositório.
#
# Sai com 0 só com "VEREDITO: SEM ACHADO GRAVE". O resultado vai sempre ao PR, como
# comentário novo. O comentário é lido inteiro antes do merge (R1), não só o veredito.
set -euo pipefail

MODELO=claude-opus-5-5

if [ $# -ne 2 ]; then
  echo "Uso: bash revisao-local.sh <pasta do repositório> <número do PR>" >&2
  exit 2
fi
REPO="$(cd "$1" && pwd)"
PR="$2"

DOCS_REPO="$(cd "$REPO/../bovino" && pwd)"
ESTE_SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
API="$(git -C "$(dirname "$ESTE_SCRIPT")" rev-parse --show-toplevel)"

# Nenhuma busca grava o FETCH_HEAD, o PR vai para uma referência só dele, e uma busca que
# bate na trava de outra revisão tenta de novo.
buscar() {
  local tentativa
  for tentativa in 1 2 3 4 5; do
    git "$@" && return 0
    sleep 3
  done
  return 1
}

# Os repositórios certos: a API (de onde vem este script), o revisado e o dos documentos.
confere_origem() {
  local url
  url="$(git -C "$1" remote get-url origin)"
  if ! printf '%s\n' "$url" | grep -Eq "github\.com[:/]cunhaeddie-coder/$2(\.git)?$"; then
    echo "A pasta $1 não é o repositório $2 (origin: $url)." >&2
    exit 1
  fi
}
confere_origem "$API" bovino-novo
confere_origem "$DOCS_REPO" bovino
case "$(git -C "$REPO" remote get-url origin)" in
  *cunhaeddie-coder/bovino-novo|*cunhaeddie-coder/bovino-novo.git|*cunhaeddie-coder/bovino-novo-web|*cunhaeddie-coder/bovino-novo-web.git) ;;
  *) echo "A pasta $REPO não é a API nem o site do Bovino Novo." >&2; exit 1 ;;
esac

# Este script tem de ser o da main da API. Só o PR que o cria (a main ainda não o tem)
# usa a versão dele mesmo, e o rodapé diz isso.
# Os commits vão pelo número, e não por "origin/main:<caminho>": no Git Bash, um argumento
# assim, com caminho começando por ponto, vira caminho do Windows.
buscar -C "$API" fetch -q --no-write-fetch-head origin main
MAIN_API="$(git -C "$API" rev-parse origin/main)"
if git -C "$API" cat-file -e "$MAIN_API:.github/revisao/revisao-local.sh" 2>/dev/null; then
  if ! git -C "$API" show "$MAIN_API:.github/revisao/revisao-local.sh" | cmp -s - "$ESTE_SCRIPT"; then
    echo "Este script não é o da main da API: rode a versão da main (git pull na pasta da API)." >&2
    exit 1
  fi
  ORIGEM_SCRIPT="o da main"
else
  ORIGEM_SCRIPT="do próprio PR (a main ainda não o tem)"
fi
HASH_SCRIPT="$(sha256sum "$ESTE_SCRIPT" | cut -c1-12)"

# A mesma versão do Claude Code da CI: o efeito de --restricted e --safe-mode depende dela.
# Ela vem do revisao.yml da main da API e roda por npx, sem mexer no Claude Code da máquina.
VERSAO_CLAUDE="$(git -C "$API" show "$MAIN_API:.github/workflows/revisao.yml" \
  | grep -oE '@anthropic-ai/claude-code@[0-9]+\.[0-9]+\.[0-9]+' | head -1 | cut -d@ -f3)"
if [ -z "$VERSAO_CLAUDE" ]; then
  echo "Não achei a versão do Claude Code no revisao.yml da main: a revisão local não roda." >&2
  exit 1
fi
CLAUDE_FIXO=(npx -y "@anthropic-ai/claude-code@$VERSAO_CLAUDE")
if [ "$("${CLAUDE_FIXO[@]}" --version 2>/dev/null | awk '{print $1}')" != "$VERSAO_CLAUDE" ]; then
  echo "Não deu para rodar o Claude Code $VERSAO_CLAUDE por npx: a revisão local não roda." >&2
  exit 1
fi

cd "$REPO"
buscar -C "$DOCS_REPO" fetch -q --no-write-fetch-head origin
MAIN_DOCS="$(git -C "$DOCS_REPO" rev-parse origin/main)"

INFO="$(gh pr view "$PR" --json headRefOid,baseRefOid,isCrossRepository,state,headRefName,baseRefName,isDraft \
  --jq '[.headRefOid, .baseRefOid, (.isCrossRepository|tostring), .state, .headRefName, .baseRefName, (.isDraft|tostring)] | join(" ")')"
read -r HEAD BASE FORK ESTADO RAMO RAMO_BASE RASCUNHO <<< "$INFO"
# Como na CI: só PR aberto, para a main, que não é rascunho nem vem de fork.
if [ "$FORK" = "true" ] || [ "$ESTADO" != "OPEN" ] || [ "$RAMO_BASE" != "main" ] || [ "$RASCUNHO" = "true" ]; then
  echo "O PR $PR não é revisado aqui (fork: $FORK, estado: $ESTADO, base: $RAMO_BASE, rascunho: $RASCUNHO)." >&2
  exit 1
fi
echo "PR $PR ($RAMO): revisando $HEAD contra a base $BASE."

# A revisão local só substitui a da CI que falhou sem resposta do revisor (sem crédito da
# API, por exemplo). O script lê o veredito que a CI guarda no artefato de cada execução do
# revisao.yml para este commit. Ele segue só se pelo menos uma terminou com FALHA e nenhuma
# deu outro veredito. Com a CI ainda rodando, sem execução da CI para o commit ou sem o
# artefato, não roda (GRAVE da revisão do 0b6bf8c: um ACHADO GRAVE da CI não se troca).
# A exceção é a execução que o GitHub nem começou por cobrança da conta (produtor, 19/12/2026:
# os minutos de Actions do repositório privado acabaram). Ela também não tem resposta do
# revisor, e vale como FALHA só se a execução falhou e todos os trabalhos dela falharam sem
# nenhum passo, cada um com a anotação de cobrança do GitHub.
nao_comecou_por_cobranca() {
  local trabalhos tid conclusao passos
  [ "$(gh run view "$1" --json conclusion --jq .conclusion < /dev/null)" = "failure" ] || return 1
  trabalhos="$(gh run view "$1" --json jobs --jq '.jobs[] | "\(.databaseId) \(.conclusion) \(.steps | length)"' < /dev/null)" || return 1
  [ -n "$trabalhos" ] || return 1
  while read -r tid conclusao passos; do
    [ "$conclusao" = "failure" ] && [ "$passos" = "0" ] || return 1
    gh api "repos/{owner}/{repo}/check-runs/$tid/annotations" --jq '.[].message' < /dev/null \
      | grep -qF "The job was not started because recent account payments have failed or your spending limit needs to be increased" \
      || return 1
  done <<< "$trabalhos"
}
CI_DIR="$(mktemp -d "${TMPDIR:-/tmp}/revisao-local-$PR-ci-XXXXXX")"
EXECUCOES="$(gh run list --workflow revisao.yml --commit "$HEAD" --limit 50 --json databaseId,status \
  --jq '.[] | "\(.databaseId) \(.status)"')" || { echo "Não deu para ler as execuções da revisão da CI." >&2; exit 1; }
CI_FALHA=""
CI_COBRANCA=""
while read -r ID STATUS; do
  [ -n "$ID" ] || continue
  if [ "$STATUS" != "completed" ]; then
    echo "A revisão da CI do commit $HEAD ainda está rodando (execução $ID): espere o resultado." >&2
    exit 1
  fi
  if gh run download "$ID" -n "revisao-$PR-$MODELO" -D "$CI_DIR/$ID" > /dev/null 2>&1; then
    V_CI="$(head -n 1 "$CI_DIR/$ID/veredito.txt" 2> /dev/null || true)"
    if [ "$V_CI" != "FALHA" ]; then
      echo "A revisão da CI já deu veredito para o commit $HEAD (execução $ID: ${V_CI:-sem veredito})." >&2
      echo "A revisão local só substitui a da CI que falhou sem resposta do revisor." >&2
      exit 1
    fi
    CI_FALHA=sim
  elif nao_comecou_por_cobranca "$ID"; then
    CI_COBRANCA=sim
  fi
done <<< "$EXECUCOES"
if [ -n "$CI_FALHA" ]; then
  MOTIVO_PLANO_B="sem crédito da API"
elif [ -n "$CI_COBRANCA" ]; then
  MOTIVO_PLANO_B="o GitHub não começou a CI, por cobrança da conta"
else
  echo "Nenhuma revisão da CI do commit $HEAD terminou com FALHA (sem resposta do revisor): a revisão local não roda." >&2
  exit 1
fi
echo "A revisão da CI do commit $HEAD falhou sem resposta do revisor ($MOTIVO_PLANO_B): a revisão local pode rodar."

# Um commit, uma revisão: se o PR já tem uma revisão local deste commit, posta por esta
# conta, ou se uma revisão dele já começou nesta máquina, não roda de novo. Vale também
# para a interrompida e para a FALHA (o revisor não devolveu nada): para outra revisão,
# um commit novo, que pode ser vazio.
EU="$(gh api user --jq .login)"
if ! printf '%s\n' "$EU" | grep -Eq '^[A-Za-z0-9-]+$'; then
  echo "Não deu para saber a conta do gh ($EU)." >&2
  exit 1
fi
# A leitura dos comentários que falha para o script: sem ela, não dá para saber se o
# commit já tem revisão (OBSERVAÇÃO da revisão do 0b6bf8c).
COMENTARIOS="$(gh pr view "$PR" --json comments --jq ".comments[] | select(.author.login == \"$EU\") | .body")" \
  || { echo "Não deu para ler os comentários do PR $PR." >&2; exit 1; }
JA="$(printf '%s\n' "$COMENTARIOS" \
  | grep -oE "<!-- revisao-local(-inicio)? commit=$HEAD( veredito=[A-Z_]+)? -->" | head -1 || true)"
if [ -n "$JA" ]; then
  echo "O commit $HEAD já tem revisão local no PR ($JA). Um commit, uma revisão: para outra, um commit novo." >&2
  exit 1
fi
ANOTACOES="$(cd "$API" && cd "$(git rev-parse --git-common-dir)" && pwd)/revisao-local"
mkdir -p "$ANOTACOES"
ANOTACAO="$ANOTACOES/$(basename "$(git -C "$REPO" remote get-url origin)" .git)-$HEAD"
if [ -e "$ANOTACAO" ]; then
  echo "Uma revisão do commit $HEAD já começou nesta máquina ($ANOTACAO: $(tail -n 1 "$ANOTACAO"))." >&2
  echo "Um commit, uma revisão: para outra, um commit novo. Um comentário gerado e não publicado fica na pasta da revisão anotada." >&2
  exit 1
fi

buscar fetch -q --no-write-fetch-head origin "+pull/$PR/head:refs/revisao-local/pr-$PR"
if [ "$(git rev-parse "refs/revisao-local/pr-$PR")" != "$HEAD" ]; then
  echo "O PR mudou enquanto a revisão começava: rode de novo." >&2
  exit 1
fi
git cat-file -e "$BASE^{commit}" 2>/dev/null || buscar fetch -q --no-write-fetch-head origin "$BASE"

# Pasta nova e vazia, fora do repositório, com o código do PR inteiro (como o checkout da
# CI, sem o .git e sem o export-ignore do .gitattributes), os documentos e a mudança.
# O revisor fica preso a ela. .revisao/, .documentos-bovino/ e .claude/ nunca vêm do PR:
# ele poderia trazer um resultado pronto ou configurações para o revisor (a mudança em
# .claude/ continua no diff). Links simbólicos viram arquivos de texto.
PASTA="$(mktemp -d "${TMPDIR:-/tmp}/revisao-local-$PR-XXXXXX")"
TRABALHO="$(mktemp -d "${TMPDIR:-/tmp}/revisao-local-$PR-trabalho-XXXXXX")"
INDICE="$TRABALHO/indice"
GIT_INDEX_FILE="$INDICE" git read-tree "$HEAD"
GIT_INDEX_FILE="$INDICE" git rm -r -q --cached --ignore-unmatch -- .revisao .documentos-bovino .claude
GIT_INDEX_FILE="$INDICE" git -c core.symlinks=false -c core.autocrlf=false \
  checkout-index -a -f --prefix="$PASTA/"
rm -f "$INDICE"
mkdir "$PASTA/.revisao"
mkdir -p "$PASTA/.documentos-bovino/auditoria-modulos/laboratorio"
for DOC in INVARIANTES-BOVINO-NOVO.md PRINCIPIOS-BOVINO-NOVO.md; do
  git -C "$DOCS_REPO" show "$MAIN_DOCS:auditoria-modulos/laboratorio/$DOC" \
    > "$PASTA/.documentos-bovino/auditoria-modulos/laboratorio/$DOC"
done
git diff "$BASE...$HEAD" > "$PASTA/.revisao/diff.patch"
git diff --name-only "$BASE...$HEAD" > "$PASTA/.revisao/arquivos.txt"
# As instruções vêm da base: um PR não afrouxa a própria revisão.
if git cat-file -e "$BASE:.github/revisao/instrucoes.md" 2>/dev/null; then
  git show "$BASE:.github/revisao/instrucoes.md" > "$PASTA/.revisao/instrucoes.md"
else
  echo "A base não tem .github/revisao/instrucoes.md: a revisão local não roda." >&2
  exit 1
fi
HASH_INSTRUCOES="$(sha256sum "$PASTA/.revisao/instrucoes.md" | cut -c1-12)"
wc -l "$PASTA/.revisao/diff.patch" "$PASTA/.revisao/arquivos.txt"

# Cada tentativa fica no PR antes de o revisor rodar: se o script parar depois daqui, o PR
# mostra a revisão começada e sem resultado, e o aviso também segura outra revisão do mesmo
# commit (MÉDIO da revisão do 682f492). Sem o aviso no PR, o revisor não roda.
printf 'Revisão local (R4, plano B) começou para o commit `%s`. O resultado vem em outro comentário; sem ele, esta tentativa foi interrompida.\n\n<!-- revisao-local-inicio commit=%s -->\n' \
  "${HEAD:0:7}" "$HEAD" > "$TRABALHO/inicio.md"
gh pr comment "$PR" --body-file "$TRABALHO/inicio.md"
echo "INICIADA $(date -u +%Y-%m-%dT%H:%M:%SZ) PR $PR pasta $PASTA" >> "$ANOTACAO"
INICIO="$(date +%s)"
(
  cd "$PASTA"
  # Processo novo, sem as variáveis da sessão que o chamou (CLAUDECODE, o canal de
  # mensagens etc.) e sem chave de API: entra pela assinatura. O --tools deixa só Read, Grep
  # e Glob; o --allowedTools só dispensa a pergunta (achado GRAVE da revisão do 595675d).
  for VAR in $(env | grep -o '^CLAUDE[A-Z_]*' || true); do unset "$VAR"; done
  for VAR in $(env | grep -o '^ANTHROPIC[A-Z_]*' || true); do unset "$VAR"; done
  # As instruções vão pelo stdin, nunca como argumento. No Windows, o npx repassa o comando
  # pelo cmd.exe, que corta a linha na primeira quebra: com as instruções no argumento, as
  # opções que vêm depois (as travas e o --output-format) se perdiam, e o revisor rodava com
  # a configuração da máquina (revisões do 595675d e do 4c1361b). Nenhum argumento abaixo
  # pode ter quebra de linha.
  TRAVAS=(--restricted --safe-mode --strict-mcp-config --model "$MODELO"
    --tools "Read,Grep,Glob" --allowedTools "Read,Grep,Glob")
  # A conferência, antes de o revisor receber o PR: uma pergunta curta com as mesmas opções,
  # e a lista de ferramentas e servidores MCP que ele recebeu (a mensagem de início do
  # stream-json). Com algo além de Read, Grep e Glob, com algum servidor MCP, com um modo de
  # permissão que não seja o "default" ou com plugin que não seja de fábrica, o revisor não
  # recebe o PR, e a revisão fica como FALHA.
  printf 'Responda só com a palavra ok.\n' | "${CLAUDE_FIXO[@]}" -p "${TRAVAS[@]}" \
    --output-format stream-json --verbose --max-turns 1 \
    > .revisao/conferencia.jsonl 2> .revisao/erro.txt || true
  if (cd "$TRABALHO" && python -I -B - "$PASTA/.revisao/conferencia.jsonl") >> .revisao/erro.txt 2>&1 <<'PY'
import io, json, sys

ok = False
for linha in io.open(sys.argv[1], encoding="utf-8"):
    try:
        e = json.loads(linha)
    except ValueError:
        continue
    if e.get("type") == "system" and e.get("subtype") == "init":
        ferramentas = sorted(e.get("tools") or [])
        mcp = [m.get("name") for m in e.get("mcp_servers") or []]
        print("Conferência das travas: ferramentas %s; servidores MCP %s."
              % (", ".join(ferramentas), ", ".join(mcp) or "nenhum"))
        modo = e.get("permissionMode")
        plugins = [p.get("name") for p in e.get("plugins") or [] if p.get("path") != "builtin"]
        print("Modo de permissão %s; plugins de fora: %s." % (modo, ", ".join(plugins) or "nenhum"))
        ok = ferramentas == ["Glob", "Grep", "Read"] and not mcp and modo == "default" and not plugins
        break
sys.exit(0 if ok else 1)
PY
  then
    "${CLAUDE_FIXO[@]}" -p "${TRAVAS[@]}" --output-format json --max-turns 40 \
      < .revisao/instrucoes.md > .revisao/saida.json 2>> .revisao/erro.txt || echo "O CLI saiu com erro (código $?)." >> .revisao/erro.txt
  else
    echo "As travas não valeram na conferência: o revisor não recebeu o PR." >> .revisao/erro.txt
  fi
)
MINUTOS=$(( ($(date +%s) - INICIO + 59) / 60 ))

# Mesma montagem do comentário e do veredito da CI. O Python roda fora da pasta do PR e
# isolado (-I): um arquivo do PR com nome de módulo (json.py, re.py) não entra.
(
  cd "$TRABALHO"
  MODELO="$MODELO" HEAD="$HEAD" MINUTOS="$MINUTOS" ORIGEM_SCRIPT="$ORIGEM_SCRIPT" \
  HASH_SCRIPT="$HASH_SCRIPT" HASH_INSTRUCOES="$HASH_INSTRUCOES" VERSAO_CLAUDE="$VERSAO_CLAUDE" \
  MOTIVO_PLANO_B="$MOTIVO_PLANO_B" \
    python -I -B - "$PASTA/.revisao" <<'PY'
import io, json, os, re, sys

pasta = sys.argv[1]
modelo = os.environ["MODELO"]
try:
    with io.open(os.path.join(pasta, "saida.json"), encoding="utf-8") as f:
        d = json.load(f)
except Exception:
    d = None

turnos = "?"
texto = ""
falhou = True
respondeu = modelo
if isinstance(d, dict):
    turnos = d.get("num_turns", "?")
    texto = (d.get("result") or "").strip()
    falhou = bool(d.get("is_error")) or not texto
    usados = d.get("modelUsage")
    if isinstance(usados, dict) and usados:
        respondeu = ", ".join(sorted(usados))

veredito = "FALHA"
if falhou:
    corpo = "A revisão local falhou (o revisor não devolveu resultado). Veja erro.txt na pasta da revisão."
else:
    corpo = texto
    linhas = [l.strip().strip("*`_ ") for l in texto.splitlines() if l.strip()]
    ultima = linhas[-1] if linhas else ""
    veredito = "AUSENTE"
    if ultima == "VEREDITO: SEM ACHADO GRAVE":
        veredito = "SEM ACHADO GRAVE"
    elif ultima == "VEREDITO: ACHADO GRAVE":
        veredito = "ACHADO GRAVE"
    if veredito == "AUSENTE":
        corpo += "\n\n**A revisão não terminou com a linha de veredito; tratada como achado grave.**"

padrao = re.compile(
    r"eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}"
    r"|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|sk-ant-[A-Za-z0-9_-]{20,}"
    r"|(?i:authorization:\s*(?:basic|bearer)\s+)[A-Za-z0-9+/=_.-]{16,}"
)
# Um "<!--" na resposta esconderia na página o rodapé e a marca que vêm depois.
corpo = corpo.replace("<!--", "&lt;!--")
if padrao.search(corpo):
    corpo = padrao.sub("[token removido]", corpo)
    corpo += "\n\n**A resposta do revisor trazia algo com cara de token, que foi removido; tratada como achado grave.**"
    veredito = "TOKEN NA RESPOSTA"

rodape = (
    "Revisão local (R4, plano B: %s) · commit %s · veredito %s · modelo %s · %s turnos · "
    "%s min · pela assinatura do Claude Code %s · script %s, %s · instruções %s (da base)"
    % (os.environ["MOTIVO_PLANO_B"], os.environ["HEAD"][:7], veredito, respondeu, turnos, os.environ["MINUTOS"],
       os.environ["VERSAO_CLAUDE"], os.environ["HASH_SCRIPT"], os.environ["ORIGEM_SCRIPT"],
       os.environ["HASH_INSTRUCOES"])
)
marca = "<!-- revisao-local commit=%s veredito=%s -->" % (os.environ["HEAD"], re.sub(r"[^A-Z]+", "_", veredito))
with io.open(os.path.join(pasta, "comentario.md"), "w", encoding="utf-8", newline="") as f:
    f.write(corpo + "\n\n---\n" + rodape + "\n" + marca + "\n")
with io.open(os.path.join(pasta, "veredito.txt"), "w", encoding="utf-8", newline="") as f:
    f.write(veredito + "\n")
PY
)

V="$(cat "$PASTA/.revisao/veredito.txt" 2>/dev/null || echo FALHA)"

# Toda revisão vai ao PR, qualquer que seja o resultado, antes de o veredito aparecer na
# tela. Se o PR mudou durante a revisão, o comentário vai assim mesmo (ele diz o commit
# revisado), e o script avisa.
PUBLICADO=""
for TENTATIVA in 1 2 3 4 5; do
  if gh pr comment "$PR" --body-file "$PASTA/.revisao/comentario.md"; then
    PUBLICADO=sim
    break
  fi
  sleep 10
done
if [ -z "$PUBLICADO" ]; then
  echo "NAO_PUBLICADA $(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$ANOTACAO"
  echo "O comentário não foi ao PR. Publique este arquivo, sem mudar nada, e não rode de novo:" >&2
  echo "  gh pr comment $PR --body-file $PASTA/.revisao/comentario.md" >&2
  exit 1
fi
echo "$(printf '%s' "$V" | tr ' ' '_') $(date -u +%Y-%m-%dT%H:%M:%SZ)" >> "$ANOTACAO"
echo "Pasta da revisão: $PASTA"
echo "Comentário: $PASTA/.revisao/comentario.md"
echo "Veredito: $V"
AGORA="$(gh pr view "$PR" --json headRefOid --jq .headRefOid)"
if [ "$AGORA" != "$HEAD" ]; then
  echo "O PR recebeu commit novo durante a revisão ($AGORA): esta revisão vale só para $HEAD." >&2
  exit 1
fi

[ "$V" = "SEM ACHADO GRAVE" ]
