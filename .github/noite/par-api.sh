#!/usr/bin/env bash
# Diz se o último commit de um PR da API pode entrar: em dia com a main, com a suíte verde e, quando o PR
# muda o que a prova em MySQL cobre, com as provas verdes contra o laboratório que vai entrar junto.
# Com a API privada, sem proteção de branch, é este script que segura o merge (produtor, 23/12/2026).
#
# Uso:
#   bash .github/noite/par-api.sh <número do PR>
#
# Saída, a primeira linha (depois dela, avisos):
#   PAR alvo=prN commit=<sha> main=<commit7> arvore_api=<árvore> suite=<...> provas=<...> lab=<ref@commit7|->
#       RESULTADO=<VERDE|VERMELHO|SEM_RESULTADO|ATRASADO> fonte=<de onde veio>
# Sai com 0 só no VERDE. O merge usa o commit dito aqui: gh pr merge <N> --match-head-commit <sha>.
#
# Códigos: 0 VERDE; 1 não é verde; 2 uso errado; 3 não deu para consultar (nunca chuta).
#
# O que vale como resultado, por parte:
#   - nuvem: linha do resultados-api.tsv (registrar-nuvem-api.sh) com o mesmo commit do PR; nas provas,
#     também com o mesmo commit do laboratório de agora (o branch de mesmo nome, senão a main);
#   - CI do GitHub, na execução de PR do commit: a suíte com os trabalhos "test" e "deploy-script" com
#     sucesso; as provas com o "prova-mysql" com sucesso. Trabalho pulado não conta como verde, e o que o
#     GitHub nem começou (nenhum passo) não conta como nada;
#   - vermelho vale mais que verde, de qualquer das duas fontes;
#   - as provas só são exigidas quando o PR toca os caminhos do prova-mysql.yml.
#
# Variáveis (para teste e para o PC): NOITE_DADOS (a pasta do registro), REPO_API, REPO_LAB.
set -uo pipefail

REPO_API="${REPO_API:-cunhaeddie-coder/bovino-novo}"
REPO_LAB="${REPO_LAB:-cunhaeddie-coder/bovino-lab}"
# Os mesmos caminhos do passo "caminhos" do .github/workflows/prova-mysql.yml (o teste confere).
CAMINHOS='^(app|bootstrap|config|database|routes)/|^composer\.(json|lock)$|^\.github/workflows/prova-mysql\.yml$|^\.github/prova-mysql/'
AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [ -z "${NOITE_DADOS:-}" ]; then
  COMUM="$(cd "$AQUI" && cd "$(git rev-parse --git-common-dir)" && pwd)" \
    || { echo "par-api.sh: não achei a pasta da API" >&2; exit 3; }
  NOITE_DADOS="$COMUM/../../../data/bovino-noite"
fi
TSV="$NOITE_DADOS/resultados-api.tsv"

uso() { echo "Uso: bash par-api.sh <número do PR>" >&2; exit 2; }
falha() { echo "par-api.sh: $*" >&2; exit 3; }

[ $# -eq 1 ] || uso
PR="$1"
case "$PR" in ''|*[!0-9]*) uso ;; esac

INFO="$(gh pr view "$PR" -R "$REPO_API" --json headRefOid,headRefName,baseRefName --jq '[.headRefOid, .headRefName, .baseRefName] | join(" ")')" \
  || falha "não li o PR $PR da API no GitHub"
read -r COMMIT RAMO BASE <<< "$INFO"
[ -n "$COMMIT" ] && [ -n "$RAMO" ] && [ -n "$BASE" ] || falha "resposta vazia para o PR $PR"
if [ "$BASE" != "main" ]; then
  echo "par-api.sh: o PR $PR não é para a main (base: $BASE)." >&2
  exit 1
fi
MAIN="$(gh api "repos/$REPO_API/commits/main" --jq .sha)" || falha "não li a main da API"
[ -n "$MAIN" ] || falha "resposta vazia para a main da API"
ATRAS="$(gh api "repos/$REPO_API/compare/$MAIN...$COMMIT" --jq .behind_by)" || falha "não comparei o branch com a main"
[[ "$ATRAS" =~ ^[0-9]+$ ]] || falha "resposta inesperada na comparação com a main: $ATRAS"
ARVORE="$(gh api "repos/$REPO_API/commits/$COMMIT" --jq .commit.tree.sha)" || falha "não li o commit $COMMIT"
[ -n "$ARVORE" ] || falha "resposta vazia para o commit $COMMIT"

ARQUIVOS="$(gh api --paginate "repos/$REPO_API/pulls/$PR/files" --jq '.[].filename')" || falha "não li os arquivos do PR $PR"
[ -n "$ARQUIVOS" ] || falha "o PR $PR veio sem arquivos"
EXIGE_PROVAS=0
grep -Eq "$CAMINHOS" <<< "$ARQUIVOS" && EXIGE_PROVAS=1

# --- o laboratório que vai entrar junto ---------------------------------------------------------------
LAB_TXT="-"; LAB=""
if [ "$EXIGE_PROVAS" -eq 1 ]; then
  REF_LAB="$RAMO"
  # matching-refs casa pelo começo do nome: só vale o nome exato.
  REFS="$(gh api "repos/$REPO_LAB/git/matching-refs/heads/$RAMO" --jq '.[] | "\(.ref) \(.object.sha)"')" \
    || falha "erro ao consultar o laboratório"
  LAB="$(awk -v r="refs/heads/$RAMO" '$1 == r { print $2 }' <<< "$REFS")"
  if [ -z "$LAB" ]; then
    REF_LAB=main
    LAB="$(gh api "repos/$REPO_LAB/commits/main" --jq .sha)" || falha "não li a main do laboratório"
    [ -n "$LAB" ] || falha "resposta vazia para a main do laboratório"
  fi
  LAB_TXT="$REF_LAB@${LAB:0:7}"
