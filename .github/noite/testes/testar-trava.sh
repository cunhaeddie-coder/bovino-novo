#!/bin/bash
# Testa a trava velha do rodar-noite.sh (21/12/2026, a tela azul da 01:05 no meio da rodada).
#
# Uma trava de antes do último início do Windows só se limpa: os PIDs anotados nela morreram com o
# Windows, e o número de cada um pode ter ido para outro programa. Uma trava de depois do início segue a
# regra de antes: mata só os PIDs anotados que ainda vivem, e o dono vivo (com menos de 8 h) segura a rodada.
#
# Não mata processo nenhum: o `vivo` e o `matar_arvore` do script são trocados por versões falsas, que
# leem uma lista de PIDs "vivos" e anotam num arquivo os que seriam mortos. Roda igual no Windows e na CI.
# Uso: bash .github/noite/testes/testar-trava.sh
# Controle negativo: SCRIPT=<outro rodar-noite.sh, sem a última linha> roda o mesmo teste contra ele.
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="${SCRIPT:-$AQUI/../rodar-noite.sh}"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "${TMP_RAIZ:?}"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; fi; }

AGORA=$(date +%s)

# Um caso: monta a trava, carrega as funções do script num subshell e chama o pegar_trava.
# $1 nome, $2 dono, $3 idade da trava (s), $4 há quanto tempo o Windows começou (s), $5 PIDs anotados,
# $6 PIDs "vivos" (separados por espaço), $7 portas "ocupadas" (opcional; as de verdade nunca são lidas).
# Grava rc, mortos e a primeira linha da trava em $TMP_RAIZ/<nome>/.
caso() {
  local nome="$1" dono="$2" idade="$3" desde_inicio="$4" anotados="$5" vivos="$6" ocupadas="${7:-}"
  local d="$TMP_RAIZ/$nome"
  mkdir -p "$d/dados/trava"
  printf '%s\n%s\n' "$dono" "$((AGORA - idade))" > "$d/dados/trava/pid"
  : > "$d/dados/trava/pids"
  local p; for p in $anotados; do echo "$p" >> "$d/dados/trava/pids"; done
  : > "$d/mortos"; : > "$d/registro"
  (
    export NOITE_SO_FUNCOES=1 NOITE_INICIO_WINDOWS=$((AGORA - desde_inicio))
    # shellcheck disable=SC1090
    source "$SCRIPT"
    DADOS="$d/dados"; TRAVA_MINHA=0
    VIVOS=" $vivos "
    vivo() { case "$VIVOS" in *" $1 "*) return 0 ;; esac; return 1; }
    OCUPADAS=" $ocupadas "
    porta_ocupada() { case "$OCUPADAS" in *" $1 "*) return 0 ;; esac; return 1; }
    matar_arvore() { echo "$1" >> "$d/mortos"; }
    registro_curto() { echo "$1" >> "$d/registro"; }
    pegar_trava 2> "$d/saida"
    echo $? > "$d/rc"
  )
  head -n 1 "$d/dados/trava/pid" 2> /dev/null > "$d/dono_agora" || : > "$d/dono_agora"
}
rc_de()    { cat "$TMP_RAIZ/$1/rc"; }
mortos_de() { tr '\n' ' ' < "$TMP_RAIZ/$1/mortos" | sed 's/ $//'; }
dono_de()  { cat "$TMP_RAIZ/$1/dono_agora"; }
registro_diz_reinicio() { grep -q "parou no reinício do Windows" "$TMP_RAIZ/$1/registro"; }
registro_vazio() { [ ! -s "$TMP_RAIZ/$1/registro" ]; }

echo "trava de antes do reinício, com um PID anotado que voltou a existir (outro programa)"
caso reinicio_anotado 999 600 60 "222" "222"
confere "pega a trava" [ "$(rc_de reinicio_anotado)" = 0 ]
confere "não mata nada" [ -z "$(mortos_de reinicio_anotado)" ]
confere "a trava passa a ser desta rodada" [ "$(dono_de reinicio_anotado)" != 999 ]
confere "o registro diz que a rodada anterior parou no reinício" registro_diz_reinicio reinicio_anotado

