#!/usr/bin/env bash
# Põe no registro (resultados.tsv) o resultado de UMA parte da suíte de tela que rodou na nuvem do
# Claude Code. Produtor, 23/12/2026: a nuvem vale como a noite, com as mesmas exigências.
#
# A sessão copia os números da saída do Playwright no registro da execução, nunca do texto de resumo.
# Este script só confere e grava: quem dá o veredito é o par.sh.
#
# Uso:
#   bash .github/noite/registrar-nuvem.sh <pasta do site> <PR> <commit do site> <commit da API> \
#     <computador|celular> <produtor|proprias> <total> <passaram> <falharam> <pulados> \
#     <passou|falhou|-> <minutos> <sessão>
#
#   <total>              o N de "Running N tests"
#   <passou|falhou|->    o que deu a repetição só dos arquivos que falharam; "-" quando nada falhou
#   <sessão>             o endereço https://claude.ai/code/session_... da execução
#
# Recusa, sem gravar nada:
#   - o commit do site que não é mais o último do PR;
#   - o branch atrasado em relação à main do site: a CI e a noite testam o PR já juntado com a main, e
#     a nuvem testa o branch. Com o branch em dia, a árvore é a mesma;
#   - números que não fecham (total = passaram + falharam + pulados), ou nenhum teste passado;
#   - falha sem dizer o que deu a repetição;
#   - a mesma sessão gravada duas vezes na mesma parte.
#
# Códigos: 0 gravou; 1 recusou; 2 uso errado; 3 não deu para consultar.
set -uo pipefail

REPO_SITE="${REPO_SITE:-cunhaeddie-coder/bovino-novo-web}"
REPO_API="${REPO_API:-cunhaeddie-coder/bovino-novo}"
AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
NOITE_DADOS="${NOITE_DADOS:-$AQUI/../../../../../data/bovino-noite}"
TSV="$NOITE_DADOS/resultados.tsv"

uso() { sed -n '9,11p' "${BASH_SOURCE[0]}" >&2; exit 2; }
recusa() { echo "registrar-nuvem.sh: $*. Nada foi gravado." >&2; exit 1; }
falha() { echo "registrar-nuvem.sh: $*" >&2; exit 3; }

[ $# -eq 13 ] || uso
SITE="$1"; PR="$2"; C_SITE="$3"; C_API="$4"; PROJETO="$5"; PARTE="$6"
TOTAL="$7"; PASSARAM="$8"; FALHARAM="$9"; PULADOS="${10}"; REPETICAO="${11}"; MINUTOS="${12}"; SESSAO="${13}"

[ -d "$SITE" ] || falha "a pasta do site não existe: $SITE"
for n in "$PR" "$TOTAL" "$PASSARAM" "$FALHARAM" "$PULADOS" "$MINUTOS"; do
  [[ "$n" =~ ^(0|[1-9][0-9]*)$ ]] || { echo "Não é um número inteiro: $n" >&2; uso; }
done
for c in "$C_SITE" "$C_API"; do
  [[ "$c" =~ ^[0-9a-f]{7,40}$ ]] || { echo "Não é um commit: $c" >&2; uso; }
done
case "$PROJETO" in computador|celular) ;; *) uso ;; esac
case "$PARTE" in produtor|proprias) ;; *) uso ;; esac
case "$REPETICAO" in passou|falhou|-) ;; *) uso ;; esac
[[ "$SESSAO" =~ ^https://claude\.ai/code/session_[A-Za-z0-9]+$ ]] || { echo "Não é uma sessão: $SESSAO" >&2; uso; }

[ $((PASSARAM + FALHARAM + PULADOS)) -eq "$TOTAL" ] \
  || recusa "os números não fecham: $PASSARAM + $FALHARAM + $PULADOS não dá $TOTAL"
[ "$PASSARAM" -gt 0 ] || recusa "nenhum teste passou"
if [ "$FALHARAM" -eq 0 ]; then
  [ "$REPETICAO" = "-" ] || recusa "nada falhou, mas há uma repetição"
  RESULTADO=VERDE
else
  case "$REPETICAO" in
    passou) RESULTADO=VERDE_NA_REPETICAO ;;
    falhou) RESULTADO=VERMELHO ;;
    *) recusa "houve falha: diga se a repetição passou ou falhou" ;;
  esac
fi

commit_e_arvore() { # $1 repositório, $2 ref: "<commit> <árvore>"
  local r
  r="$(gh api "repos/$1/commits/$2" --jq '"\(.sha) \(.commit.tree.sha)"')" || return 1
  [ -n "$r" ] || return 1
  printf '%s\n' "$r"
}

INFO="$(gh pr view "$PR" -R "$REPO_SITE" --json headRefOid,headRefName --jq '[.headRefOid, .headRefName] | join(" ")')" \
  || falha "não li o PR $PR do site no GitHub"
read -r ULTIMO _ <<< "$INFO"
[ -n "$ULTIMO" ] || falha "resposta vazia para o PR $PR"
[ "${ULTIMO:0:${#C_SITE}}" = "$C_SITE" ] || recusa "o último commit do PR $PR é ${ULTIMO:0:7}, e o testado foi ${C_SITE:0:7}"

git -C "$SITE" fetch -q --no-write-fetch-head origin main "pull/$PR/head" 2> /dev/null || falha "não busquei a main e o PR na pasta do site"
read -r MAIN_SITE _ < <(commit_e_arvore "$REPO_SITE" main) || falha "não li a main do site"
rc=0; git -C "$SITE" merge-base --is-ancestor "$MAIN_SITE" "$ULTIMO" || rc=$?
[ "$rc" -le 1 ] || falha "não consegui comparar o branch com a main do site"
[ "$rc" -eq 0 ] || recusa "o branch do PR $PR está atrasado em relação à main do site: atualize e rode de novo"

read -r _ ARVORE_SITE < <(commit_e_arvore "$REPO_SITE" "$ULTIMO") || falha "não li o commit $ULTIMO do site"
read -r COMMIT_API ARVORE_API < <(commit_e_arvore "$REPO_API" "$C_API") || falha "não li o commit $C_API da API"

if [ -f "$TSV" ] && awk -F'\t' -v s="$SESSAO" -v p="$PROJETO" -v q="$PARTE" '$16 == s && $9 == p && $10 == q { a = 1 } END { exit !a }' "$TSV"; then
  recusa "essa sessão já está no registro para $PROJETO/$PARTE"
fi

mkdir -p "$NOITE_DADOS" || falha "não criei $NOITE_DADOS"
printf '%s\tnuvem\tpr%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t-\t%s\n' \
  "$(date '+%FT%T')" "$PR" "$ULTIMO" "$ARVORE_SITE" "$C_API" "$COMMIT_API" "$ARVORE_API" \
  "$PROJETO" "$PARTE" "$RESULTADO" "$((PASSARAM + FALHARAM))" "$FALHARAM" "$MINUTOS" "$SESSAO" >> "$TSV" \
  || falha "não gravei em $TSV"
echo "GRAVADO pr$PR ${ULTIMO:0:7} api=${COMMIT_API:0:7} $PROJETO/$PARTE $RESULTADO"
