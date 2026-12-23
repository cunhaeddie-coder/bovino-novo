#!/bin/bash
# Testa .github/noite/registrar-nuvem-api.sh com um `gh` falso no PATH, sem rede nem GitHub.
# Uso: bash .github/noite/testes/testar-registrar-nuvem-api.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../registrar-nuvem-api.sh"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "$TMP_RAIZ"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; echo "         saída: ${SAIDA:-}"; fi; }
h() { printf '%040x' "$1"; }

BIN="$TMP_RAIZ/bin"; mkdir -p "$BIN"
# O gh falso devolve o que o --jq já devolveria. A lista só sai se o script pedir sem as so_disparo.
cat > "$BIN/gh" <<'FALSO'
#!/bin/bash
[ -n "${GH_FALHA:-}" ] && exit 1
case "$*" in
  "pr view "*) echo "$ULTIMO" ;;
  "api repos/"*"bovino-novo/commits/main "*) printf '%040x\n' 300 ;;
  "api repos/"*"bovino-novo/compare/$(printf '%040x' 300)...$ULTIMO "*) echo "${ATRAS:-0}" ;;
  "api repos/"*"bovino-novo/commits/"*) printf '%040x\n' 800 ;;
  "api repos/"*"bovino-lab/commits/"*) printf '%040x\n' 500 ;;
  "api -H "*"bovino-lab/contents/"*"?ref=$(printf '%040x' 500) "*"select(.so_disparo != true)"*) printf '8.0.46\n1\n2\n27\n' ;;
  *) echo "gh falso: não sei $*" >&2; exit 9 ;;
esac
FALSO
chmod +x "$BIN/gh"

export ULTIMO; ULTIMO="abcdef1$(printf '%033d' 7)"
LAB="$(h 500)"; S=https://claude.ai/code/session_01abc
novo() { export NOITE_DADOS="$TMP_RAIZ/$1"; }
rodar() { SAIDA="$(PATH="$BIN:$PATH" bash "$SCRIPT" "$@" 2>&1)"; RC=$?; }
diz() { case "$SAIDA" in *"$1"*) return 0 ;; *) return 1 ;; esac; }
linhas() { if [ -f "$NOITE_DADOS/resultados-api.tsv" ]; then grep -c . "$NOITE_DADOS/resultados-api.tsv"; else echo 0; fi; }
coluna() { tail -1 "$NOITE_DADOS/resultados-api.tsv" | cut -f"$1"; }
# suite <normal> <23h30> <00h30> <pint> <deploy> <noite> <auditoria> [sessão] [commit]
suite() { rodar suite 7 "${9:-abcdef1}" "$1" "$2" "$3" "$4" "$5" "$6" "$7" 6 "${8:-$S}"; }
boa() { suite 900:0:2 899:0:3 901:0:1 passou passou passou limpa "$@"; }
# provas <passaram> <falharam> [sessão] [versão] [commit]
provas() { rodar provas 7 "${5:-abcdef1}" "$LAB" "${4:-8.0.46}" "$1" "$2" 12 "${3:-$S}"; }

echo "1. suíte verde"
novo c1; boa
confere "sai com 0" [ "$RC" = 0 ]
confere "19 colunas" [ "$(awk -F'\t' '{ print NF }' "$NOITE_DADOS/resultados-api.tsv")" = 19 ]
confere "origem, alvo e commit inteiro" [ "$(coluna 2) $(coluna 3) $(coluna 4)" = "nuvem pr7 $ULTIMO" ]
confere "a árvore, a parte e o veredito" [ "$(coluna 5) $(coluna 6) $(coluna 7)" = "$(h 800) suite VERDE" ]
confere "os três relógios" [ "$(coluna 8) $(coluna 9) $(coluna 10)" = "900:0:2 899:0:3 901:0:1" ]
confere "pint, deploy, noite, auditoria" [ "$(coluna 11) $(coluna 12) $(coluna 13) $(coluna 14)" = "passou passou passou limpa" ]
confere "a sessão" [ "$(coluna 19)" = "$S" ]
confere "o resultados.tsv do site não é tocado" [ ! -e "$NOITE_DADOS/resultados.tsv" ]

echo "2. qualquer vermelho deixa a suíte vermelha; a auditoria não"
novo c2
suite 900:0:2 899:1:2 902:0:0 passou passou passou limpa
confere "falha num relógio" [ "$(coluna 7)" = VERMELHO ]
suite 902:0:0 902:0:0 902:0:0 falhou passou passou limpa "${S}2"
confere "pint" [ "$(coluna 7)" = VERMELHO ]
suite 902:0:0 902:0:0 902:0:0 passou falhou passou limpa "${S}3"
confere "teste do deploy" [ "$(coluna 7)" = VERMELHO ]
suite 902:0:0 902:0:0 902:0:0 passou passou falhou limpa "${S}4"
confere "teste da noite" [ "$(coluna 7)" = VERMELHO ]
suite 902:0:0 902:0:0 902:0:0 passou passou passou alerta "${S}5"
confere "alerta da auditoria fica anotado, e verde" [ "$(coluna 7) $(coluna 14)" = "VERDE alerta" ]

