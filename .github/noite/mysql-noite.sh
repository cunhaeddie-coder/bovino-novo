#!/usr/bin/env bash
# O MySQL da rodada da noite (CI menos vezes, DCIM7): um 8.0.40 só dela, na porta 3317.
#
# Por que um MySQL próprio: não divide o 8.4.6 da 3306 com as sessões de dia ("uma suíte por vez em
# cada banco e porta"), fica na série 8.0 da CI e da homologação (8.0.46) e não depende do Laragon
# estar ligado. O contêiner da CI roda em UTC: o daqui também (default-time-zone=+00:00).
#
# Uso (Git Bash):
#   bash .github/noite/mysql-noite.sh iniciar   cria os dados na primeira vez, sobe e espera (até 60 s)
#   bash .github/noite/mysql-noite.sh parar     desliga pelo mysqladmin e espera o fim
#   bash .github/noite/mysql-noite.sh estado    diz se está de pé (sai com 0 se sim)
#
# Os dados ficam em laragon/data/bovino-noite/mysql-8.0, fora do www (o backup do disco leva do
# laragon só o www). Este script nunca toca na porta 3306, na pasta laragon/data/mysql-8.4 nem em
# processo que não subiu. Com a porta ocupada, o "iniciar" sai com erro, sem matar nada.
# Se a trava da rodada existe (<dados>/trava), o PID do Windows do mysqld é anotado nela, no arquivo
# pids, para a rodada seguinte poder limpar o que sobrou.
#
# Variáveis (prova): NOITE_DADOS (a pasta bovino-noite), MYSQL_NOITE_PORTA (padrão 3317), MYSQL_NOITE_BIN
# (a pasta bin do MySQL).
# Códigos: 0 ok; 1 falha; 2 uso errado.
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LARAGON="$(cd "$AQUI/../../../../.." && pwd)"
DADOS="${NOITE_DADOS:-$LARAGON/data/bovino-noite}"
PORTA="${MYSQL_NOITE_PORTA:-3317}"
BIN="${MYSQL_NOITE_BIN:-$LARAGON/bin/mysql/mysql-8.0.40-winx64/bin}"
PASTA_MYSQL="$DADOS/mysql-8.0"
INI="$DADOS/my-noite.ini"
LOG="$DADOS/mysql-noite.log"
PIDARQ="$DADOS/mysql-noite.pid"

caminho_win() { if command -v cygpath > /dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

de_pe() { "$BIN/mysqladmin" -h 127.0.0.1 -P "$PORTA" -u root --connect-timeout=2 ping > /dev/null 2>&1; }

# Alguém ouvindo na porta (qualquer um): bash tenta abrir a conexão.
porta_ocupada() { (exec 3<> "/dev/tcp/127.0.0.1/$PORTA") > /dev/null 2>&1; }

iniciar() {
  [ -x "$BIN/mysqld.exe" ] || [ -x "$BIN/mysqld" ] || { echo "Não achei o mysqld em $BIN." >&2; return 1; }
  local MYSQLD="$BIN/mysqld"; [ -x "$BIN/mysqld.exe" ] && MYSQLD="$BIN/mysqld.exe"
  if porta_ocupada; then
    echo "A porta $PORTA já está ocupada: não subo nem mato nada." >&2
    return 1
  fi
  mkdir -p "$DADOS"
  cat > "$INI" <<INI
[mysqld]
port=$PORTA
bind-address=127.0.0.1
mysqlx=OFF
datadir=$(caminho_win "$PASTA_MYSQL")
default-time-zone=+00:00
skip-log-bin
max_connections=200
INI
  if [ ! -d "$PASTA_MYSQL" ]; then
    echo "Criando os dados do MySQL da noite em $PASTA_MYSQL (só na primeira vez)."
    "$MYSQLD" --defaults-file="$(caminho_win "$INI")" --initialize-insecure --console > "$LOG" 2>&1 || {
      echo "O --initialize-insecure falhou; veja $LOG." >&2
      rm -rf "$PASTA_MYSQL"   # só a pasta própria, que este script acabou de tentar criar
      return 1
    }
  fi
  nohup "$MYSQLD" --defaults-file="$(caminho_win "$INI")" --console >> "$LOG" 2>&1 &
  local pid=$! winpid
  winpid="$(cat "/proc/$pid/winpid" 2> /dev/null || echo "$pid")"
  echo "$winpid" > "$PIDARQ"
  [ -d "$DADOS/trava" ] && echo "$winpid" >> "$DADOS/trava/pids"
  local i
  for i in $(seq 1 60); do
    if de_pe; then echo "MySQL da noite de pé na porta $PORTA (PID do Windows $winpid)."; return 0; fi
    sleep 1
  done
  echo "O MySQL da noite não respondeu em 60 s; veja $LOG." >&2
  return 1
}

parar() {
  if ! de_pe; then echo "O MySQL da noite não está de pé."; rm -f "$PIDARQ"; return 0; fi
  "$BIN/mysqladmin" -h 127.0.0.1 -P "$PORTA" -u root shutdown || { echo "O shutdown falhou." >&2; return 1; }
  local i
  for i in $(seq 1 60); do
    if ! porta_ocupada; then echo "MySQL da noite parado."; rm -f "$PIDARQ"; return 0; fi
    sleep 1
  done
  echo "O MySQL da noite não parou em 60 s." >&2
  return 1
}

estado() {
  if de_pe; then echo "de pé (porta $PORTA)"; return 0; fi
  echo "parado"; return 1
}

case "${1:-}" in
  iniciar) iniciar ;;
  parar) parar ;;
  estado) estado ;;
  *) echo "Uso: bash mysql-noite.sh iniciar|parar|estado" >&2; exit 2 ;;
esac
