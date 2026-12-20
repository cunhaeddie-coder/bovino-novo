#!/usr/bin/env bash
# Deixa prontas a pasta do site e a da API de uma "vez" da rodada da noite (CI menos vezes, DCIM7).
# Cada vez tem as suas duas pastas, porque o .next, o test-results/, o e2e/.auth/ e o build (com o
# endereço da API dentro) são da pasta, e os testes leem os links do storage/logs/emails.log da API dela.
#
# Uso: bash .github/noite/preparar-vez.sh <1|2> <PR>|main [commit esperado do PR]
#
# O que faz:
#   - as cópias são soltas (sem branch): laragon/www/bovino-novo-web-wt/noite-<vez> (site) e
#     laragon/www/bovino-novo-wt/noite-api-<vez> (API). Na primeira vez, nascem de `git worktree add --detach`;
#     nas outras, só `git fetch` e `git switch --detach`. Uma cópia com mudança faz o script parar (código 5),
#     sem forçar nada. Não contam como mudança: test-results/, playwright-report/, .next/, e2e/.auth/,
#     storage/logs/ e .noite-lock.
#   - site: origin/main, e por cima o merge do commit do PR (`merge --no-ff`), como o refs/pull/N/merge da CI.
#     Com conflito: `merge --abort` e código 3. Se o PR andou e o commit não é o esperado: código 4.
#   - API: o branch de mesmo nome do branch do PR do site, por `git ls-remote`; senão, a main (o B0 da CI).
#     O storage/logs/ é esvaziado.
#   - dependências: `npm ci` (e o Chromium do Playwright) só quando o hash do package-lock.json mudou desde a
#     última vez daquela pasta; `composer install --no-dev` do mesmo jeito, pelo composer.lock. O hash fica no
#     .noite-lock da pasta.
#
# Saída (stdout), uma chave por linha, para a rodada ler:
#   SITE_PASTA=… SITE_COMMIT_PR=… SITE_ARVORE=… API_PASTA=… API_REF=… API_COMMIT=… API_ARVORE=…
# (SITE_COMMIT_PR é o próprio commit da main quando o alvo é a main.) O resto vai para a saída de erro.
#
# Variáveis (prova): NOITE_WWW (a pasta laragon/www), REPO_SITE e REPO_API (nome no GitHub), URL_API (do ls-remote).
# Códigos: 0 ok; 1 erro; 2 uso errado; 3 conflito do merge; 4 o PR andou; 5 cópia com mudança.
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WWW="${NOITE_WWW:-$(cd "$AQUI/../../../.." && pwd)}"
REPO_SITE="${REPO_SITE:-cunhaeddie-coder/bovino-novo-web}"
REPO_API="${REPO_API:-cunhaeddie-coder/bovino-novo}"
URL_API="${URL_API:-https://github.com/$REPO_API.git}"
SITE_PRINCIPAL="$WWW/bovino-novo-web"
API_PRINCIPAL="$WWW/bovino-novo"

[ $# -ge 2 ] && [ $# -le 3 ] || { echo "Uso: bash preparar-vez.sh <1|2> <PR>|main [commit esperado]" >&2; exit 2; }
VEZ="$1"; ALVO="$2"; ESPERADO="${3:-}"
case "$VEZ" in 1|2) ;; *) echo "A vez é 1 ou 2." >&2; exit 2 ;; esac
case "$ALVO" in main) ;; ''|*[!0-9]*) echo "O alvo é o número do PR ou main." >&2; exit 2 ;; esac

SITE="$WWW/bovino-novo-web-wt/noite-$VEZ"
API="$WWW/bovino-novo-wt/noite-api-$VEZ"

log() { echo "preparar-vez: $*" >&2; }
fim() { log "$2"; exit "$1"; }
g() { git -c core.longpaths=true "$@"; }

# A cópia solta: nasce na primeira vez; depois, só confere que está limpa.
copia() { # $1 repositório principal, $2 pasta da cópia
  if [ ! -e "$2/.git" ]; then
    mkdir -p "$(dirname "$2")"
    g -C "$1" fetch -q origin main || fim 1 "não consegui buscar a main de $1"
    g -C "$1" worktree add --detach "$2" origin/main > /dev/null 2>&1 || fim 1 "não consegui criar a cópia $2"
    log "cópia nova: $2"
  fi
  # Um merge que ficou pela metade (a rodada interrompida) se desfaz; é a rodada que o fez.
  if g -C "$2" rev-parse -q --verify MERGE_HEAD > /dev/null 2>&1; then
    g -C "$2" merge --abort > /dev/null 2>&1 || true
  fi
  local sujo
  sujo="$(g -C "$2" status --porcelain --untracked-files=all | grep -Ev '^.. "?(test-results/|playwright-report/|\.next/|e2e/\.auth/|storage/logs/|\.noite-lock)' || true)"
  if [ -n "$sujo" ]; then
    echo "$sujo" | head -5 >&2
    fim 5 "a cópia $2 tem mudança; não força nada."
  fi
}