echo "3. o que a suíte recusa, sem gravar"
novo c3
boa "$S" abcdef2
confere "outro commit" [ "$RC $(linhas)" = "1 0" ]
ATRAS=1 boa
confere "branch atrasado" [ "$RC $(linhas)" = "1 0" ]
confere "e diz por quê" diz "atrasado"
suite 900:0:2 900:0:1 900:0:2 passou passou passou limpa
confere "totais diferentes entre os relógios" [ "$RC $(linhas)" = "1 0" ]
suite 900:0:2 0:0:902 900:0:2 passou passou passou limpa
confere "relógio sem teste passado" [ "$RC $(linhas)" = "1 0" ]
suite 900:0:2 900:2 900:0:2 passou passou passou limpa
confere "relógio mal escrito" [ "$RC $(linhas)" = "2 0" ]
rodar suite 7 abcdef1 900:0:2 900:0:2 passou passou passou limpa 6 "$S"
confere "faltando um relógio" [ "$RC $(linhas)" = "2 0" ]
suite 900:0:2 900:0:2 900:0:2 passou pulado passou limpa
confere "passo sem resultado" [ "$RC $(linhas)" = "2 0" ]
boa http://exemplo
confere "sessão que não é da nuvem" [ "$RC $(linhas)" = "2 0" ]

echo "4. provas"
novo c4; provas 27,1,2 -
confere "sai com 0" [ "$RC $(linhas)" = "0 1" ]
confere "parte e veredito" [ "$(coluna 6) $(coluna 7)" = "provas VERDE" ]
confere "o laboratório e as listas" [ "$(coluna 15) $(coluna 16) $(coluna 17)" = "$LAB 27,1,2 -" ]
confere "19 colunas" [ "$(awk -F'\t' '{ print NF }' "$NOITE_DADOS/resultados-api.tsv")" = 19 ]
novo c4b; provas 1,2 27
confere "uma que falhou: VERMELHO" [ "$(coluna 7) $(coluna 17)" = "VERMELHO 27" ]

echo "5. o que as provas recusam, sem gravar"
novo c5
provas 1,2 -
confere "prova faltando" [ "$RC $(linhas)" = "1 0" ]
confere "e diz qual" diz "faltam provas"
provas 1,2,27,30 -
confere "prova que não é de todo PR" [ "$RC $(linhas)" = "1 0" ]
provas 1,2,2,27 -
confere "prova repetida" [ "$RC $(linhas)" = "1 0" ]
provas 1,2,27 27
confere "a mesma nas duas listas" [ "$RC $(linhas)" = "1 0" ]
provas 1,2,27 - "$S" 8.4.6
confere "outra versão do MySQL" [ "$RC $(linhas)" = "1 0" ]
provas 1,2,27 - "$S" 8.0.460
confere "versão que só começa igual" [ "$RC $(linhas)" = "1 0" ]
provas 1,2,27 - "$S" 8.0.46 abcdef2
confere "outro commit" [ "$RC $(linhas)" = "1 0" ]
ATRAS=2 provas 1,2,27 -
confere "branch atrasado" [ "$RC $(linhas)" = "1 0" ]
provas "1;2" -
confere "lista mal escrita" [ "$RC $(linhas)" = "2 0" ]
rodar provas 7 abcdef1 main 8.0.46 1,2,27 - 12 "$S"
confere "sem o commit do laboratório" [ "$RC $(linhas)" = "2 0" ]
rodar outra 7
confere "parte que não existe" [ "$RC $(linhas)" = "2 0" ]

echo "6. a mesma sessão em duas partes"
novo c6; boa
provas 1,2,27 -
confere "a segunda parte é recusada" [ "$RC $(linhas)" = "1 1" ]
boa
confere "e a mesma parte de novo também" [ "$RC $(linhas)" = "1 1" ]
provas 1,2,27 - "${S}2"
confere "a sessão própria entra" [ "$RC $(linhas)" = "0 2" ]

echo "7. sem resposta do GitHub"
novo c7; GH_FALHA=1 boa
confere "sai com 3" [ "$RC $(linhas)" = "3 0" ]

echo "8. sem NOITE_DADOS: o registro é o mesmo na pasta principal e num worktree"
RAIZ="$TMP_RAIZ/laragon"; PRINCIPAL="$RAIZ/www/bovino-novo"
mkdir -p "$PRINCIPAL/.github/noite"
cp "$SCRIPT" "$PRINCIPAL/.github/noite/"
(
  cd "$PRINCIPAL" && git init -q && git add . \
    && git -c user.name=teste -c user.email=teste@localhost commit -q -m base \
    && git worktree add -q --detach "$RAIZ/www/bovino-novo-wt/um"
) > /dev/null 2>&1
unset NOITE_DADOS
SAIDA="$(PATH="$BIN:$PATH" bash "$PRINCIPAL/.github/noite/registrar-nuvem-api.sh" provas 7 abcdef1 "$LAB" 8.0.46 1,2,27 - 12 "$S" 2>&1)"
SAIDA="$(PATH="$BIN:$PATH" bash "$RAIZ/www/bovino-novo-wt/um/.github/noite/registrar-nuvem-api.sh" provas 7 abcdef1 "$LAB" 8.0.46 1,2,27 - 12 "${S}2" 2>&1)"
confere "as duas em laragon/data/bovino-noite" [ "$(grep -c . "$RAIZ/data/bovino-noite/resultados-api.tsv" 2> /dev/null)" = 2 ]

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
