#!/usr/bin/env bash
# A rodada da noite do Bovino Novo (CI menos vezes, DCIM5 a DCIM10; produtor, 19/12/2026).
#
# Sem minutos de Actions no site, a suíte de tela de cada PR pronto roda de madrugada neste computador,
# e o resultado vai ao PR e a um registro que a sessão lê de manhã. Detalhes e decisões: LEIA-ME.md desta pasta.
#
# Uso (Git Bash; a tarefa do Windows chama da cópia laragon/www/bovino-novo-wt/noite):
#   bash .github/noite/rodar-noite.sh                  a noite
#   bash .github/noite/rodar-noite.sh --agora [--pr N] de dia, a pedido do produtor: não confere o processador
#                                                      nem os prazos da madrugada, mas confere a trava e as portas
#   bash .github/noite/rodar-noite.sh --simular [--pr N]  diz o que faria (os PRs, os pares, o que roda e o que
#                                                      pula), sem subir nada, sem gravar e sem comentar
#
# Para cada PR pronto do site (do menor número para o maior):
#   1. par.sh: pula se o par tem resultado, se o commit já tem vermelho, ou se o merge dá conflito;
#   2. preparar-vez.sh nas duas vezes; 3. o rápido (lint, unidade, build, tipos);
#   4. as quatro partes, em duas vezes ao mesmo tempo (NOITE_TRABALHOS=2; =1 roda uma vez só);
#   5. os rastros e a repetição só dos arquivos que falharam; 6. o registro e o comentário da noite no PR;
#   7. a revisão local (só com a suíte VERDE).
# No fim, se sobrar tempo, a main do site, quando o par dela não tem resultado.
#
# O corpo inteiro está numa função, chamada na última linha: o bash lê o arquivo aos pedaços e o git
# troca o arquivo quando atualiza a cópia (DCIM5). Nunca usa a suíte nem o MySQL de outra sessão.
# Códigos: 0 a rodada terminou (mesmo com PR vermelho); 1 não pôde rodar (trava, máquina ocupada, cópia suja);
# 2 uso errado.

main() {
  set -uo pipefail
  local ESTE; ESTE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
  AQUI="$(dirname "$ESTE")"
  NOITE_COPIA="$(git -C "$AQUI" rev-parse --show-toplevel)"
  WWW="${NOITE_WWW:-$(cd "$AQUI/../../../.." && pwd)}"
  LARAGON="$(cd "$WWW/.." && pwd)"
  DADOS="${NOITE_DADOS:-$LARAGON/data/bovino-noite}"
  export NOITE_DADOS="$DADOS"
  SITE_PRINCIPAL="$WWW/bovino-novo-web"
  REPO_SITE="${REPO_SITE:-cunhaeddie-coder/bovino-novo-web}"
  PHP="${E2E_PHP:-$LARAGON/bin/php/php-8.3.30-Win32-vs16-x64/php.exe}"
  MYSQL_BIN="$LARAGON/bin/mysql/mysql-8.0.40-winx64/bin"
  TRABALHOS="${NOITE_TRABALHOS:-2}"
  TEMPO_PARTE_MIN=75
  HOJE="$(date +%F)"

  MODO=noite; SO_PR=""; JA_ATUALIZADO=0; SIMULAR=0
  local arg
  while [ $# -gt 0 ]; do
    arg="$1"; shift
    case "$arg" in
      --agora) MODO=agora ;;
      --simular) SIMULAR=1 ;;
      --atualizado) JA_ATUALIZADO=1 ;;
      --pr) SO_PR="${1:-}"; shift || true; case "$SO_PR" in ''|*[!0-9]*) echo "--pr pede o número do PR." >&2; return 2 ;; esac ;;
      *) echo "Uso: bash rodar-noite.sh [--agora|--simular] [--pr N]" >&2; return 2 ;;
    esac
  done

  INICIOU_MYSQL=0; TRAVA_MINHA=0; CABECALHO_FEITO=0; NOITE_MD=""
  calcular_prazos

  if [ "$SIMULAR" = 1 ]; then simular; return $?; fi

  mkdir -p "$DADOS/noites" "$DADOS/rastros" "$DADOS/logs"
  NOITE_MD="$DADOS/noites/$HOJE.md"
  trap finalizar EXIT

  atualizar_copia "$ESTE" || return 1
  pegar_trava || return 1
  iniciar_registro
  maquina_livre || { nota "Máquina ocupada: $MOTIVO_OCUPADA. A rodada não começou."; return 1; }
  bash "$AQUI/mysql-noite.sh" iniciar >&2 || { nota "O MySQL da noite não subiu."; return 1; }
  INICIOU_MYSQL=1

  local pr
  for pr in $(prs_prontos); do
    if ! cabe_no_tempo; then nota "- Sem tempo para o PR #$pr e os seguintes (a estimativa passa de 06:30 ou já passou das 05:00)."; break; fi
    rodar_pr "$pr"
  done
  if [ -z "$SO_PR" ]; then rodar_main_se_der; fi
  nota ""
  return 0
}

