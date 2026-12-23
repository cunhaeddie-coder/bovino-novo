#!/bin/bash
# Testa .github/noite/par.sh com `gh` e `git` falsos no PATH, sem rede nem GitHub.
# Uso: bash .github/noite/testes/testar-par.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../par.sh"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "$TMP_RAIZ"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; fi; }

# Um sha ou uma árvore de 40 caracteres hexadecimais, por número.
h() { printf '%040x' "$1"; }

BIN="$TMP_RAIZ/bin"; mkdir -p "$BIN"
# O gh falso lê os arquivos da pasta $FALSO (um por consulta) e devolve o que o --jq já devolveria.
cat > "$BIN/gh" <<'FALSO'
#!/bin/bash
[ -n "${GH_FALHA:-}" ] && { echo "gh falso: falha pedida" >&2; exit 1; }
case "$1 $2" in
  "pr view") cat "$FALSO/pr-$3" ;;
  "run list")
    ant=""
    for a in "$@"; do
      if [ "$ant" = "--commit" ]; then cat "$FALSO/runs-$a" 2> /dev/null; exit 0; fi
      if [ "$ant" = "--branch" ]; then cat "$FALSO/runs-main" 2> /dev/null; exit 0; fi
      ant="$a"
    done ;;
  "api repos/"*)
    caminho="$2"
    case "$caminho" in
      */actions/runs/*/artifacts) id="${caminho#*/runs/}"; id="${id%/artifacts}"; cat "$FALSO/arts-$id" 2> /dev/null ;;
      */commits/*) ref="${caminho#*/commits/}"; pre=""; case "$caminho" in *bovino-novo-web*) pre="site-" ;; esac; cat "$FALSO/commit-$pre${ref//\//_}" ;;
    esac ;;
  *) echo "gh falso: não sei $*" >&2; exit 9 ;;
esac
FALSO
cat > "$BIN/git" <<'FALSO'
#!/bin/bash
if [ "$1" = "ls-remote" ]; then
  ramo="${@: -1}"; ramo="${ramo#refs/heads/}"
  [ -f "$FALSO/ramo-${ramo//\//_}" ] && exit 0
  exit "${LS_RC:-2}"
fi
[ "$1" = "-C" ] && shift 2
case "$1" in
  fetch) exit "${FETCH_RC:-0}" ;;
  merge-tree) exit "${MERGE_RC:-0}" ;;
esac
echo "git falso: não sei $*" >&2; exit 9
FALSO
chmod +x "$BIN/gh" "$BIN/git"

SITE_ARV=$(h 900); API_ARV=$(h 800); API_VELHA=$(h 801)
COMMIT=$(h 100)

# Cenário: o PR 7 do site (branch fix/x); a API tem a main e, com "com-ramo", o branch fix/x.
preparar() { # $1 com-ramo|sem-ramo, $2 nome
    FALSO="$TMP_RAIZ/$2"; mkdir -p "$FALSO"
    export FALSO NOITE_DADOS="$FALSO/dados"; mkdir -p "$NOITE_DADOS"
    echo "$COMMIT fix/x" > "$FALSO/pr-7"
    echo "$(h 200) $API_ARV" > "$FALSO/commit-main"
    echo "$(h 201) $API_ARV" > "$FALSO/commit-fix_x"
    if [ "$1" = "com-ramo" ]; then : > "$FALSO/ramo-fix_x"; fi
    : > "$FALSO/runs-$COMMIT"
}

artefato() { # $1 execução, $2 árvore site, $3 árvore API, $4 projeto-parte, $5 cor, [$6 vencido]
    printf 'e2e-%s-%s-%s-%s\t%s\t2026-12-19T10:00:00Z\n' "$2" "$3" "$4" "$5" "${6:-false}" >> "$FALSO/arts-$1"
}
execucao() { echo "$2" >> "$FALSO/runs-$1"; }
quatro() { # $1 execução, $2 árvore API, $3 cor
    artefato "$1" "$SITE_ARV" "$2" computador-produtor "$3"
    artefato "$1" "$SITE_ARV" "$2" computador-proprias "$3"
    artefato "$1" "$SITE_ARV" "$2" celular-produtor "$3"
    artefato "$1" "$SITE_ARV" "$2" celular-proprias "$3"
}
linha_noite() { # $1 quando, $2 alvo, $3 commit, $4 árvore API, $5 projeto, $6 parte, $7 resultado, [$8 origem]
    printf '%s\t%s\t%s\t%s\t%s\tmain\t%s\t%s\t%s\t%s\t%s\t10\t0\t5\t3.1s\t-\n' "$1" "${8:-noite}" "$2" "$3" "$SITE_ARV" "$(h 200)" "$4" "$5" "$6" "$7" >> "$NOITE_DADOS/resultados.tsv"
}

