#!/usr/bin/env bash
# O par de um PR do site (ou da main do site): o commit do site mais a árvore da API que o B0 usaria.
# CI menos vezes, DCIM2 e DCIM3 (produtor, 19/12/2026).
#
# A suíte de tela só lê duas árvores: a do site e a da API. Com as mesmas duas árvores, o teste é o
# mesmo. O squash troca o commit, mas a árvore fica. Este script diz o par de agora e se esse par já
# tem resultado nas quatro partes (computador e celular, cada um em produtor e proprias), seja na CI
# (artefatos do ci.yml do site), seja no registro da rodada da noite (resultados.tsv), onde a nuvem
# também grava (registrar-nuvem.sh).
#
# Uso:
#   bash .github/noite/par.sh <pasta do site> <número do PR>|main [--commit-vermelho]
#
# Saída, uma linha:
#   PAR alvo=<prN|main> commit=<sha> api=<ref>@<commit7> arvore_api=<árvore> [arvore_site=<árvore>, só na main]
#       RESULTADO=<VERDE|VERDE_NA_REPETICAO|VERMELHO|SEM_RESULTADO|CONFLITO> fonte=<de onde veio>
# Sai com 0 só no VERDE. VERDE_NA_REPETICAO não é verde: a sessão acha a causa antes (DCIM6).
#
# Com --commit-vermelho, a pergunta é outra: o commit tem algum vermelho, com qualquer árvore da API?
#   COMMIT_VERMELHO alvo=<...> commit=<sha> vermelho=<sim|nao> fonte=<...>
# Sai com 0 se tem vermelho (a rodada da noite pula o PR e espera o conserto), 1 se não tem.
#
# Códigos: 0 como acima; 1 resposta "não"; 2 uso errado; 3 não deu para consultar (nunca chuta).
#
# O que vale como resultado:
#   - CI: artefato e2e-<árvore do site>-<árvore da API>-<projeto>-<parte>-<verde|vermelho>, não vencido,
#     de uma execução do ci.yml cujo commit é o do PR (na main: qualquer execução da main, e a árvore
#     do site é a da main). O nome é o da DCIM2: o ci.yml do site e este script dividem o formato.
#   - Noite: linha do resultados.tsv (DCIM9) com o mesmo commit do PR (na main: a mesma árvore do
#     site) e a mesma árvore da API. Colunas: 1 quando, 2 origem (noite|nuvem), 3 alvo (pr<N>|main), 4 commit do PR,
#     5 árvore do site testada, 6 ref da API, 7 commit da API, 8 árvore da API, 9 projeto, 10 parte,
#     11 resultado, 12 testes, 13 falhas, 14 minutos, 15 teste mais longo, 16 pasta dos rastros.
#   - Por parte, vermelho vale mais que verde na repetição, que vale mais que verde.
#   - O merge com a main do site só entra para dizer CONFLITO, e só quando não há resultado.
#
# Variáveis (para teste e para o PC): NOITE_DADOS (a pasta do registro), REPO_SITE, REPO_API.
set -uo pipefail

REPO_SITE="${REPO_SITE:-cunhaeddie-coder/bovino-novo-web}"
REPO_API="${REPO_API:-cunhaeddie-coder/bovino-novo}"
AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
NOITE_DADOS="${NOITE_DADOS:-$AQUI/../../../../../data/bovino-noite}"
TSV="$NOITE_DADOS/resultados.tsv"

PARTES=(computador/produtor computador/proprias celular/produtor celular/proprias)

uso() { echo "Uso: bash par.sh <pasta do site> <número do PR>|main [--commit-vermelho]" >&2; exit 2; }
falha() { echo "par.sh: $*" >&2; exit 3; }