# Lê "<chave> <hash>" do .noite-lock e instala só se o hash mudou.
hash_de() { sha256sum "$1" | cut -c1-16; }
lock_valor() { grep -E "^$2=" "$1/.noite-lock" 2> /dev/null | tail -1 | cut -d= -f2; }
lock_grava() { # $1 pasta, $2 chave, $3 valor
  local f="$1/.noite-lock" tmp
  tmp="$(grep -Ev "^$2=" "$f" 2> /dev/null || true)"
  { [ -n "$tmp" ] && printf '%s\n' "$tmp"; printf '%s=%s\n' "$2" "$3"; } > "$f"
}

# ---- as cópias ------------------------------------------------------------------------------------
[ -d "$SITE_PRINCIPAL/.git" ] || [ -f "$SITE_PRINCIPAL/.git" ] || fim 1 "não achei o site em $SITE_PRINCIPAL"
[ -d "$API_PRINCIPAL/.git" ] || [ -f "$API_PRINCIPAL/.git" ] || fim 1 "não achei a API em $API_PRINCIPAL"
copia "$SITE_PRINCIPAL" "$SITE"
copia "$API_PRINCIPAL" "$API"

# ---- o site: a main, mais o merge do commit do PR ------------------------------------------------
g -C "$SITE" fetch -q origin main || fim 1 "não consegui buscar a main do site"
g -C "$SITE" switch -q --detach origin/main || fim 1 "não consegui ir para a origin/main do site"
RAMO_SITE=main
if [ "$ALVO" = "main" ]; then
  COMMIT_PR="$(g -C "$SITE" rev-parse HEAD)"
else
  g -C "$SITE" fetch -q origin "pull/$ALVO/head" || fim 1 "não consegui buscar o PR $ALVO do site"
  COMMIT_PR="$(g -C "$SITE" rev-parse FETCH_HEAD)"
  if [ -n "$ESPERADO" ] && [ "$ESPERADO" != "$COMMIT_PR" ]; then
    fim 4 "o PR $ALVO andou: era $ESPERADO e agora é $COMMIT_PR."
  fi
  RAMO_SITE="$(gh pr view "$ALVO" -R "$REPO_SITE" --json headRefName --jq .headRefName)" || fim 1 "não li o branch do PR $ALVO"
  [ -n "$RAMO_SITE" ] || fim 1 "o PR $ALVO veio sem nome de branch"
  if ! g -C "$SITE" -c user.name="Rodada da noite" -c user.email=noite@localhost merge -q --no-ff --no-edit "$COMMIT_PR" > /dev/null 2>&1; then
    g -C "$SITE" merge --abort > /dev/null 2>&1 || true
    fim 3 "o merge do PR $ALVO com a main do site dá conflito."
  fi
fi
SITE_ARVORE="$(g -C "$SITE" rev-parse 'HEAD^{tree}')"

# ---- a API: o branch de mesmo nome (B0), senão a main -----------------------------------------------
REF_API=main
if [ "$ALVO" != "main" ]; then
  codigo=0
  git ls-remote --exit-code --heads "$URL_API" "refs/heads/$RAMO_SITE" > /dev/null || codigo=$?
  if [ "$codigo" -eq 0 ]; then REF_API="$RAMO_SITE"
  elif [ "$codigo" -ne 2 ]; then fim 1 "erro ao consultar a API (git ls-remote saiu com $codigo)"
  fi
fi
g -C "$API" fetch -q origin "$REF_API" || fim 1 "não consegui buscar $REF_API da API"
g -C "$API" switch -q --detach FETCH_HEAD || fim 1 "não consegui ir para $REF_API na cópia da API"
API_COMMIT="$(g -C "$API" rev-parse HEAD)"
API_ARVORE="$(g -C "$API" rev-parse 'HEAD^{tree}')"
mkdir -p "$API/storage/logs"
find "$API/storage/logs" -type f -name '*.log' -delete

# ---- as dependências, só quando o lock mudou -------------------------------------------------------
h_npm="$(hash_de "$SITE/package-lock.json")"
if [ "$(lock_valor "$SITE" npm)" != "$h_npm" ] || [ ! -d "$SITE/node_modules" ]; then
  log "npm ci no site ($SITE)"
  (cd "$SITE" && npm ci --no-audit --no-fund && npx playwright install chromium) >&2 || fim 1 "o npm ci do site falhou"
  lock_grava "$SITE" npm "$h_npm"
fi
h_comp="$(hash_de "$API/composer.lock")"
if [ "$(lock_valor "$API" composer)" != "$h_comp" ] || [ ! -d "$API/vendor" ]; then
  log "composer install na API ($API)"
  (cd "$API" && composer install --no-dev --prefer-dist --no-interaction --no-progress) >&2 || fim 1 "o composer install da API falhou"
  lock_grava "$API" composer "$h_comp"
fi

cat <<SAIDA
SITE_PASTA=$SITE
SITE_COMMIT_PR=$COMMIT_PR
SITE_ARVORE=$SITE_ARVORE
API_PASTA=$API
API_REF=$REF_API
API_COMMIT=$API_COMMIT
API_ARVORE=$API_ARVORE
SAIDA
