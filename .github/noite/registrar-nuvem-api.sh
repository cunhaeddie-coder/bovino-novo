#!/usr/bin/env bash
# Põe no registro da API (resultados-api.tsv) o resultado de UMA parte que rodou na nuvem do Claude Code.
# Produtor, 23/12/2026: a API fica privada, e os testes dela rodam na nuvem, como a suíte de tela do site.
#
# A sessão copia os números da saída no registro da execução, nunca do texto de resumo.
# Este script só confere e grava: quem dá o veredito é o par-api.sh.
#
# Uso:
#   bash .github/noite/registrar-nuvem-api.sh suite <PR> <commit da API> \
#     <normal> <23h30> <00h30> <pint> <deploy> <noite> <auditoria> <minutos> <sessão>
#
#   <normal> <23h30> <00h30>  "passaram:falharam:pulados" de cada php artisan test: no relógio normal e com
#                             TESTE_RELOGIO "2026-12-08 02:30:00" e "2026-12-08 03:30:00". Em "pulados" entra
#                             tudo o que não passou nem falhou (skipped, incomplete, todo, risky)
#   <pint>                    passou|falhou  (vendor/bin/pint --test)
#   <deploy>                  passou|falhou  (deploy/testes/testar-atualizar.sh)
#   <noite>                   passou|falhou  (node --check do resumo-json.cjs e .github/noite/testes/testar-*.sh)
#   <auditoria>               limpa|alerta   (composer audit --locked --abandoned=report). Não muda o
#                             veredito (R1: não trava o merge); o par-api.sh avisa
#
#   bash .github/noite/registrar-nuvem-api.sh provas <PR> <commit da API> <commit do laboratório> \
#     <versão do MySQL> <passaram> <falharam> <minutos> <sessão>
#
#   <passaram> <falharam>     os números das provas, separados por vírgula ("-" quando não há nenhuma)
#
# Recusa, sem gravar nada:
#   - o commit que não é mais o último do PR;
#   - o branch atrasado em relação à main da API (vale o "strict" da proteção que o repositório privado perde);
#   - números que não fecham: na suíte, os três relógios têm de somar o mesmo total, com algum teste passado;
#     nas provas, passadas e falhas têm de ser exatamente as provas sem "so_disparo" da lista daquele commit
#     do laboratório, sem repetir;
#   - nas provas, MySQL de outra versão que a "mysql_versao_esperada" da lista;
#   - a mesma sessão gravada duas vezes.
#
# Códigos: 0 gravou; 1 recusou; 2 uso errado; 3 não deu para consultar.
set -uo pipefail

REPO_API="${REPO_API:-cunhaeddie-coder/bovino-novo}"
REPO_LAB="${REPO_LAB:-cunhaeddie-coder/bovino-lab}"
LISTA="spikes/007-concorrencia-real-mysql/ci/lista-de-provas.json"
AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# O registro fica em laragon/data/bovino-noite, ao lado da www. Sai da pasta principal da API, para dar
# no mesmo lugar rodando dela ou de um worktree.
if [ -z "${NOITE_DADOS:-}" ]; then
  COMUM="$(cd "$AQUI" && cd "$(git rev-parse --git-common-dir)" && pwd)" \
    || { echo "registrar-nuvem-api.sh: não achei a pasta da API" >&2; exit 3; }
  NOITE_DADOS="$COMUM/../../../data/bovino-noite"
fi
TSV="$NOITE_DADOS/resultados-api.tsv"

uso() { sed -n '/^# Uso:/,/^# Recusa/p' "${BASH_SOURCE[0]}" | sed '$d' >&2; exit 2; }
recusa() { echo "registrar-nuvem-api.sh: $*. Nada foi gravado." >&2; exit 1; }
falha() { echo "registrar-nuvem-api.sh: $*" >&2; exit 3; }
inteiro() { [[ "$1" =~ ^(0|[1-9][0-9]*)$ ]] || { echo "Não é um número inteiro: $1" >&2; uso; }; }
e_commit() { [[ "$1" =~ ^[0-9a-f]{7,40}$ ]] || { echo "Não é um commit: $1" >&2; uso; }; }

