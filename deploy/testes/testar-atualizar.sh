#!/bin/bash
# Testa deploy/atualizar.sh com comandos falsos (deploy/testes/falsos/), sem rede, banco nem servidor.
# Uso: bash deploy/testes/testar-atualizar.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../atualizar.sh"
FALSOS="$AQUI/falsos"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "$TMP_RAIZ"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { # confere "descrição" comando...
    local d="$1"; shift
    if "$@"; then ok "$d"; else erro "$d"; fi
}

# Monta um servidor de mentira com 4 versões no ar (a mais nova é o current).
preparar() {
    CASO="$TMP_RAIZ/$1"
    mkdir -p "$CASO/shared/storage" "$CASO/releases"
    printf 'DB_USERNAME=u\nDB_PASSWORD=s\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=banco\n' > "$CASO/shared/.env"
    echo "chave-publica-falsa" > "$CASO/shared/age-publica.txt"
    for v in 20260101-000001 20260101-000002 20260101-000003 20260101-000004; do
        mkdir -p "$CASO/releases/$v/public"
    done
    ln -sfn "$CASO/releases/20260101-000004" "$CASO/current"
    echo "velho" > "$CASO/deployed.txt"
    : > "$CASO/log.txt"
}

rodar() { # variáveis de cenário vêm do ambiente
    SAIDA=$(
        env PATH="$FALSOS:$PATH" BASE="$CASO" REPO=falso URL_SAUDE=http://falso/up RESOLVE_SAUDE= \
            LOCK="$CASO/lock" HOME="$CASO" FECHAR_OUTROS="${FECHAR_OUTROS:-$FALSOS/fechar-outros}" LOG_FALSOS="$CASO/log.txt" "$@" bash "$SCRIPT" 2>&1
    )
    RC=$?
}

num_releases() { ls -1 "$CASO/releases" | wc -l | tr -d ' '; }
copias() { ls -1 "$CASO/shared/copias-antes-de-migrar" 2>/dev/null | wc -l | tr -d ' '; }
chamou() { grep -q "$1" "$CASO/log.txt"; }
sempre_igual() { [ "$(readlink "$CASO/current")" = "$CASO/releases/20260101-000004" ]; }

echo "1. tudo certo, com migração pendente"
preparar certo; rodar PENDENTE=1 SHA_FALSO=nova111
confere "sai com 0" [ "$RC" = 0 ]
confere "fez a cópia cifrada" [ "$(copias)" = 1 ]
confere "a cópia não está vazia" [ -s "$CASO/shared/copias-antes-de-migrar/$(ls "$CASO/shared/copias-antes-de-migrar" | head -1)" ]
confere "migrou" chamou "php artisan migrate --force"
confere "current aponta para a versão nova" bash -c "readlink '$CASO/current' | grep -q '/releases/20' && ! readlink '$CASO/current' | grep -q '20260101-'"
confere "gravou deployed.txt" [ "$(cat "$CASO/deployed.txt")" = "nova111" ]
confere "limpeza deixou 3 versões" [ "$(num_releases)" = 3 ]

echo "2. sem migração pendente: não copia"
preparar semmig; rodar PENDENTE=0
confere "sai com 0" [ "$RC" = 0 ]
confere "não chamou mysqldump" bash -c "! grep -q mysqldump '$CASO/log.txt'"
confere "não criou pasta de cópias" [ "$(copias)" = 0 ]
confere "trocou o current" bash -c "! readlink '$CASO/current' | grep -q '20260101-'"

echo "3. cópia que falha (mysqldump): não migra"
preparar dumpfalha; rodar PENDENTE=1 MYSQLDUMP_FALHA=1
confere "sai com erro" [ "$RC" != 0 ]
confere "não migrou" bash -c "! grep -q 'migrate --force' '$CASO/log.txt'"
confere "current intacto" sempre_igual
confere "deployed.txt intacto" [ "$(cat "$CASO/deployed.txt")" = "velho" ]
confere "nenhuma cópia parcial" [ "$(copias)" = 0 ]
confere "versão nova apagada" [ "$(num_releases)" = 4 ]

echo "4. cópia que falha (age): não migra"
preparar agefalha; rodar PENDENTE=1 AGE_FALHA=1
confere "sai com erro" [ "$RC" != 0 ]
confere "não migrou" bash -c "! grep -q 'migrate --force' '$CASO/log.txt'"
confere "current intacto" sempre_igual

