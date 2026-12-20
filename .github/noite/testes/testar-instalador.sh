#!/bin/bash
# Testa a ação que o instalar-tarefa-noite.ps1 grava na tarefa do Windows. Não precisa do Windows: lê o script.
# No conhost --headless da tarefa, a entrada (0) e a saída de erro (2) do bash não valem: um "comando >&2" nem roda
# e o sha256sum sai vazio. A primeira noite (20/12/2026) parou em "O MySQL da noite não subiu" por isso.
# Uso: bash .github/noite/testes/testar-instalador.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PS1="$AQUI/../instalar-tarefa-noite.ps1"
FALHAS=0

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }

LINHA="$(grep -E '^\$argumento[[:space:]]*=' "$PS1" || true)"
tem() { case "$LINHA" in *"$1"*) return 0 ;; *) return 1 ;; esac; }

echo "a ação da tarefa"
if [ -n "$LINHA" ]; then ok "acha a linha do \$argumento"; else erro "acha a linha do \$argumento"; fi
if tem "--headless"; then ok "abre pelo conhost --headless"; else erro "abre pelo conhost --headless"; fi
if tem "< /dev/null"; then ok "a entrada vem de /dev/null"; else erro "a entrada vem de /dev/null"; fi
if tem ">> ' + \$logs + '/tarefa-" && tem "2>&1"; then ok "as duas saídas vão para logs/tarefa-*.log"; else erro "as duas saídas vão para logs/tarefa-*.log"; fi
if tem "mkdir -p ' + \$logs"; then ok "cria a pasta logs antes"; else erro "cria a pasta logs antes"; fi
# A tarefa do Windows troca %NOME% pela variável de ambiente: a ação não leva "%".
case "$LINHA" in *%*) erro "a ação não tem %" ;; *) ok "a ação não tem %" ;; esac
if grep -qE "^\\\$logs[[:space:]]*=[[:space:]]*'/f/Cunha-Engenharia-Digital/laragon/data/bovino-noite/logs'" "$PS1"; then
  ok "os logs ficam na pasta da noite"
else
  erro "os logs ficam na pasta da noite"
fi

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