# ---- tempo -----------------------------------------------------------------------------------------
calcular_prazos() {
  # Os prazos são do relógio do PC. Rodando depois do meio-dia (de dia, por engano), valem os da madrugada seguinte.
  local dia=""; [ "$(date +%H)" -ge 12 ] && dia="tomorrow "
  PRAZO_INICIO="$(date -d "${dia}05:00" +%s)"
  PRAZO_FIM="$(date -d "${dia}06:30" +%s)"
  PRAZO_ESPERA="$(date -d "${dia}02:30" +%s)"
}

# Estimativa de um PR: a maior das três últimas rodadas (minutos), ou 120 sem histórico.
estimativa_min() {
  local m=120
  if [ -s "$DADOS/duracoes.txt" ]; then m="$(tail -n 3 "$DADOS/duracoes.txt" | sort -n | tail -n 1)"; fi
  echo "$m"
}

cabe_no_tempo() {
  [ "$MODO" = agora ] && return 0
  local agora; agora="$(date +%s)"
  [ "$agora" -lt "$PRAZO_INICIO" ] || return 1
  [ $((agora + $(estimativa_min) * 60)) -le "$PRAZO_FIM" ]
}

# ---- a cópia, a trava, a máquina ---------------------------------------------------------------------
atualizar_copia() {
  local ESTE="$1"
  # Só a cópia "noite" se atualiza sozinha: uma cópia de desenvolvimento (um worktree com branch) nunca é trocada.
  if [ "$(basename "$NOITE_COPIA")" != "noite" ] && [ "${NOITE_ATUALIZAR:-0}" != 1 ]; then return 0; fi
  [ "$JA_ATUALIZADO" = 1 ] && return 0
  if [ -n "$(git -C "$NOITE_COPIA" status --porcelain --untracked-files=no)" ]; then
    registro_curto "A cópia $NOITE_COPIA tem mudança: a rodada não começou."
    return 1
  fi
  local antes; antes="$(sha256sum "$ESTE" | cut -c1-16)"
  if ! { git -C "$NOITE_COPIA" fetch -q origin main && git -C "$NOITE_COPIA" switch -q --detach origin/main; }; then
    registro_curto "Não consegui atualizar a cópia $NOITE_COPIA para a origin/main."; return 1
  fi
  if [ "$(sha256sum "$ESTE" | cut -c1-16)" != "$antes" ]; then
    local args=("--atualizado"); [ "$MODO" = agora ] && args+=("--agora"); [ -n "$SO_PR" ] && args+=("--pr" "$SO_PR")
    trap - EXIT
    exec bash "$ESTE" "${args[@]}"
  fi
  return 0
}