PARTE="${1:-}"
case "$PARTE" in
  suite) [ $# -eq 12 ] || uso
    PR="$2"; C_API="$3"; NORMAL="$4"; R2330="$5"; R0030="$6"; PINT="$7"; DEPLOY="$8"; NOITE="$9"
    AUDIT="${10}"; MINUTOS="${11}"; SESSAO="${12}" ;;
  provas) [ $# -eq 9 ] || uso
    PR="$2"; C_API="$3"; C_LAB="$4"; MYSQL="$5"; PASSARAM="$6"; FALHARAM="$7"; MINUTOS="$8"; SESSAO="$9" ;;
  *) uso ;;
esac
inteiro "$PR"; inteiro "$MINUTOS"; e_commit "$C_API"
[[ "$SESSAO" =~ ^https://claude\.ai/code/session_[A-Za-z0-9]+$ ]] || { echo "Não é uma sessão: $SESSAO" >&2; uso; }

# --- o que se confere só com os argumentos ----------------------------------------------------------
if [ "$PARTE" = "suite" ]; then
  TOTAL=""; FALHAS=0
  for relogio in "$NORMAL" "$R2330" "$R0030"; do
    [[ "$relogio" =~ ^(0|[1-9][0-9]*):(0|[1-9][0-9]*):(0|[1-9][0-9]*)$ ]] \
      || { echo "Não é passaram:falharam:pulados: $relogio" >&2; uso; }
    p="${BASH_REMATCH[1]}"; f="${BASH_REMATCH[2]}"; s="${BASH_REMATCH[3]}"
    [ "$p" -gt 0 ] || recusa "nenhum teste passou num dos relógios ($relogio)"
    [ -z "$TOTAL" ] && TOTAL=$((p + f + s))
    [ $((p + f + s)) -eq "$TOTAL" ] || recusa "os números não fecham: os três relógios têm de somar o mesmo total"
    FALHAS=$((FALHAS + f))
  done
  for v in "$PINT" "$DEPLOY" "$NOITE"; do case "$v" in passou|falhou) ;; *) uso ;; esac; done
  case "$AUDIT" in limpa|alerta) ;; *) uso ;; esac
  if [ "$FALHAS" -eq 0 ] && [ "$PINT $DEPLOY $NOITE" = "passou passou passou" ]; then RESULTADO=VERDE; else RESULTADO=VERMELHO; fi