echo "trava de antes do reinício, com o número do dono vivo (outro programa)"
caso reinicio_dono 111 600 60 "222" "111 222"
confere "pega a trava (o dono não segura a rodada)" [ "$(rc_de reinicio_dono)" = 0 ]
confere "não mata nada" [ -z "$(mortos_de reinicio_dono)" ]
confere "a trava passa a ser desta rodada" [ "$(dono_de reinicio_dono)" != 111 ]

echo "trava que parece de antes do reinício, com a porta 3317 ocupada (uma rodada viva, e o relógio mudou)"
caso reinicio_porta 111 600 60 "222" "111 222" "3317"
confere "não pega a trava" [ "$(rc_de reinicio_porta)" = 1 ]
confere "não mata nada" [ -z "$(mortos_de reinicio_porta)" ]
confere "a trava continua do dono" [ "$(dono_de reinicio_porta)" = 111 ]
confere "o registro diz qual porta" grep -q "a porta 3317 tem alguém ouvindo" "$TMP_RAIZ/reinicio_porta/registro"

echo "trava de depois do início, com o dono morto (a regra de antes)"
caso depois_morto 999 600 100000 "222 333" "222"
confere "pega a trava" [ "$(rc_de depois_morto)" = 0 ]
confere "mata só o anotado que vive" [ "$(mortos_de depois_morto)" = "222" ]
confere "o registro não fala de reinício" registro_vazio depois_morto

echo "trava de depois do início, com o dono vivo e menos de 8 h (outra rodada em andamento)"
caso depois_vivo 111 600 100000 "222" "111 222"
confere "não pega a trava" [ "$(rc_de depois_vivo)" = 1 ]
confere "não mata nada" [ -z "$(mortos_de depois_vivo)" ]
confere "a trava continua do dono" [ "$(dono_de depois_vivo)" = 111 ]

echo "trava de depois do início, com mais de 8 h"
caso depois_velha 111 30000 100000 "222" "111 222"
confere "pega a trava" [ "$(rc_de depois_velha)" = 0 ]
confere "mata o anotado e o dono que vivem" [ "$(mortos_de depois_velha)" = "222 111" ]

echo "o início do Windows pelo /proc/uptime"
INICIO="$(NOITE_SO_FUNCOES=1 bash -c 'unset NOITE_INICIO_WINDOWS; source "$1"; inicio_do_windows' _ "$SCRIPT" 2> /dev/null)"
confere "é um número de segundos" bash -c 'case "$1" in ""|*[!0-9]*) exit 1 ;; esac' _ "$INICIO"
confere "não é depois de agora" bash -c '[ "${1:-0}" -le "$(date +%s)" ] && [ "${1:-0}" -gt 0 ]' _ "$INICIO"
INICIO_FORA="$(NOITE_SO_FUNCOES=1 bash -c 'source "$1"; NOITE_SO_FUNCOES=0 NOITE_INICIO_WINDOWS=5 inicio_do_windows' _ "$SCRIPT" 2> /dev/null)"
confere "fora do teste, o NOITE_INICIO_WINDOWS não vale" [ "${INICIO_FORA:-5}" != 5 ]

echo "o arquivo executado com as variáveis do teste no ambiente (a tarefa do Windows, por engano)"
SAIDA_EXEC="$(NOITE_SO_FUNCOES=1 NOITE_INICIO_WINDOWS=5 bash "$SCRIPT" --uso-errado 2>&1)"; RC_EXEC=$?
confere "a rodada segue: o uso errado sai com 2, e não com 0 em silêncio" [ "$RC_EXEC" = 2 ]
confere "avisa que as variáveis só valem no teste" bash -c 'case "$1" in *"só valem no teste da trava"*) exit 0 ;; esac; exit 1' _ "$SAIDA_EXEC"

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