fi

# --- os resultados ------------------------------------------------------------------------------------
declare -A VERDE=() VERMELHO=() FONTES=()
AUDITORIA=""
anotar() { # $1 parte, $2 VERDE|VERMELHO, $3 fonte
  if [ "$2" = "VERDE" ]; then VERDE[$1]=1; else VERMELHO[$1]=1; fi
  FONTES[$3]=1
}

ler_nuvem() {
  [ -f "$TSV" ] || return 0
  local quando parte res lab audit linhas
  linhas="$(awk -F'\t' -v c="$COMMIT" '$4 == c { print $1 "|" $6 "|" $7 "|" $15 "|" $14 }' "$TSV")"
  while IFS='|' read -r quando parte res lab audit; do
    [ -n "$quando" ] || continue
    case "$res" in VERDE|VERMELHO) ;; *) continue ;; esac
    case "$parte" in
      suite) [ "$audit" = "alerta" ] && AUDITORIA=alerta ;;
      provas) [ "$EXIGE_PROVAS" -eq 1 ] && [ "$lab" = "$LAB" ] || continue ;;
      *) continue ;;
    esac
    anotar "$parte" "$res" "nuvem ${quando:0:10}"
  done <<< "$linhas"
}

# Os trabalhos da última execução de PR de um workflow no commit: "nome<TAB>conclusão<TAB>passos".
trabalhos_da_ci() { # $1 workflow
  local id
  id="$(gh run list -R "$REPO_API" --workflow "$1" --commit "$COMMIT" --event pull_request --limit 1 --json databaseId --jq '.[].databaseId')" \
    || return 1
  EXECUCAO="$id"
  TRABALHOS=""
  [ -n "$id" ] || return 0
  TRABALHOS="$(gh run view "$id" -R "$REPO_API" --json jobs --jq '.jobs[] | "\(.name)\t\(.conclusion)\t\(.steps | length)"')"
}

julgar_ci() { # $1 parte, $2.. os trabalhos que ela pede
  local parte="$1" nome conclusao passos verdes=0 pedidos; shift; pedidos=$#
  for nome in "$@"; do
    IFS=$'\t' read -r _ conclusao passos < <(awk -F'\t' -v n="$nome" '$1 == n' <<< "$TRABALHOS") || continue
    if [ "$conclusao" = "success" ]; then verdes=$((verdes + 1))
    elif [ "$conclusao" = "failure" ] && [ "${passos:-0}" != "0" ]; then anotar "$parte" VERMELHO "ci execução $EXECUCAO"
    fi
  done
  [ "$verdes" -eq "$pedidos" ] && anotar "$parte" VERDE "ci execução $EXECUCAO"
  return 0
}

ler_nuvem
trabalhos_da_ci ci.yml || falha "não li a CI do commit $COMMIT"
julgar_ci suite test deploy-script
if [ "$EXIGE_PROVAS" -eq 1 ]; then
  trabalhos_da_ci prova-mysql.yml || falha "não li a prova em MySQL da CI do commit $COMMIT"
  julgar_ci provas prova-mysql
fi

da_parte() {
  if [ -n "${VERMELHO[$1]:-}" ]; then echo VERMELHO
  elif [ -n "${VERDE[$1]:-}" ]; then echo VERDE
  else echo SEM_RESULTADO
  fi
}
SUITE="$(da_parte suite)"
if [ "$EXIGE_PROVAS" -eq 1 ]; then PROVAS="$(da_parte provas)"; else PROVAS=NAO_EXIGE; fi

if [ "$ATRAS" -ne 0 ]; then RESULTADO=ATRASADO
elif [ "$SUITE" = VERMELHO ] || [ "$PROVAS" = VERMELHO ]; then RESULTADO=VERMELHO
elif [ "$SUITE" = SEM_RESULTADO ] || [ "$PROVAS" = SEM_RESULTADO ]; then RESULTADO=SEM_RESULTADO
else RESULTADO=VERDE
fi

F="-"
if [ "${#FONTES[@]}" -gt 0 ]; then F="$(printf '%s\n' "${!FONTES[@]}" | sort | paste -sd';' - | sed 's/;/; /g')"; fi
echo "PAR alvo=pr$PR commit=$COMMIT main=${MAIN:0:7} arvore_api=$ARVORE suite=$SUITE provas=$PROVAS lab=$LAB_TXT RESULTADO=$RESULTADO fonte=$F"
[ "$EXIGE_PROVAS" -eq 1 ] || echo "Provas em MySQL: o PR não muda app/, bootstrap/, config/, database/, routes/, composer.json, composer.lock, o prova-mysql.yml nem a chave. Não precisa delas."
[ "$ATRAS" -eq 0 ] || echo "O branch está atrasado em relação à main: atualize e rode de novo."
[ -z "$AUDITORIA" ] || echo "AVISO: o composer audit deu alerta. Não trava o merge (R1), mas vai na descrição do PR e no HANDOFF.md."
[ "$RESULTADO" = "VERDE" ]