echo "5. sem chave pública do age: não migra"
preparar semchave; rm "$CASO/shared/age-publica.txt"; rodar PENDENTE=1
confere "sai com erro" [ "$RC" != 0 ]
confere "não migrou" bash -c "! grep -q 'migrate --force' '$CASO/log.txt'"
confere "current intacto" sempre_igual

echo "6. migração que falha: não troca, imprime a receita"
preparar migfalha; rodar PENDENTE=1 MIGRATE_RC=1
confere "sai com erro" [ "$RC" != 0 ]
confere "current intacto" sempre_igual
confere "deployed.txt intacto" [ "$(cat "$CASO/deployed.txt")" = "velho" ]
confere "imprime a receita de restauração" bash -c "echo '$SAIDA' | grep -q 'age -d -i'"
confere "mantém a cópia" [ "$(copias)" = 1 ]
confere "versão nova apagada" [ "$(num_releases)" = 4 ]

echo "7. saúde que falha: volta o current"
preparar saude; rodar PENDENTE=1 CURL_CODE=502
confere "sai com erro" [ "$RC" != 0 ]
confere "current voltou para a anterior" sempre_igual
confere "deployed.txt intacto" [ "$(cat "$CASO/deployed.txt")" = "velho" ]
confere "versão que falhou foi apagada" [ "$(num_releases)" = 4 ]

echo "8. limpeza: só conta versões que ficaram no ar"
preparar limpeza
rodar PENDENTE=0 CURL_CODE=500
confere "falha não apaga versão boa" [ "$(num_releases)" = 4 ]
rodar PENDENTE=0
confere "sucesso mantém as 3 últimas" [ "$(num_releases)" = 3 ]
confere "a mais antiga saiu" [ ! -d "$CASO/releases/20260101-000001" ]

echo "9. mantém só as 5 últimas cópias"
preparar cinco
mkdir -p "$CASO/shared/copias-antes-de-migrar"
for i in 1 2 3 4 5 6; do echo x > "$CASO/shared/copias-antes-de-migrar/banco_2026010${i}_000000_antes-x.sql.gz.age"; done
rodar PENDENTE=1
confere "sai com 0" [ "$RC" = 0 ]
confere "ficaram 5 cópias" [ "$(copias)" = 5 ]

echo "10. fechar-outros: chamado com umask 0027, a versão nova entre os abertos, antes da troca"
preparar fechar; rodar PENDENTE=0
confere "sai com 0" [ "$RC" = 0 ]
confere "chamou com umask=0027" chamou "fechar-outros umask=0027 "
confere "passou a base" chamou "fechar-outros umask=0027 $CASO "
confere "abriu o public da versão anterior" chamou "releases/20260101-000004/public"
confere "abriu o public da versão nova" bash -c "grep '^fechar-outros' '$CASO/log.txt' | grep -Eq 'releases/20[0-9]{6}-[0-9]{6}/public'"
confere "chamou uma vez só" [ "$(grep -c '^fechar-outros' "$CASO/log.txt")" = 1 ]
confere "o current ainda estava na anterior na chamada" chamou "current-na-chamada=$CASO/releases/20260101-000004\$"

echo "11. sem o fechar-outros: não faz nada"
preparar semfechar; rodar PENDENTE=0 FECHAR_OUTROS="$CASO/nao-existe"
confere "sai com erro" [ "$RC" != 0 ]
confere "diz o que falta" bash -c "echo '$SAIDA' | grep -q 'kvm4-sites'"
confere "não clonou" bash -c "[ \"\$(ls -1 '$CASO/releases' | wc -l | tr -d ' ')\" = 4 ]"
confere "current intacto" sempre_igual
confere "deployed.txt intacto" [ "$(cat "$CASO/deployed.txt")" = "velho" ]

echo "12. fechar-outros que falha: não troca o current"
preparar fechafalha; rodar PENDENTE=0 FECHAR_RC=1
confere "sai com erro" [ "$RC" != 0 ]
confere "current intacto" sempre_igual
confere "versão nova apagada" [ "$(num_releases)" = 4 ]

echo
if [ "$FALHAS" = 0 ]; then echo "Tudo certo."; else echo "$FALHAS verificação(ões) falharam."; exit 1; fi
