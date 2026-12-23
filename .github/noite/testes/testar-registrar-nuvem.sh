#!/bin/bash
# Testa .github/noite/registrar-nuvem.sh com `gh` e `git` falsos no PATH, sem rede nem GitHub.
# Uso: bash .github/noite/testes/testar-registrar-nuvem.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../registrar-nuvem.sh"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "$TMP_RAIZ"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; fi; }
h() { printf '%040x' "$1"; }

BIN="$TMP_RAIZ/bin"; mkdir -p "$BIN"
cat > "$BIN/gh" <<'FALSO'
#!/bin/bash
[ -n "${GH_FALHA:-}" ] && exit 1
case "$1 $2" in
  "pr view") echo "$ULTIMO fix/x" ;;
  "api repos/"*bovino-novo-web/commits/main) echo "$(printf '%040x' 300) $(printf '%040x' 901)" ;;
  "api repos/"*bovino-novo-web/commits/*) echo "${2##*/} $(printf '%040x' 900)" ;;
  "api repos/"*bovino-novo/commits/*) echo "$(printf '%040x' 200) $(printf '%040x' 800)" ;;
  *) exit 9 ;;
esac
FALSO
cat > "$BIN/git" <<'FALSO'
#!/bin/bash
[ "$1" = "-C" ] && shift 2
case "$1" in
  fetch) exit "${FETCH_RC:-0}" ;;
  merge-base) exit "${BASE_RC:-0}" ;;
esac
exit 9
FALSO
chmod +x "$BIN/gh" "$BIN/git"

export ULTIMO; ULTIMO="abcdef1$(printf '%033d' 7)"
API="$(h 200)"; S=https://claude.ai/code/session_01abc
novo() { export NOITE_DADOS="$TMP_RAIZ/$1"; }
rodar() { SAIDA="$(PATH="$BIN:$PATH" bash "$SCRIPT" "$TMP_RAIZ" "$@" 2>&1)"; RC=$?; }
diz() { case "$SAIDA" in *"$1"*) return 0 ;; *) return 1 ;; esac; }
linhas() { if [ -f "$NOITE_DADOS/resultados.tsv" ]; then grep -c . "$NOITE_DADOS/resultados.tsv"; else echo 0; fi; }
coluna() { tail -1 "$NOITE_DADOS/resultados.tsv" | cut -f"$1"; }

echo "1. parte verde"
novo c1; rodar 7 abcdef1 "$API" computador produtor 178 171 0 7 - 9 "$S"
confere "sai com 0" [ "$RC" = 0 ]
confere "16 colunas" [ "$(awk -F'\t' '{ print NF }' "$NOITE_DADOS/resultados.tsv")" = 16 ]
confere "origem, alvo e commit inteiro" [ "$(coluna 2) $(coluna 3) $(coluna 4)" = "nuvem pr7 $ULTIMO" ]
confere "as duas árvores" [ "$(coluna 5) $(coluna 8)" = "$(h 900) $(h 800)" ]
confere "VERDE, 171 testes, 0 falhas" [ "$(coluna 11) $(coluna 12) $(coluna 13)" = "VERDE 171 0" ]
confere "a sessão" [ "$(coluna 16)" = "$S" ]

echo "2. falha que passou ao repetir, e falha que ficou"
novo c2; rodar 7 abcdef1 "$API" celular produtor 178 167 1 10 passou 17 "$S"
confere "VERDE_NA_REPETICAO, 168 testes" [ "$(coluna 11) $(coluna 12) $(coluna 13)" = "VERDE_NA_REPETICAO 168 1" ]
rodar 7 abcdef1 "$API" celular proprias 167 163 2 2 falhou 16 "${S}2"
confere "VERMELHO" [ "$(coluna 11)" = VERMELHO ]

echo "3. o que ele recusa, sem gravar"
novo c3
rodar 7 abcdef2 "$API" celular produtor 178 171 0 7 - 9 "$S"
confere "outro commit" [ "$RC $(linhas)" = "1 0" ]
BASE_RC=1 rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 "$S"
confere "branch atrasado" [ "$RC $(linhas)" = "1 0" ]
confere "e diz por quê" diz "atrasado"
rodar 7 abcdef1 "$API" celular produtor 178 160 0 7 - 9 "$S"
confere "números que não fecham" [ "$RC $(linhas)" = "1 0" ]
rodar 7 abcdef1 "$API" celular produtor 7 0 0 7 - 9 "$S"
confere "nenhum passou" [ "$RC $(linhas)" = "1 0" ]
rodar 7 abcdef1 "$API" celular produtor 178 167 1 10 - 17 "$S"
confere "falha sem a repetição" [ "$RC $(linhas)" = "1 0" ]
rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 passou 9 "$S"
confere "repetição sem falha" [ "$RC $(linhas)" = "1 0" ]
rodar 7 abcdef1 "$API" celular outra 178 171 0 7 - 9 "$S"
confere "parte que não existe" [ "$RC $(linhas)" = "2 0" ]
rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 http://exemplo
confere "sessão que não é da nuvem" [ "$RC $(linhas)" = "2 0" ]

echo "4. a mesma sessão duas vezes"
novo c4; rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 "$S"
rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 "$S"
confere "a segunda é recusada" [ "$RC $(linhas)" = "1 1" ]
rodar 7 abcdef1 "$API" computador proprias 167 160 0 7 - 16 "$S"
confere "e também em outra parte" [ "$RC $(linhas)" = "1 1" ]
rodar 7 abcdef1 "$API" computador proprias 167 160 0 7 - 16 "${S}2"
confere "a sessão própria da outra parte entra" [ "$RC $(linhas)" = "0 2" ]

echo "5. sem resposta do GitHub ou da pasta do site"
novo c5; GH_FALHA=1 rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 "$S"
confere "GitHub: sai com 3" [ "$RC $(linhas)" = "3 0" ]
FETCH_RC=1 rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 "$S"
confere "fetch: sai com 3" [ "$RC $(linhas)" = "3 0" ]
BASE_RC=128 rodar 7 abcdef1 "$API" celular produtor 178 171 0 7 - 9 "$S"
confere "comparação: sai com 3" [ "$RC $(linhas)" = "3 0" ]

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
