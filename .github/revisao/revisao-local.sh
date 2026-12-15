#!/usr/bin/env bash
# Revisão R4 local: o plano B da R4 (produtor, 15/12/2026).
#
# A revisão da CI (.github/workflows/revisao.yml) entra na API da Anthropic com o crédito
# mensal do plano. Quando o crédito acaba, ela para no 1º turno, com US$ 0,00. Aí esta mesma
# revisão roda no computador, pela assinatura do Claude Code, até o crédito voltar.
# É a mesma revisão da CI:
#   - as instruções vêm da base do PR (.github/revisao/instrucoes.md da main);
#   - o mesmo modelo;
#   - as mesmas travas: só leitura (Read, Grep, Glob), --restricted, --safe-mode, sem MCP.
#   - o revisor é um processo novo, sem as variáveis desta sessão: não vê a conversa
#     de quem escreveu o código.
#
# Uso, de qualquer pasta, com o repositório principal (não o worktree) e o número do PR:
#   bash revisao-local.sh <pasta do repositório> <número do PR> [--comentar]
# Exemplos:
#   bash .github/revisao/revisao-local.sh ../bovino-novo 125 --comentar
#   bash .github/revisao/revisao-local.sh ../bovino-novo-web 62 --comentar
# Os documentos de domínio vêm da origin/main do repositório bovino, como na CI. Ele fica,
# por padrão, ao lado do repositório (<pasta>/../bovino); DOCS_REPO troca a pasta.
#
# Sai com 0 só com "VEREDITO: SEM ACHADO GRAVE". --comentar põe o resultado no PR como
# comentário novo. O comentário é lido inteiro antes do merge (R1), não só o veredito.
set -euo pipefail

if [ $# -lt 2 ]; then
  echo "Uso: bash revisao-local.sh <pasta do repositório> <número do PR> [--comentar]" >&2
  exit 2
fi
REPO="$(cd "$1" && pwd)"
PR="$2"
COMENTAR="${3:-}"
MODELO="${MODELO:-claude-opus-5-5}"
DOCS_REPO="${DOCS_REPO:-$REPO/../bovino}"

cd "$REPO"
git fetch -q origin
DOCS_REPO="$(cd "$DOCS_REPO" && pwd)"
git -C "$DOCS_REPO" fetch -q origin

INFO="$(gh pr view "$PR" --json headRefOid,baseRefOid,isCrossRepository,state,headRefName \
  --jq '[.headRefOid, .baseRefOid, (.isCrossRepository|tostring), .state, .headRefName] | join(" ")')"
read -r HEAD BASE FORK ESTADO RAMO <<< "$INFO"
if [ "$FORK" = "true" ]; then
  echo "O PR $PR vem de fork: a revisão local não o revisa." >&2
  exit 1
fi
echo "PR $PR ($RAMO, $ESTADO): revisando $HEAD contra a base $BASE."

git fetch -q origin "pull/$PR/head"
if [ "$(git rev-parse FETCH_HEAD)" != "$HEAD" ]; then
  echo "O PR mudou enquanto a revisão começava: rode de novo." >&2
  exit 1
fi
git cat-file -e "$BASE^{commit}" 2>/dev/null || git fetch -q origin "$BASE"

# Pasta nova e vazia, fora do repositório: só o código do PR (sem .git), os documentos
# e a mudança. O revisor fica preso a ela.
PASTA="$(mktemp -d "${TMPDIR:-/tmp}/revisao-local-$PR-XXXXXX")"
# .revisao/ e .documentos-bovino/ nunca vêm do PR: ele poderia trazer um resultado pronto.
git archive "$HEAD" | tar -x -C "$PASTA" --exclude=.revisao --exclude=.documentos-bovino
if [ -e "$PASTA/.revisao" ] || [ -e "$PASTA/.documentos-bovino" ]; then
  echo "A pasta da revisão não começou vazia: a revisão local não roda." >&2
  exit 1
fi
mkdir -p "$PASTA/.revisao" "$PASTA/.documentos-bovino/auditoria-modulos/laboratorio"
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
wc -l "$PASTA/.revisao/diff.patch" "$PASTA/.revisao/arquivos.txt"

INICIO="$(date +%s)"
(
  cd "$PASTA"
  # Processo novo, sem as variáveis da sessão que o chamou (CLAUDECODE, o canal de
  # mensagens etc.) e sem chave de API: entra pela assinatura.
  for VAR in $(env | grep -o '^CLAUDE[A-Z_]*' || true); do unset "$VAR"; done
  unset ANTHROPIC_API_KEY ANTHROPIC_AUTH_TOKEN
  claude -p "$(cat .revisao/instrucoes.md)" \
    --restricted --safe-mode --strict-mcp-config \
    --model "$MODELO" \
    --output-format json \
    --max-turns 40 \
    --allowedTools "Read,Grep,Glob" \
    > .revisao/saida.json 2> .revisao/erro.txt || echo "O CLI saiu com erro (código $?)." >> .revisao/erro.txt
)
MINUTOS=$(( ($(date +%s) - INICIO + 59) / 60 ))

# Mesma montagem do comentário e do veredito da CI.
(
  cd "$PASTA"
  MODELO="$MODELO" HEAD="$HEAD" MINUTOS="$MINUTOS" python -B - <<'PY'
import io, json, os, re

modelo = os.environ["MODELO"]
try:
    with io.open(".revisao/saida.json", encoding="utf-8") as f:
        d = json.load(f)
except Exception:
    d = None

turnos = "?"
texto = ""
falhou = True
if isinstance(d, dict):
    turnos = d.get("num_turns", "?")
    texto = (d.get("result") or "").strip()
    falhou = bool(d.get("is_error")) or not texto

veredito = "FALHA"
if falhou:
    corpo = "A revisão local falhou (o revisor não devolveu resultado). Veja .revisao/erro.txt na pasta da revisão."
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

rodape = ("Revisão local (R4, plano B: sem crédito da API) · commit %s · modelo %s · %s turnos · "
          "%s min · pela assinatura do Claude Code" % (os.environ["HEAD"][:7], modelo, turnos, os.environ["MINUTOS"]))
with io.open(".revisao/comentario.md", "w", encoding="utf-8", newline="") as f:
    f.write(corpo + "\n\n---\n" + rodape + "\n")
with io.open(".revisao/veredito.txt", "w", encoding="utf-8", newline="") as f:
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
