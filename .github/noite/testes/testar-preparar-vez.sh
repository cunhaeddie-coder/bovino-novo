#!/bin/bash
# Testa .github/noite/preparar-vez.sh com repositórios de mentira (locais) e npm, npx, composer e gh falsos.
# Sem rede, sem GitHub, sem instalar nada. Uso: bash .github/noite/testes/testar-preparar-vez.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../preparar-vez.sh"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "$TMP_RAIZ"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; fi; }

export GIT_CONFIG_GLOBAL="$TMP_RAIZ/gitconfig" GIT_CONFIG_SYSTEM=/dev/null GIT_TERMINAL_PROMPT=0
git config --global user.name Teste; git config --global user.email teste@localhost
git config --global init.defaultBranch main; git config --global protocol.file.allow always

WWW="$TMP_RAIZ/www"; BIN="$TMP_RAIZ/bin"; LOGF="$TMP_RAIZ/chamadas.log"
mkdir -p "$WWW" "$BIN"; : > "$LOGF"

# Comandos falsos: anotam a chamada e deixam o que o script confere (node_modules, vendor).
for c in npm npx; do
  printf '#!/bin/bash\necho "%s $*" >> "%s"\n[ "%s" = npm ] && mkdir -p node_modules\nexit 0\n' "$c" "$LOGF" "$c" > "$BIN/$c"