rodar() { SAIDA="$(PATH="$BIN:$PATH" bash "$SCRIPT" "$TMP_RAIZ" "$@" 2>&1)"; RC=$?; }
diz() { case "$SAIDA" in *"$1"*) return 0 ;; *) return 1 ;; esac; }

echo "1. CI verde no par"
preparar sem-ramo c1; execucao "$COMMIT" 100; quatro 100 "$API_ARV" verde
rodar 7
confere "sai com 0" [ "$RC" = 0 ]
confere "RESULTADO=VERDE" diz "RESULTADO=VERDE"
confere "diz o commit e a API da main" diz "commit=$COMMIT api=main@$(h 200 | cut -c1-7) arvore_api=$API_ARV"
confere "a fonte é a execução" diz "fonte=ci execução 100"

echo "2. CI verde, mas com uma árvore da API velha"
preparar sem-ramo c2; execucao "$COMMIT" 100; quatro 100 "$API_VELHA" verde
rodar 7
confere "sai com erro" [ "$RC" = 1 ]
confere "SEM_RESULTADO" diz "RESULTADO=SEM_RESULTADO"

echo "3. noite com VERDE_NA_REPETICAO não é verde"
preparar sem-ramo c3
linha_noite 2026-12-19T01:10:00 pr7 "$COMMIT" "$API_ARV" computador produtor VERDE
linha_noite 2026-12-19T01:40:00 pr7 "$COMMIT" "$API_ARV" computador proprias VERDE_NA_REPETICAO
linha_noite 2026-12-19T01:20:00 pr7 "$COMMIT" "$API_ARV" celular produtor VERDE
linha_noite 2026-12-19T01:50:00 pr7 "$COMMIT" "$API_ARV" celular proprias VERDE
rodar 7
confere "sai com erro" [ "$RC" = 1 ]
confere "VERDE_NA_REPETICAO" diz "RESULTADO=VERDE_NA_REPETICAO"
confere "a fonte é a noite" diz "fonte=noite 2026-12-19"

echo "4. duas partes na CI e duas na noite: verde, com as duas fontes"
preparar sem-ramo c4; execucao "$COMMIT" 100
artefato 100 "$SITE_ARV" "$API_ARV" computador-produtor verde
artefato 100 "$SITE_ARV" "$API_ARV" computador-proprias verde
linha_noite 2026-12-19T01:20:00 pr7 "$COMMIT" "$API_ARV" celular produtor VERDE
linha_noite 2026-12-19T01:50:00 pr7 "$COMMIT" "$API_ARV" celular proprias VERDE
rodar 7
confere "sai com 0" [ "$RC" = 0 ]
confere "as duas fontes" diz "fonte=ci execução 100; noite 2026-12-19"

echo "5. uma parte vermelha"
preparar sem-ramo c5; execucao "$COMMIT" 100
artefato 100 "$SITE_ARV" "$API_ARV" computador-produtor verde
artefato 100 "$SITE_ARV" "$API_ARV" computador-proprias vermelho
rodar 7
confere "sai com erro" [ "$RC" = 1 ]
confere "VERMELHO, mesmo com partes faltando" diz "RESULTADO=VERMELHO"

echo "6. artefato vencido não conta"
preparar sem-ramo c6; execucao "$COMMIT" 100
artefato 100 "$SITE_ARV" "$API_ARV" computador-produtor verde
artefato 100 "$SITE_ARV" "$API_ARV" computador-proprias verde
artefato 100 "$SITE_ARV" "$API_ARV" celular-produtor verde
artefato 100 "$SITE_ARV" "$API_ARV" celular-proprias verde true
rodar 7
confere "SEM_RESULTADO" diz "RESULTADO=SEM_RESULTADO"