[ $# -ge 2 ] && [ $# -le 3 ] || uso
SITE="$1"; ALVO="$2"; SO_VERMELHO=0
if [ $# -eq 3 ]; then [ "$3" = "--commit-vermelho" ] || uso; SO_VERMELHO=1; fi
if [ "$ALVO" != "main" ]; then
  case "$ALVO" in ''|*[!0-9]*) uso ;; esac
fi
[ -d "$SITE" ] || falha "a pasta do site não existe: $SITE"

# O commit e a árvore de uma ref de um repositório do GitHub: "<commit> <árvore>".
commit_e_arvore() { # $1 repositório, $2 ref
  local r
  r="$(gh api "repos/$1/commits/$2" --jq '"\(.sha) \(.commit.tree.sha)"')" || return 1
  [ -n "$r" ] || return 1
  printf '%s\n' "$r"
}

# --- o alvo ---------------------------------------------------------------------------------------
ARVORE_SITE=""
if [ "$ALVO" = "main" ]; then
  ROTULO="main"
  read -r COMMIT ARVORE_SITE < <(commit_e_arvore "$REPO_SITE" main) || falha "não li a main do site no GitHub"
  RAMO_SITE=main
else
  ROTULO="pr$ALVO"
  INFO="$(gh pr view "$ALVO" -R "$REPO_SITE" --json headRefOid,headRefName --jq '[.headRefOid, .headRefName] | join(" ")')" \
    || falha "não li o PR $ALVO do site no GitHub"
  read -r COMMIT RAMO_SITE <<< "$INFO"
  [ -n "$COMMIT" ] && [ -n "$RAMO_SITE" ] || falha "resposta vazia para o PR $ALVO"
fi

# --- a árvore da API que o B0 usaria: o branch de mesmo nome; senão, a main ------------------------
RAMO_API=main
if [ "$ALVO" != "main" ]; then
  codigo=0
  git ls-remote --exit-code --heads "https://github.com/$REPO_API.git" "refs/heads/$RAMO_SITE" > /dev/null || codigo=$?
  if [ "$codigo" -eq 0 ]; then
    RAMO_API="$RAMO_SITE"
  elif [ "$codigo" -ne 2 ]; then
    falha "erro ao consultar a API (git ls-remote saiu com $codigo)"
  fi
fi
read -r COMMIT_API ARVORE_API < <(commit_e_arvore "$REPO_API" "$RAMO_API") || falha "não li a ref $RAMO_API da API no GitHub"
API_TXT="$RAMO_API@${COMMIT_API:0:7}"

# --- os resultados ----------------------------------------------------------------------------------
declare -A MELHOR=()      # parte -> 1 verde, 2 verde na repetição, 3 vermelho
declare -A FONTES=()      # texto da fonte -> 1
TEM_VERMELHO=0            # algum vermelho do commit, com qualquer árvore da API
declare -A VERMELHO_QUALQUER=()

peso() { case "$1" in verde|VERDE) echo 1 ;; repeticao|VERDE_NA_REPETICAO) echo 2 ;; vermelho|VERMELHO) echo 3 ;; *) echo 0 ;; esac; }

anotar() { # $1 parte (projeto/parte), $2 peso, $3 fonte
  local atual="${MELHOR[$1]:-0}"
  [ "$2" -gt "$atual" ] && MELHOR[$1]="$2"
  FONTES[$3]=1
}

ler_ci() {
  local execs ids id arts nome vencido criado
  if [ "$ALVO" = "main" ]; then
    execs="$(gh run list -R "$REPO_SITE" --workflow ci.yml --branch main --limit 30 --json databaseId --jq '.[].databaseId')" \
      || falha "não li as execuções da main do site"
  else
    execs="$(gh run list -R "$REPO_SITE" --workflow ci.yml --commit "$COMMIT" --limit 50 --json databaseId --jq '.[].databaseId')" \
      || falha "não li as execuções do commit $COMMIT"
  fi
  while read -r id; do
    [ -n "$id" ] || continue
    arts="$(gh api "repos/$REPO_SITE/actions/runs/$id/artifacts" --jq '.artifacts[] | [.name, (.expired|tostring), .created_at] | @tsv')" \
      || falha "não li os artefatos da execução $id"
    while IFS=$'\t' read -r nome vencido criado; do
      [[ "$nome" =~ ^e2e-([0-9a-f]{40})-([0-9a-f]{40})-(computador|celular)-(produtor|proprias)-(verde|vermelho)$ ]] || continue
      [ "$vencido" = "true" ] && continue
      local a_site="${BASH_REMATCH[1]}" a_api="${BASH_REMATCH[2]}" parte="${BASH_REMATCH[3]}/${BASH_REMATCH[4]}" cor="${BASH_REMATCH[5]}"
      if [ "$ALVO" = "main" ] && [ "$a_site" != "$ARVORE_SITE" ]; then continue; fi
      if [ "$cor" = "vermelho" ]; then
        TEM_VERMELHO=1; VERMELHO_QUALQUER["ci execução $id"]=1
      fi
      [ "$a_api" = "$ARVORE_API" ] || continue
      anotar "$parte" "$(peso "$cor")" "ci execução $id"
    done <<< "$arts"
  done <<< "$execs"
}