done
printf '#!/bin/bash\necho "composer $*" >> "%s"\nmkdir -p vendor\n' "$LOGF" > "$BIN/composer"
printf '#!/bin/bash\n[ "$1 $2" = "pr view" ] && { cat "%s/ramo-pr-$3"; exit 0; }\nexit 9\n' "$TMP_RAIZ" > "$BIN/gh"
chmod +x "$BIN"/*

# Repositórios: um "GitHub" (bare) e a pasta principal (clone) do site e da API.
fazer() { # $1 nome
  git init -q --bare "$TMP_RAIZ/origem-$1.git"
  git clone -q "$TMP_RAIZ/origem-$1.git" "$WWW/$2" 2> /dev/null
}
fazer site bovino-novo-web; fazer api bovino-novo
S="$WWW/bovino-novo-web"; A="$WWW/bovino-novo"
(cd "$S" && echo '{}' > package-lock.json && printf 'um\ndois\n' > a.txt && git add -A && git commit -qm base && git push -q origin main)
(cd "$A" && echo '{}' > composer.lock && echo x > app.txt && git add -A && git commit -qm base && git push -q origin main)

# PR 7 do site: arquivo novo. PR 8: mexe em a.txt, e a main muda a mesma linha depois (conflito).
(cd "$S" && git switch -q -c fix/x && echo novo > b.txt && git add -A && git commit -qm pr7 && git push -q origin fix/x:refs/pull/7/head \
  && git switch -q main && git switch -q -c fix/conflito && printf 'um\nPR\n' > a.txt && git commit -qam pr8 && git push -q origin fix/conflito:refs/pull/8/head \
  && git switch -q main && printf 'um\nMAIN\n' > a.txt && git commit -qam main2 && git push -q origin main)
echo fix/x > "$TMP_RAIZ/ramo-pr-7"; echo fix/conflito > "$TMP_RAIZ/ramo-pr-8"
PR7=$(git -C "$S" rev-parse fix/x)

rodar() { # $@ argumentos do script
  SAIDA="$(PATH="$BIN:$PATH" NOITE_WWW="$WWW" URL_API="$TMP_RAIZ/origem-api.git" bash "$SCRIPT" "$@" 2> "$TMP_RAIZ/erro.txt")"; RC=$?
}
valor() { printf '%s\n' "$SAIDA" | grep "^$1=" | cut -d= -f2-; }
chamadas() { grep -c "^$1" "$LOGF"; }

echo "1. PR 7, sem branch da API: merge na main, API da main"
rodar 1 7 "$PR7"
confere "sai com 0" [ "$RC" = 0 ]
confere "a cópia do site é solta" bash -c "[ -z \"\$(git -C '$WWW/bovino-novo-web-wt/noite-1' symbolic-ref -q HEAD)\" ]"
confere "o merge trouxe o arquivo do PR e a main nova" bash -c "[ -f '$WWW/bovino-novo-web-wt/noite-1/b.txt' ] && grep -q MAIN '$WWW/bovino-novo-web-wt/noite-1/a.txt'"
confere "o commit do PR sai na chave" [ "$(valor SITE_COMMIT_PR)" = "$PR7" ]
confere "a árvore é a do merge" [ "$(valor SITE_ARVORE)" = "$(git -C "$WWW/bovino-novo-web-wt/noite-1" rev-parse 'HEAD^{tree}')" ]
confere "a API é a main" [ "$(valor API_REF)" = main ]
confere "npm ci rodou" [ "$(chamadas 'npm ci')" = 1 ]
confere "composer rodou" [ "$(chamadas 'composer install --no-dev')" = 1 ]

echo "2. de novo: o lock não mudou, não instala"
rodar 1 7
confere "sai com 0" [ "$RC" = 0 ]
confere "npm ci não rodou de novo" [ "$(chamadas 'npm ci')" = 1 ]
confere "composer não rodou de novo" [ "$(chamadas 'composer')" = 1 ]

echo "3. o lock mudou na main: instala de novo"
(cd "$S" && git switch -q main && echo '{"v":2}' > package-lock.json && git commit -qam lock && git push -q origin main)
rodar 1 7
confere "npm ci rodou de novo" [ "$(chamadas 'npm ci')" = 2 ]
confere "composer não" [ "$(chamadas 'composer')" = 1 ]

echo "4. conflito: aborta, sai com 3 e deixa a cópia limpa"
rodar 2 8
confere "sai com 3" [ "$RC" = 3 ]
confere "sem merge pela metade" bash -c "! git -C '$WWW/bovino-novo-web-wt/noite-2' rev-parse -q --verify MERGE_HEAD > /dev/null"
confere "cópia limpa" bash -c "[ -z \"\$(git -C '$WWW/bovino-novo-web-wt/noite-2' status --porcelain | grep -v noite-lock)\" ]"

echo "5. o branch da API de mesmo nome"
(cd "$A" && git switch -q -c fix/x && echo y > novo.txt && git add -A && git commit -qm br && git push -q origin fix/x)
rodar 1 7
confere "usa o branch" [ "$(valor API_REF)" = fix/x ]
confere "o commit é o do branch" [ "$(valor API_COMMIT)" = "$(git -C "$A" rev-parse fix/x)" ]
confere "o arquivo do branch está na cópia" [ -f "$WWW/bovino-novo-wt/noite-api-1/novo.txt" ]

echo "6. o storage/logs da API sai vazio"
mkdir -p "$WWW/bovino-novo-wt/noite-api-1/storage/logs"; echo x > "$WWW/bovino-novo-wt/noite-api-1/storage/logs/emails.log"
rodar 1 7
confere "sem emails.log" [ ! -e "$WWW/bovino-novo-wt/noite-api-1/storage/logs/emails.log" ]

echo "7. cópia com mudança: para, sem forçar"
echo sujeira >> "$WWW/bovino-novo-web-wt/noite-1/a.txt"
rodar 1 7
confere "sai com 5" [ "$RC" = 5 ]
confere "não mexeu na sujeira" grep -q sujeira "$WWW/bovino-novo-web-wt/noite-1/a.txt"
git -C "$WWW/bovino-novo-web-wt/noite-1" checkout -q -- a.txt
echo x > "$WWW/bovino-novo-web-wt/noite-1/.noite-lock.extra"; rm "$WWW/bovino-novo-web-wt/noite-1/.noite-lock.extra"
mkdir -p "$WWW/bovino-novo-web-wt/noite-1/test-results"; echo r > "$WWW/bovino-novo-web-wt/noite-1/test-results/x"
rodar 1 7
confere "test-results/ não conta como mudança" [ "$RC" = 0 ]

echo "8. o PR andou"
rodar 1 7 "$(printf '%040d' 1)"
confere "sai com 4" [ "$RC" = 4 ]

echo "9. alvo main"
rodar 2 main
confere "sai com 0" [ "$RC" = 0 ]
confere "o commit é o da main" [ "$(valor SITE_COMMIT_PR)" = "$(git -C "$S" rev-parse origin/main)" ]
confere "a API é a main" [ "$(valor API_REF)" = main ]

echo "10. uso errado"
rodar 3 7
confere "sai com 2" [ "$RC" = 2 ]

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