echo "7. uma parte que falta"
preparar sem-ramo c7; execucao "$COMMIT" 100
artefato 100 "$SITE_ARV" "$API_ARV" computador-produtor verde
artefato 100 "$SITE_ARV" "$API_ARV" computador-proprias verde
artefato 100 "$SITE_ARV" "$API_ARV" celular-produtor verde
rodar 7
confere "SEM_RESULTADO" diz "RESULTADO=SEM_RESULTADO"

echo "8. conflito com a main do site"
preparar sem-ramo c8
MERGE_RC=1 rodar 7
confere "CONFLITO sem resultado" diz "RESULTADO=CONFLITO"
MERGE_RC=0 rodar 7
confere "merge limpo: SEM_RESULTADO" diz "RESULTADO=SEM_RESULTADO"
MERGE_RC=2 rodar 7
confere "erro do merge-tree não vira CONFLITO" diz "RESULTADO=SEM_RESULTADO"
execucao "$COMMIT" 100; quatro 100 "$API_ARV" verde
MERGE_RC=1 rodar 7
confere "com resultado, o conflito não entra" diz "RESULTADO=VERDE"

echo "9. o B0: o branch da API de mesmo nome"
preparar com-ramo c9
rodar 7
confere "usa o branch" diz "api=fix/x@$(h 201 | cut -c1-7)"
preparar sem-ramo c9b
rodar 7
confere "sem branch, usa a main" diz "api=main@"
LS_RC=128 rodar 7
confere "erro do ls-remote para tudo" [ "$RC" = 3 ]

echo "10. --commit-vermelho"
preparar sem-ramo c10; execucao "$COMMIT" 100
artefato 100 "$SITE_ARV" "$API_VELHA" celular-proprias vermelho
rodar 7 --commit-vermelho
confere "vermelho com outra árvore da API: sai com 0" [ "$RC" = 0 ]
confere "diz sim" diz "vermelho=sim"
preparar sem-ramo c10b; execucao "$COMMIT" 100; quatro 100 "$API_ARV" verde
rodar 7 --commit-vermelho
confere "sem vermelho: sai com 1" [ "$RC" = 1 ]
confere "diz nao" diz "vermelho=nao"
preparar sem-ramo c10c
linha_noite 2026-12-19T01:10:00 pr7 "$COMMIT" "$API_VELHA" celular proprias VERMELHO
rodar 7 --commit-vermelho
confere "vermelho da noite também vale" diz "vermelho=sim"

echo "11. a main do site"
preparar sem-ramo c11
echo "$(h 300) $SITE_ARV" > "$FALSO/commit-site-main"
execucao main 55
quatro 55 "$API_ARV" verde
artefato 55 "$(h 901)" "$API_ARV" celular-proprias vermelho   # outra árvore do site: não conta
rodar main
confere "VERDE na main" diz "RESULTADO=VERDE"
confere "traz a árvore do site" diz "arvore_site=$SITE_ARV"

echo "12. o GitHub não responde"
preparar sem-ramo c12
GH_FALHA=1 rodar 7
confere "sai com 3, sem chutar" [ "$RC" = 3 ]

echo "14. a nuvem no registro vale como a noite, e a fonte diz de onde veio"
preparar sem-ramo c14
linha_noite 2026-12-23T12:35:00 pr7 "$COMMIT" "$API_ARV" computador produtor VERDE nuvem
linha_noite 2026-12-23T12:36:00 pr7 "$COMMIT" "$API_ARV" computador proprias VERDE nuvem
linha_noite 2026-12-23T12:37:00 pr7 "$COMMIT" "$API_ARV" celular produtor VERDE nuvem
rodar 7
confere "com três partes, ainda não" diz "RESULTADO=SEM_RESULTADO"
linha_noite 2026-12-23T12:38:00 pr7 "$COMMIT" "$API_ARV" celular proprias VERDE nuvem
rodar 7
confere "com as quatro, VERDE" diz "RESULTADO=VERDE"
confere "a fonte é a nuvem" diz "fonte=nuvem 2026-12-23"
linha_noite 2026-12-23T13:00:00 pr7 "$COMMIT" "$API_ARV" celular proprias VERMELHO noite
rodar 7
confere "o vermelho da noite vence o verde da nuvem" diz "RESULTADO=VERMELHO"

echo "13. uso errado"
PATH="$BIN:$PATH" bash "$SCRIPT" "$TMP_RAIZ" > /dev/null 2>&1; RC=$?
confere "sai com 2" [ "$RC" = 2 ]

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