winpid_de() { cat "/proc/$1/winpid" 2> /dev/null || echo "$1"; }
vivo() { tasklist //FI "PID eq $1" //NH 2> /dev/null | grep -q " $1 "; }
matar_arvore() { taskkill //T //F //PID "$1" > /dev/null 2>&1 || true; }

limpar_trava() {
  local trava="${DADOS:?}/trava"
  rm -f "${trava:?}"/* 2> /dev/null
  rmdir "$trava" 2> /dev/null || true
}

# A hora (segundos desde 1970) em que o Windows começou: a de agora menos o /proc/uptime.
# NOITE_INICIO_WINDOWS só vale no teste da trava, com o arquivo carregado por `source` (NOITE_SO_FUNCOES=1).
inicio_do_windows() {
  if [ "${NOITE_SO_FUNCOES:-0}" = 1 ] && [ -n "${NOITE_INICIO_WINDOWS:-}" ]; then echo "$NOITE_INICIO_WINDOWS"; return 0; fi
  local up; up="$(cut -d. -f1 /proc/uptime 2> /dev/null)"
  case "$up" in ''|*[!0-9]*) return 1 ;; esac
  echo $(( $(date +%s) - up ))
}

pegar_trava() {
  local trava="$DADOS/trava"
  if ! mkdir "$trava" 2> /dev/null; then
    local dono hora idade p inicio
    dono="$(head -n 1 "$trava/pid" 2> /dev/null || echo 0)"
    hora="$(sed -n 2p "$trava/pid" 2> /dev/null || echo 0)"
    idade=$(( $(date +%s) - ${hora:-0} ))
    # Trava de antes do último início do Windows (tela azul, falta de luz, reinício): os processos dela
    # morreram com ele, e o Windows pode ter dado o mesmo número a outro programa. Nada se mata, e o
    # dono "vivo" não segura a rodada: a trava só se limpa (21/12/2026, a tela azul da 01:05).
    inicio="$(inicio_do_windows)" || inicio=""
    if [ -n "$inicio" ] && [ "${hora:-0}" -lt "$inicio" ]; then
      # A hora do início sai do relógio: uma correção grande de hora (logo depois de ligar o PC) faria uma
      # trava viva parecer de antes do reinício. Uma rodada viva ocupa as portas dela; logo depois de um
      # reinício, elas estão livres. Com alguma ocupada, a trava fica, e esta rodada não começa.
      if ! portas_livres; then
        echo "A trava parece de antes do reinício do Windows, mas $MOTIVO_OCUPADA: esta rodada não começou." >&2
        registro_curto "A trava parecia de antes do reinício do Windows, mas $MOTIVO_OCUPADA: esta rodada não começou, e a trava ficou."
        return 1
      fi
      echo "Trava de antes do reinício do Windows (dono $dono): limpando, sem matar nenhum processo." >&2
      limpar_trava
      mkdir "$trava" || { echo "Não consegui pegar a trava." >&2; return 1; }
      TRAVA_MINHA=1
      { winpid_de $$; date +%s; } > "$trava/pid"
      : > "$trava/pids"
      # A manhã precisa saber que a rodada anterior não terminou: o fim dela nunca rodou.
      registro_curto "- A rodada que começou em $(date -d "@${hora:-0}" '+%F %H:%M') parou no reinício do Windows (às $(date -d "@$inicio" '+%F %H:%M')). A trava dela foi limpa, sem matar nenhum processo."
      return 0
    fi
    if [ "$dono" != 0 ] && vivo "$dono" && [ "$idade" -lt 28800 ]; then
      echo "Outra rodada está em andamento (PID $dono, há $((idade / 60)) min)." >&2
      registro_curto "Outra rodada estava em andamento (PID $dono): esta não começou."
      return 1
    fi
    # Trava velha: o processo morreu, ou ela tem mais de 8 h. Mata só os PIDs anotados que ainda vivem.
    echo "Trava velha (dono $dono, $((idade / 60)) min): limpando." >&2
    if [ -s "$trava/pids" ]; then
      while read -r p; do [ -n "$p" ] && vivo "$p" && matar_arvore "$p"; done < "$trava/pids"
    fi
    if [ "$dono" != 0 ] && vivo "$dono"; then matar_arvore "$dono"; fi
    limpar_trava
    mkdir "$trava" || { echo "Não consegui pegar a trava." >&2; return 1; }
  fi
  TRAVA_MINHA=1
  { winpid_de $$; date +%s; } > "$trava/pid"
  : > "$trava/pids"
  return 0
}

anotar_pid() { [ -d "$DADOS/trava" ] && echo "$1" >> "$DADOS/trava/pids"; return 0; }

porta_ocupada() { (exec 3<> "/dev/tcp/127.0.0.1/$1") > /dev/null 2>&1; }

carga_media() { # a média do processador no último minuto: 6 medidas de 10 s
  local i soma=0 v
  for i in 1 2 3 4 5 6; do
    v="$(powershell.exe -NoProfile -Command '(Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average' 2> /dev/null | tr -d '\r' | head -n 1)"
    soma=$((soma + ${v:-0})); [ "$i" -lt 6 ] && sleep 10
  done
  echo $((soma / 6))
}

playwright_rodando() {
  local n
  n="$(powershell.exe -NoProfile -Command "@(Get-CimInstance Win32_Process -Filter \"Name='node.exe' AND CommandLine LIKE '%playwright%'\").Count" 2> /dev/null | tr -d '\r' | head -n 1)"
  [ "${n:-0}" -gt 0 ]
}

portas_livres() {
  local p
  for p in 8391 8392 3391 3392 3317; do
    if porta_ocupada "$p"; then MOTIVO_OCUPADA="a porta $p tem alguém ouvindo"; return 1; fi
  done
  return 0
}

maquina_livre() {
  local c
  while :; do
    MOTIVO_OCUPADA=""
    if portas_livres; then
      [ "$MODO" = agora ] && return 0
      if playwright_rodando; then MOTIVO_OCUPADA="há um Playwright rodando"
      else
        c="$(carga_media)"
        [ "$c" -lt 40 ] && return 0
        MOTIVO_OCUPADA="o processador está em $c% (limite 40%)"
      fi
    fi
    # Com --agora só as portas contam: ocupada, desiste logo.
    [ "$MODO" = agora ] && return 1
    [ "$(date +%s)" -lt "$PRAZO_ESPERA" ] || return 1
    echo "Máquina ocupada ($MOTIVO_OCUPADA): espero 10 min." >&2
    sleep 600
  done
}

# ---- o registro --------------------------------------------------------------------------------------
registro_curto() { # a rodada nem começou: deixa o motivo no registro
  iniciar_registro
  nota "$1"
}

nota() { printf '%s\n' "$1" >> "$NOITE_MD"; echo "$1" >&2; }

iniciar_registro() {
  [ "$CABECALHO_FEITO" = 1 ] && return 0
  CABECALHO_FEITO=1
  {
    echo "# Rodada da noite de $HOJE"
    echo ""
    echo "Começou em $(date '+%F %H:%M') (modo: $MODO). Cópia: $NOITE_COPIA @ $(git -C "$NOITE_COPIA" rev-parse --short HEAD)."
    echo ""
  } >> "$NOITE_MD"
}

finalizar() {
  local p
  if [ "$TRAVA_MINHA" = 1 ]; then
    if [ "$INICIOU_MYSQL" = 1 ]; then bash "$AQUI/mysql-noite.sh" parar >&2 || true; fi
    if [ -s "$DADOS/trava/pids" ]; then
      while read -r p; do [ -n "$p" ] && vivo "$p" && matar_arvore "$p"; done < "$DADOS/trava/pids"
    fi
    limpar_trava
  fi
  if [ "$CABECALHO_FEITO" = 1 ]; then
    echo "Terminou em $(date '+%F %H:%M')." >> "$NOITE_MD"
    cp "$NOITE_MD" "$DADOS/ultima-noite.md"
  fi
  # Os rastros e os logs de mais de 14 dias saem (só das pastas próprias da rodada).
  find "${DADOS:?}/rastros" "${DADOS:?}/logs" -mindepth 1 -mtime +14 -delete 2> /dev/null || true
}

tsv() { # alvo commit_pr arv_site api_ref api_commit api_arv projeto parte resultado testes falhas minutos maior rastros
  printf '%s\tnoite\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(date '+%FT%T')" "$@" >> "$DADOS/resultados.tsv"
}

# ---- os PRs ------------------------------------------------------------------------------------------
prs_prontos() {
  if [ -n "$SO_PR" ]; then echo "$SO_PR"; return; fi
  gh pr list -R "$REPO_SITE" --state open --base main --limit 50 --json number,isDraft,isCrossRepository \
    --jq '.[] | select((.isDraft | not) and (.isCrossRepository | not)) | .number' | sort -n
}

campo() { # campo <chave> <linha do par.sh>
  printf '%s\n' "$2" | tr ' ' '\n' | grep -m1 "^$1=" | cut -d= -f2-
}

# Decide o que fazer com um alvo (N ou main). Guarda a linha do par.sh em PAR_LINHA e a decisão em DECISAO
# ("<ação> <motivo>"; a ação é rodar, pular, conflito ou erro). Sem $(...), para as variáveis ficarem.
decidir() {
  local rc res
  PAR_LINHA="$(bash "$AQUI/par.sh" "$SITE_PRINCIPAL" "$1")"; rc=$?
  if [ -z "$PAR_LINHA" ]; then DECISAO="erro o par.sh não respondeu (código $rc)"; return; fi
  res="$(campo RESULTADO "$PAR_LINHA")"
  case "$res" in
    VERDE|VERDE_NA_REPETICAO) DECISAO="pular o par já tem resultado ($res, ${PAR_LINHA##*fonte=})" ;;
    VERMELHO) DECISAO="pular o par tem vermelho; espera conserto" ;;
    CONFLITO) DECISAO="conflito o merge com a main do site dá conflito" ;;
    SEM_RESULTADO)
      if [ "$1" != main ] && bash "$AQUI/par.sh" "$SITE_PRINCIPAL" "$1" --commit-vermelho > /dev/null; then
        DECISAO="pular o commit já tem um vermelho, com outra árvore da API; espera conserto"
      else
        DECISAO="rodar o par não tem resultado"
      fi ;;
    *) DECISAO="erro resultado desconhecido: $PAR_LINHA" ;;
  esac
}

simular() {
  local pr
  echo "SIMULAÇÃO (nada sobe, nada é gravado, nada é comentado). Modo: $MODO. Vezes ao mesmo tempo: $TRABALHOS."
  echo "Prazos da noite: não começa PR depois das 05:00, para às 06:30; estimativa por PR: $(estimativa_min) min."
  for pr in $(prs_prontos); do
    decidir "$pr"
    echo "PR #$pr: ${DECISAO%% *} - ${DECISAO#* }"
    echo "    $PAR_LINHA"
    if [ "${DECISAO%% *}" = rodar ]; then
      echo "    faria: preparar-vez 1 e 2; o rápido (lint, unidade, build, tipos); vez 1: computador/produtor e computador/proprias; vez 2: celular/produtor e celular/proprias; a repetição só dos arquivos que falharem; o registro e o comentário da noite; a revisão local se VERDE."
    fi
  done
  if [ -z "$SO_PR" ]; then
    decidir main
    echo "main do site: ${DECISAO%% *} - ${DECISAO#* } (só roda no fim da noite, se sobrar tempo e o GitHub não a rodou)"
    echo "    $PAR_LINHA"
  fi
  return 0
}

# ---- um PR ---------------------------------------------------------------------------------------------
rodar_pr() {
  local pr="$1"
  decidir "$pr"
  nota ""; nota "## PR #$pr"; nota "- Par: $PAR_LINHA"
  case "${DECISAO%% *}" in
    pular) nota "- Pulado: ${DECISAO#* }."; return ;;
    conflito)
      nota "- CONFLITO: ${DECISAO#* }. Registrado, passo ao seguinte."
      tsv "pr$pr" "$(campo commit "$PAR_LINHA")" - "$(campo api "$PAR_LINHA" | cut -d@ -f1)" - "$(campo arvore_api "$PAR_LINHA")" - - CONFLITO - - - - -
      return ;;
    erro) nota "- Erro: ${DECISAO#* }."; return ;;
  esac
  executar_alvo "pr$pr" "$pr" "$(campo commit "$PAR_LINHA")" 1
}

rodar_main_se_der() {
  nota ""; nota "## main do site"
  if ! cabe_no_tempo; then nota "- Sem tempo para a main."; return; fi
  decidir main
  nota "- Par: $PAR_LINHA"
  if [ "${DECISAO%% *}" != rodar ]; then nota "- Não roda: ${DECISAO#* }."; return; fi
  # O GitHub roda a main uma vez por noite; se a execução ainda anda, a noite do PC deixa para ela.
  local andando
  andando="$(gh run list -R "$REPO_SITE" --workflow ci.yml --event schedule --limit 3 --json status \
    --jq '[.[] | select(.status != "completed")] | length' 2> /dev/null || echo 0)"
  if [ "${andando:-0}" -gt 0 ]; then nota "- O GitHub ainda está rodando a main desta noite: deixo para ele."; return; fi
  executar_alvo main main "$(campo commit "$PAR_LINHA")" 0
}

chave() { grep -m1 "^$2=" "$1" | cut -d= -f2-; }
chave_txt() { printf '%s\n' "$1" | grep -m1 "^$2=" | cut -d= -f2-; }

# executar_alvo <rótulo no registro> <PR ou main> <commit> <com o rápido, o comentário e a revisão: 1|0>
executar_alvo() {
  local rotulo="$1" pr="$2" commit="$3" completo="$4" t0 saida v rc esperado
  t0="$(date +%s)"
  local lote="$DADOS/logs/$HOJE"; mkdir -p "$lote"
  local tmp; tmp="$(mktemp -d)"
  esperado="$commit"; [ "$pr" = main ] && esperado=""
  for v in 1 2; do
    saida="$(bash "$AQUI/preparar-vez.sh" "$v" "$pr" "$esperado" 2> "$lote/$rotulo-preparar-$v.log")"; rc=$?
    case "$rc" in
      0) ;;
      3) nota "- CONFLITO ao preparar a vez $v."; tsv "$rotulo" "$commit" - - - - - - CONFLITO - - - - -; rm -f "${tmp:?}"/*; rmdir "$tmp"; return ;;
      4) nota "- O PR andou entre a decisão e o preparo; fica para a próxima noite."; rm -f "${tmp:?}"/*; rmdir "$tmp"; return ;;
      *) nota "- ERRO ao preparar a vez $v (código $rc); veja $lote/$rotulo-preparar-$v.log."; rm -f "${tmp:?}"/*; rmdir "$tmp"; return ;;
    esac
    printf '%s\n' "$saida" > "$tmp/vez$v.env"
  done
  local a1 a2 s1 s2
  a1="$(chave "$tmp/vez1.env" API_ARVORE)"; a2="$(chave "$tmp/vez2.env" API_ARVORE)"
  s1="$(chave "$tmp/vez1.env" SITE_ARVORE)"; s2="$(chave "$tmp/vez2.env" SITE_ARVORE)"
  if [ "$a1" != "$a2" ] || [ "$s1" != "$s2" ] || [ "$a1" != "$(campo arvore_api "$PAR_LINHA")" ]; then
    nota "- A API ou o site andou durante o preparo (par $s1/$a1 contra $(campo arvore_api "$PAR_LINHA")); fica para a próxima noite."
    rm -f "${tmp:?}"/*; rmdir "$tmp"; return
  fi
  CTX_ALVO="$rotulo"; CTX_COMMIT="$commit"; CTX_SITE_ARV="$s1"
  CTX_API_REF="$(chave "$tmp/vez1.env" API_REF)"; CTX_API_COMMIT="$(chave "$tmp/vez1.env" API_COMMIT)"; CTX_API_ARV="$a1"
  CTX_LOG="$lote"; CTX_TMP="$tmp"

  if [ "$completo" = 1 ]; then
    if ! rapido "$rotulo"; then
      nota "- O rápido ficou VERMELHO; o PR para aí (veja $lote/$rotulo-rapido.log)."
      tsv "$rotulo" "$commit" "$s1" "$CTX_API_REF" "$CTX_API_COMMIT" "$a1" rapido rapido VERMELHO - - - - "$lote/$rotulo-rapido.log"
      rm -f "${tmp:?}"/*; rmdir "$tmp"; return
    fi
    nota "- Rápido: verde."
  fi

  rodar_partes
  local geral; geral="$(resultado_geral)"
  nota "- Resultado: **$geral**."
  local f; for f in "$tmp"/res-*; do
    [ -e "$f" ] || continue
    nota "  - $(basename "$f" | sed 's/^res-//'): $(cut -f1 "$f"), testes $(cut -f2 "$f"), falhas $(cut -f3 "$f"), $(cut -f4 "$f") min, mais longo $(cut -f5 "$f") s, rastros $(cut -f6 "$f")"
  done
  for f in "$tmp"/avisos-*; do [ -e "$f" ] && nota "  - $(basename "$f" | sed 's/^avisos-//'): $(cat "$f")"; done
  if [ "$completo" = 1 ]; then comentar_pr "$pr" "$geral"; fi
  local dur=$(( ($(date +%s) - t0) / 60 )); echo "$dur" >> "$DADOS/duracoes.txt"
  nota "- Duração: $dur min."
  if [ "$completo" = 1 ] && [ "$geral" = VERDE ]; then revisar "$pr"; fi
  rm -f "${tmp:?}"/*; rmdir "$tmp" 2> /dev/null || true
}

rapido() {
  local pasta cmd log="$CTX_LOG/$1-rapido.log"
  pasta="$(chave "$CTX_TMP/vez1.env" SITE_PASTA)"
  : > "$log"
  for cmd in "npm run lint" "npm run unidade" "npm run build" "npm run typecheck"; do
    echo "=== $cmd" >> "$log"
    ( cd "$pasta" && $cmd ) >> "$log" 2>&1 || return 1
  done
}

# ---- as partes -----------------------------------------------------------------------------------------
rodar_partes() {
  if [ "$TRABALHOS" = 1 ]; then
    sequencia 1 computador
    sequencia 2 celular
  else
    local p1 p2
    sequencia 1 computador & p1=$!
    sequencia 2 celular & p2=$!
    wait "$p1" "$p2"
  fi
}

sequencia() { # $1 vez, $2 projeto
  parte "$1" "$2" produtor
  parte "$1" "$2" proprias
}

# Uma parte: banco do zero, Playwright vigiado, rastros e a repetição só do que falhou.
parte() {
  local v="$1" proj="$2" pt="$3" envf site api rot="$CTX_ALVO"
  envf="$CTX_TMP/vez$v.env"; site="$(chave "$envf" SITE_PASTA)"; api="$(chave "$envf" API_PASTA)"
  local log="$CTX_LOG/$rot-$proj-$pt.log" json="$CTX_TMP/$proj-$pt.json"
  local resfile="$CTX_TMP/res-$proj-$pt" t0 banco="bovino_novo_e2e_noite_$v"
  t0="$(date +%s)"

  if ! "$MYSQL_BIN/mysql.exe" -h 127.0.0.1 -P 3317 -u root -e "DROP DATABASE IF EXISTS $banco; CREATE DATABASE $banco" >> "$log" 2>&1; then
    printf 'VERMELHO\t-\t-\t0\t-\t-\t%s\n' "$log" > "$resfile"
    tsv "$rot" "$CTX_COMMIT" "$CTX_SITE_ARV" "$CTX_API_REF" "$CTX_API_COMMIT" "$CTX_API_ARV" "$proj" "$pt" VERMELHO - - 0 - "$log"
    return
  fi

  playwright_parte "$v" "$proj" "$pt" "$site" "$api" "$banco" "$json" "$log" ""
  local estado="$PW_ESTADO" resultado testes="-" falhas="-" maior="-" rastros="-" arqs="" r inst lentos
  if [ "$estado" = interrompida ]; then
    resultado=INTERROMPIDA
  elif [ -s "$json" ]; then
    r="$(node "$AQUI/resumo-json.cjs" "$json")" || r=""
    testes="$(chave_txt "$r" testes)"; falhas="$(chave_txt "$r" falhas)"; maior="$(chave_txt "$r" maior)"
    inst="$(chave_txt "$r" instaveis)"; arqs="$(chave_txt "$r" arquivos)"; lentos="$(chave_txt "$r" lentos)"
    if [ "$estado" = ok ] && [ "${falhas:-0}" = 0 ] && [ "${inst:-0}" = 0 ]; then
      resultado=VERDE
    else
      # R3: antes de qualquer repetição, os rastros vão para fora do projeto.
      rastros="$DADOS/rastros/$HOJE/$rot-${CTX_COMMIT:0:7}-$proj-$pt"
      mkdir -p "$rastros"; cp -r "$site/test-results/." "$rastros/" 2> /dev/null; cp "$json" "$rastros/relatorio.json" 2> /dev/null
      if [ -n "$arqs" ]; then
        echo "=== repetição só de: $arqs" >> "$log"
        playwright_parte "$v" "$proj" "$pt" "$site" "$api" "$banco" "$json.repeticao" "$log" "$arqs"
        case "$PW_ESTADO" in
          ok) resultado=VERDE_NA_REPETICAO ;;
          interrompida) resultado=INTERROMPIDA ;;
          *) resultado=VERMELHO ;;
        esac
      else
        resultado=VERMELHO
      fi
    fi
    if [ "${lentos:-0}" -gt 0 ]; then echo "AVISO: ${lentos} teste(s) acima de 60 s (o maior: ${maior} s)" >> "$CTX_TMP/avisos-$proj-$pt"; fi
  else
    resultado=VERMELHO; echo "=== sem relatório json: o Playwright não terminou" >> "$log"
  fi
  local min=$(( ($(date +%s) - t0) / 60 ))
  printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$resultado" "$testes" "$falhas" "$min" "$maior" "$rastros" "$log" > "$resfile"
  tsv "$rot" "$CTX_COMMIT" "$CTX_SITE_ARV" "$CTX_API_REF" "$CTX_API_COMMIT" "$CTX_API_ARV" "$proj" "$pt" "$resultado" "$testes" "$falhas" "$min" "$maior" "$rastros"
}

# Roda o Playwright vigiado. PW_ESTADO: ok (saiu 0), falhou (saiu com erro) ou interrompida (o vigia matou).
playwright_parte() { # vez projeto parte pasta-do-site pasta-da-api banco json log arquivos
  local v="$1" proj="$2" pt="$3" site="$4" api="$5" banco="$6" json="$7" log="$8" arqs="$9"
  local pid winpid agora limite=$((TEMPO_PARTE_MIN * 60)) t0
  t0="$(date +%s)"; PW_ESTADO=falhou
  (
    cd "$site" || exit 99
    # shellcheck disable=SC2086
    CI=1 E2E_PARTE="$pt" E2E_PASTA_API="$(cygpath -m "$api")" E2E_PORTA_API="839$v" E2E_PORTA_WEB="339$v" \
      E2E_DB_PORT=3317 E2E_DB_DATABASE="$banco" E2E_PHP="$(cygpath -m "$PHP")" \
      PLAYWRIGHT_JSON_OUTPUT_NAME="$(cygpath -m "$json")" \
      npx playwright test --project="$proj" --timeout=120000 --reporter=list,json $arqs
  ) >> "$log" 2>&1 &
  pid=$!; winpid="$(winpid_de "$pid")"; anotar_pid "$winpid"
  while kill -0 "$pid" 2> /dev/null; do
    sleep 10
    agora="$(date +%s)"
    if [ $((agora - t0)) -gt "$limite" ] || { [ "$MODO" = noite ] && [ "$agora" -ge "$PRAZO_FIM" ]; }; then
      echo "=== INTERROMPIDA pelo vigia (a parte passou de ${TEMPO_PARTE_MIN} min ou chegou às 06:30)" >> "$log"
      matar_arvore "$winpid"; wait "$pid" 2> /dev/null
      PW_ESTADO=interrompida; return
    fi
  done
  if wait "$pid"; then PW_ESTADO=ok; else PW_ESTADO=falhou; fi
}

resultado_geral() {
  local f r geral=VERDE n=0
  for f in "$CTX_TMP"/res-*; do
    [ -e "$f" ] || continue
    n=$((n + 1)); r="$(cut -f1 "$f")"
    case "$r" in
      VERMELHO) geral=VERMELHO ;;
      INTERROMPIDA) [ "$geral" != VERMELHO ] && geral=INTERROMPIDA ;;
      VERDE_NA_REPETICAO) [ "$geral" = VERDE ] && geral=VERDE_NA_REPETICAO ;;
    esac
  done
  [ "$n" -lt 4 ] && geral=VERMELHO
  echo "$geral"
}

# ---- o comentário no PR e a revisão ----------------------------------------------------------------------
comentar_pr() { # $1 PR, $2 resultado geral
  local pr="$1" geral="$2" corpo="$CTX_TMP/comentario.md" f proj pt r t fl m mx
  if gh pr view "$pr" -R "$REPO_SITE" --json comments --jq '.comments[].body' 2> /dev/null | grep -qF "<!-- rodada-da-noite commit=$CTX_COMMIT api=$CTX_API_ARV "; then
    nota "- O comentário da noite deste par já está no PR."; return
  fi
  {
    echo "<!-- rodada-da-noite commit=$CTX_COMMIT api=$CTX_API_ARV resultado=$geral -->"
    echo "## Rodada da noite: $geral"
    echo ""
    echo "- Commit do PR: \`$CTX_COMMIT\`"
    echo "- API usada: \`$CTX_API_REF\`, commit \`${CTX_API_COMMIT:0:7}\`, árvore \`${CTX_API_ARV:0:12}\`"
    echo "- Ambiente: Windows, MySQL 8.0.40, 120 s por teste (a CI usa 60 s), duas partes ao mesmo tempo"
    echo ""
    echo "| Parte | Resultado | Testes | Falhas | Minutos | Teste mais longo (s) |"
    echo "|---|---|---|---|---|---|"
    for proj in computador celular; do for pt in produtor proprias; do
      f="$CTX_TMP/res-$proj-$pt"
      if [ -e "$f" ]; then IFS=$'\t' read -r r t fl m mx _ < "$f"; echo "| $proj/$pt | $r | $t | $fl | $m | $mx |"
      else echo "| $proj/$pt | sem resultado | - | - | - | - |"; fi
    done; done
    for f in "$CTX_TMP"/avisos-*; do
      [ -e "$f" ] && { echo ""; echo "$(basename "$f" | sed 's/^avisos-//'): $(cat "$f")"; }
    done
    echo ""
    echo "Os rastros das falhas e o registro ficam no computador da agência (laragon/data/bovino-noite). Comentário escrito pela rodada da noite: a sessão não o edita."
  } > "$corpo"
  if gh pr comment "$pr" -R "$REPO_SITE" --body-file "$corpo" > /dev/null 2>&1; then
    nota "- Comentário da noite posto no PR."
  else
    cp "$corpo" "$DADOS/noites/comentario-pr$pr-$HOJE.md"
    nota "- ERRO: o comentário não foi ao PR. O texto ficou em $DADOS/noites/comentario-pr$pr-$HOJE.md."
  fi
}

revisar() { # só com a suíte VERDE; o próprio script confere o plano B e se o commit já tem revisão
  local pr="$1" antes agora saida rc main_sha
  antes="$(git -C "$NOITE_COPIA" rev-parse HEAD:.github/revisao/revisao-local.sh 2> /dev/null || echo ?)"
  git -C "$NOITE_COPIA" fetch -q origin main 2> /dev/null
  main_sha="$(git -C "$NOITE_COPIA" rev-parse origin/main)"
  agora="$(git -C "$NOITE_COPIA" rev-parse "$main_sha:.github/revisao/revisao-local.sh" 2> /dev/null || echo ?)"
  if [ "$antes" != "$agora" ]; then nota "- Revisão local não rodou: o revisao-local.sh da origin/main mudou durante a noite."; return; fi
  saida="$(cd "$NOITE_COPIA" && bash .github/revisao/revisao-local.sh "$SITE_PRINCIPAL" "$pr" 2>&1)"; rc=$?
  printf '%s\n' "$saida" > "$CTX_LOG/$CTX_ALVO-revisao.log"
  nota "- Revisão local (código $rc): $(printf '%s\n' "$saida" | grep -E 'VEREDITO' | tail -n 1)"
  nota "  Última linha do script: $(printf '%s\n' "$saida" | tail -n 1)"
  if printf '%s\n' "$saida" | grep -qi 'não foi ao PR'; then
    nota "  O comentário não foi ao PR: a sessão o publica de manhã, sem mudar nada, pelo comando que o script mostrou."
  fi
}

# Com NOITE_SO_FUNCOES=1 e o arquivo carregado por `source` (o teste da trava), ele só traz as funções.
# Executado (a tarefa do Windows, a rodada de dia), as duas variáveis do teste não valem: a rodada segue.
if [ "${NOITE_SO_FUNCOES:-0}" = 1 ]; then
  return 0 2> /dev/null
  echo "Aviso: NOITE_SO_FUNCOES e NOITE_INICIO_WINDOWS só valem no teste da trava; a rodada segue sem elas." >&2
fi
unset NOITE_SO_FUNCOES NOITE_INICIO_WINDOWS
main "$@"; exit $?
