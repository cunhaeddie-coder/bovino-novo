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
#   - o revisor é um processo novo, sem as variáveis desta sessão: não vê a conversa
#     de quem escreveu o código.
# O comentário é posto pela conta de quem roda (na CI, pelo robô do GitHub). Por isso:
#   - o script só roda se for igual ao da main da API (menos no PR que o cria);
#   - o rodapé traz o hash do script e das instruções, e o modelo que respondeu.
#
# Uso, de dentro de uma cópia da API (a pasta principal ou um worktree), com a pasta do
# repositório revisado e o número do PR:
#   bash .github/revisao/revisao-local.sh <pasta do repositório> <número do PR> [--comentar]
# Exemplos, da pasta laragon/www/bovino-novo:
#   bash .github/revisao/revisao-local.sh . 125 --comentar
#   bash .github/revisao/revisao-local.sh ../bovino-novo-web 62 --comentar
# O repositório bovino (os documentos) fica ao lado: <pasta do repositório>/../bovino.
# Mais de uma revisão pode rodar ao mesmo tempo, inclusive no mesmo repositório.
#
# Sai com 0 só com "VEREDITO: SEM ACHADO GRAVE". --comentar põe o resultado no PR como
# comentário novo. O comentário é lido inteiro antes do merge (R1), não só o veredito.
set -euo pipefail

MODELO=claude-opus-5-5

if [ $# -lt 2 ]; then
  echo "Uso: bash revisao-local.sh <pasta do repositório> <número do PR> [--comentar]" >&2
  exit 2
fi
REPO="$(cd "$1" && pwd)"
PR="$2"
COMENTAR="${3:-}"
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
buscar -C "$API" fetch -q --no-write-fetch-head origin main
if git -C "$API" cat-file -e "origin/main:.github/revisao/revisao-local.sh" 2>/dev/null; then
  if ! git -C "$API" show "origin/main:.github/revisao/revisao-local.sh" | cmp -s - "$ESTE_SCRIPT"; then
    echo "Este script não é o da main da API: rode a versão da main (git pull na pasta da API)." >&2
    exit 1
  fi
  ORIGEM_SCRIPT="o da main"
else
  ORIGEM_SCRIPT="do próprio PR (a main ainda não o tem)"
fi
HASH_SCRIPT="$(sha256sum "$ESTE_SCRIPT" | cut -c1-12)"

cd "$REPO"
buscar -C "$DOCS_REPO" fetch -q --no-write-fetch-head origin

INFO="$(gh pr view "$PR" --json headRefOid,baseRefOid,isCrossRepository,state,headRefName \
  --jq '[.headRefOid, .baseRefOid, (.isCrossRepository|tostring), .state, .headRefName] | join(" ")')"
read -r HEAD BASE FORK ESTADO RAMO <<< "$INFO"
if [ "$FORK" = "true" ]; then
  echo "O PR $PR vem de fork: a revisão local não o revisa." >&2
  exit 1
fi
echo "PR $PR ($RAMO, $ESTADO): revisando $HEAD contra a base $BASE."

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
  git -C "$DOCS_REPO" show "origin/main:auditoria-modulos/laboratorio/$DOC" \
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

INICIO="$(date +%s)"
(
  cd "$PASTA"
  # Processo novo, sem as variáveis da sessão que o chamou (CLAUDECODE, o canal de
  # mensagens etc.) e sem chave de API: entra pela assinatura.
  for VAR in $(env | grep -o '^CLAUDE[A-Z_]*' || true); do unset "$VAR"; done
  unset ANTHROPIC_API_KEY ANTHROPIC_AUTH_TOKEN ANTHROPIC_MODEL
  claude -p "$(cat .revisao/instrucoes.md)" \
    --restricted --safe-mode --strict-mcp-config \
    --model "$MODELO" \
    --output-format json \
    --max-turns 40 \
    --allowedTools "Read,Grep,Glob" \
    > .revisao/saida.json 2> .revisao/erro.txt || echo "O CLI saiu com erro (código $?)." >> .revisao/erro.txt
)
MINUTOS=$(( ($(date +%s) - INICIO + 59) / 60 ))

# Mesma montagem do comentário e do veredito da CI. O Python roda fora da pasta do PR e
# isolado (-I): um arquivo do PR com nome de módulo (json.py, re.py) não entra.
(
  cd "$TRABALHO"
  MODELO="$MODELO" HEAD="$HEAD" MINUTOS="$MINUTOS" ORIGEM_SCRIPT="$ORIGEM_SCRIPT" \
  HASH_SCRIPT="$HASH_SCRIPT" HASH_INSTRUCOES="$HASH_INSTRUCOES" \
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
if padrao.search(corpo):
    corpo = padrao.sub("[token removido]", corpo)
    corpo += "\n\n**A resposta do revisor trazia algo com cara de token, que foi removido; tratada como achado grave.**"
    veredito = "TOKEN NA RESPOSTA"

rodape = (
    "Revisão local (R4, plano B: sem crédito da API) · commit %s · modelo %s · %s turnos · %s min · "
    "pela assinatura do Claude Code · script %s, %s · instruções %s (da base)"
    % (os.environ["HEAD"][:7], respondeu, turnos, os.environ["MINUTOS"],
       os.environ["HASH_SCRIPT"], os.environ["ORIGEM_SCRIPT"], os.environ["HASH_INSTRUCOES"])
)
with io.open(os.path.join(pasta, "comentario.md"), "w", encoding="utf-8", newline="") as f:
    f.write(corpo + "\n\n---\n" + rodape + "\n")
with io.open(os.path.join(pasta, "veredito.txt"), "w", encoding="utf-8", newline="") as f:
    f.write(veredito + "\n")
PY
)

V="$(cat "$PASTA/.revisao/veredito.txt" 2>/dev/null || echo FALHA)"
echo "Pasta da revisão: $PASTA"
echo "Comentário: $PASTA/.revisao/comentario.md"
echo "Veredito: $V"

if [ "$COMENTAR" = "--comentar" ] && [ "$V" != "FALHA" ]; then
  # O PR pode ter mudado durante a revisão: o comentário só vale para o commit revisado.
  AGORA="$(gh pr view "$PR" --json headRefOid --jq .headRefOid)"
  if [ "$AGORA" != "$HEAD" ]; then
    echo "O PR recebeu commit novo durante a revisão ($AGORA): o comentário não foi posto." >&2
    exit 1
  fi
  gh pr comment "$PR" --body-file "$PASTA/.revisao/comentario.md"
fi

[ "$V" = "SEM ACHADO GRAVE" ]