else
  e_commit "$C_LAB"
  [[ "$MYSQL" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Não é uma versão do MySQL: $MYSQL" >&2; uso; }
  for l in "$PASSARAM" "$FALHARAM"; do
    [[ "$l" = "-" || "$l" =~ ^[1-9][0-9]*(,[1-9][0-9]*)*$ ]] || { echo "Não é uma lista de provas: $l" >&2; uso; }
  done
  if [ "$FALHARAM" = "-" ]; then RESULTADO=VERDE; else RESULTADO=VERMELHO; fi
fi

# --- o que se confere no GitHub ---------------------------------------------------------------------
ULTIMO="$(gh pr view "$PR" -R "$REPO_API" --json headRefOid --jq .headRefOid)" || falha "não li o PR $PR da API no GitHub"
[ -n "$ULTIMO" ] || falha "resposta vazia para o PR $PR"
[ "${ULTIMO:0:${#C_API}}" = "$C_API" ] || recusa "o último commit do PR $PR é ${ULTIMO:0:7}, e o testado foi ${C_API:0:7}"

MAIN="$(gh api "repos/$REPO_API/commits/main" --jq .sha)" || falha "não li a main da API"
[ -n "$MAIN" ] || falha "resposta vazia para a main da API"
ATRAS="$(gh api "repos/$REPO_API/compare/$MAIN...$ULTIMO" --jq .behind_by)" || falha "não comparei o branch com a main da API"
[[ "$ATRAS" =~ ^[0-9]+$ ]] || falha "resposta inesperada na comparação com a main: $ATRAS"
[ "$ATRAS" -eq 0 ] || recusa "o branch do PR $PR está atrasado em relação à main da API: atualize e rode de novo"
ARVORE="$(gh api "repos/$REPO_API/commits/$ULTIMO" --jq .commit.tree.sha)" || falha "não li o commit $ULTIMO da API"
[ -n "$ARVORE" ] || falha "resposta vazia para o commit $ULTIMO"

if [ "$PARTE" = "provas" ]; then
  LAB="$(gh api "repos/$REPO_LAB/commits/$C_LAB" --jq .sha)" || falha "não li o commit $C_LAB do laboratório"
  [ -n "$LAB" ] || falha "resposta vazia para o commit $C_LAB do laboratório"
  # 1ª linha: a versão do MySQL. As outras: as provas que rodam em todo PR.
  DA_LISTA="$(gh api -H "Accept: application/vnd.github.raw+json" "repos/$REPO_LAB/contents/$LISTA?ref=$LAB" \
    --jq '.mysql_versao_esperada, (.provas[] | select(.so_disparo != true) | .numero)')" \
    || falha "não li a lista de provas do laboratório em ${LAB:0:7}"
  ESPERADA="$(printf '%s\n' "$DA_LISTA" | head -1)"
  EXIGIDAS="$(printf '%s\n' "$DA_LISTA" | sed 1d | sort -n)"
  [ -n "$ESPERADA" ] && [ -n "$EXIGIDAS" ] || falha "a lista de provas veio vazia"
  case "$MYSQL." in "$ESPERADA".*) ;; *) recusa "o MySQL foi o $MYSQL, e a lista pede o $ESPERADA" ;; esac
  DITAS="$(printf '%s,%s' "$PASSARAM" "$FALHARAM" | tr ',' '\n' | grep -v '^-$' | sort -n)"
  REPETIDAS="$(printf '%s\n' "$DITAS" | uniq -d | paste -sd, -)"
  [ -z "$REPETIDAS" ] || recusa "prova repetida: $REPETIDAS"
  FALTAM=""; SOBRAM=""
  for n in $EXIGIDAS; do printf '%s\n' "$DITAS" | grep -qx "$n" || FALTAM="${FALTAM:+$FALTAM,}$n"; done
  for n in $DITAS; do printf '%s\n' "$EXIGIDAS" | grep -qx "$n" || SOBRAM="${SOBRAM:+$SOBRAM,}$n"; done
  [ -z "$FALTAM" ] || recusa "faltam provas da lista do laboratório ${LAB:0:7}: $FALTAM"
  [ -z "$SOBRAM" ] || recusa "essas provas não são das que rodam em todo PR no laboratório ${LAB:0:7}: $SOBRAM"
fi

if [ -f "$TSV" ] && awk -F'\t' -v s="$SESSAO" '$19 == s { a = 1 } END { exit !a }' "$TSV"; then
  recusa "essa sessão já está no registro: cada parte tem a sua"
fi

# Colunas: 1 quando, 2 origem, 3 alvo, 4 commit do PR, 5 árvore, 6 parte, 7 resultado, 8 relógio normal,
# 9 23h30, 10 00h30, 11 pint, 12 deploy, 13 noite, 14 auditoria, 15 commit do laboratório, 16 provas que
# passaram, 17 que falharam, 18 minutos, 19 sessão. O que não é da parte vai como "-".
if [ "$PARTE" = "suite" ]; then
  MEIO=("$NORMAL" "$R2330" "$R0030" "$PINT" "$DEPLOY" "$NOITE" "$AUDIT" - - -)
else
  MEIO=(- - - - - - - "$LAB" "$PASSARAM" "$FALHARAM")
fi
mkdir -p "$NOITE_DADOS" || falha "não criei $NOITE_DADOS"
( IFS=$'\t'
  printf '%s\n' "$(date '+%FT%T')"$'\t'nuvem$'\t'"pr$PR"$'\t'"$ULTIMO"$'\t'"$ARVORE"$'\t'"$PARTE"$'\t'"$RESULTADO"$'\t'"${MEIO[*]}"$'\t'"$MINUTOS"$'\t'"$SESSAO"
) >> "$TSV" || falha "não gravei em $TSV"
echo "GRAVADO pr$PR ${ULTIMO:0:7} $PARTE $RESULTADO"