ler_noite() {
  [ -f "$TSV" ] || return 0
  local quando origem alvo_l arvore_api projeto parte res linhas
  # Colunas não vazias (rodar-noite.sh grava "-" no que não tem): o awk não depende do IFS.
  if [ "$ALVO" = "main" ]; then
    linhas="$(awk -F'\t' -v s="$ARVORE_SITE" -v a="$ARVORE_API" '$3 == "main" && $5 == s { print $1 "|" $2 "|" $8 "|" $9 "|" $10 "|" $11 }' "$TSV")"
  else
    linhas="$(awk -F'\t' -v c="$COMMIT" '$4 == c { print $1 "|" $2 "|" $8 "|" $9 "|" $10 "|" $11 }' "$TSV")"
  fi
  while IFS='|' read -r quando origem arvore_api projeto parte res; do
    [ -n "$quando" ] || continue
    [ "$(peso "$res")" -gt 0 ] || continue
    local fonte="$origem ${quando:0:10}"
    if [ "$res" = "VERMELHO" ]; then TEM_VERMELHO=1; VERMELHO_QUALQUER["$fonte"]=1; fi
    [ "$arvore_api" = "$ARVORE_API" ] || continue
    anotar "$projeto/$parte" "$(peso "$res")" "$fonte"
  done <<< "$linhas"
}

ler_ci
ler_noite

juntar() { # imprime as chaves de um array associativo, em ordem, separadas por "; "
  local -n arr="$1"; local k out=""
  while IFS= read -r k; do
    [ -n "$k" ] && out="${out:+$out; }$k"
  done < <(printf '%s\n' "${!arr[@]}" | sort)
  printf '%s' "$out"
}

if [ "$SO_VERMELHO" -eq 1 ]; then
  if [ "$TEM_VERMELHO" -eq 1 ]; then SIM=sim; F="$(juntar VERMELHO_QUALQUER)"; else SIM=nao; F="-"; fi
  echo "COMMIT_VERMELHO alvo=$ROTULO commit=$COMMIT vermelho=$SIM fonte=$F"
  [ "$SIM" = sim ]; exit $?
fi

# --- o resultado do par ------------------------------------------------------------------------------
FALTA=0; PESO_MAX=0
for p in "${PARTES[@]}"; do
  v="${MELHOR[$p]:-0}"
  [ "$v" -eq 0 ] && FALTA=1
  [ "$v" -gt "$PESO_MAX" ] && PESO_MAX="$v"
done
if [ "$PESO_MAX" -eq 3 ]; then RESULTADO=VERMELHO
elif [ "$FALTA" -eq 1 ]; then RESULTADO=SEM_RESULTADO
elif [ "$PESO_MAX" -eq 2 ]; then RESULTADO=VERDE_NA_REPETICAO
else RESULTADO=VERDE
fi

# Sem resultado e com o merge conflitando com a main do site: CONFLITO (DCIM6). Só para PR.
if [ "$RESULTADO" = "SEM_RESULTADO" ] && [ "$ALVO" != "main" ]; then
  if git -C "$SITE" fetch -q --no-write-fetch-head origin main "pull/$ALVO/head" 2> /dev/null; then
    rc=0
    git -C "$SITE" merge-tree --write-tree origin/main "$COMMIT" > /dev/null 2>&1 || rc=$?
    if [ "$rc" -eq 1 ]; then RESULTADO=CONFLITO
    elif [ "$rc" -ne 0 ]; then echo "par.sh: o merge-tree falhou (código $rc); não digo CONFLITO." >&2
    fi
  else
    echo "par.sh: não consegui buscar a main e o PR na pasta do site; não confiro o conflito." >&2
  fi
fi

F="$(juntar FONTES)"; [ -n "$F" ] || F="-"
EXTRA=""; [ "$ALVO" = "main" ] && EXTRA=" arvore_site=$ARVORE_SITE"
echo "PAR alvo=$ROTULO commit=$COMMIT api=$API_TXT arvore_api=$ARVORE_API$EXTRA RESULTADO=$RESULTADO fonte=$F"
[ "$RESULTADO" = "VERDE" ]
