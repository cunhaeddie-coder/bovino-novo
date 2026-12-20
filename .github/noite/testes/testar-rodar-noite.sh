#!/bin/bash
# Testa o modo --simular do rodar-noite.sh com `gh` e `git` falsos: os PRs, os pares e o que roda e o que pula.
# Não sobe MySQL, não roda a suíte, não grava registro, não comenta. Uso: bash .github/noite/testes/testar-rodar-noite.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../rodar-noite.sh"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "${TMP_RAIZ:?}"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; fi; }

BIN="$TMP_RAIZ/bin"; mkdir -p "$BIN" "$TMP_RAIZ/www/bovino-novo-web"
REAL_GIT="$(command -v git)"
h() { printf '%040x' "$1"; }

cat > "$BIN/gh" <<FALSO
#!/bin/bash
case "\$1 \$2" in
  "pr list") printf '9\n7\n' ;;
  "pr view") case "\$3" in 7) echo "$(h 7) fix/a" ;; 9) echo "$(h 9) fix/b" ;; esac ;;
  "run list") : ;;
  "api repos/"*) case "\$2" in
      */actions/runs/*) : ;;
      *bovino-novo-web/commits/main) echo "$(h 50) $(h 51)" ;;
      */commits/*) echo "$(h 60) $(h 61)" ;;
    esac ;;
  *) exit 9 ;;
esac
FALSO
cat > "$BIN/git" <<FALSO
#!/bin/bash
[ "\$1" = "ls-remote" ] && exit 2
if [ "\$1" = "-C" ]; then case "\$3" in fetch|merge-tree) exit 0 ;; esac; fi
exec "$REAL_GIT" "\$@"
FALSO
chmod +x "$BIN/gh" "$BIN/git"

DADOS="$TMP_RAIZ/dados"; mkdir -p "$DADOS"
# O commit do PR 9 já tem um vermelho, com outra árvore da API.
printf '2026-12-18T01:00:00\tnoite\tpr9\t%s\t%s\tmain\t%s\t%s\tcelular\tproprias\tVERMELHO\t10\t1\t5\t3\t-\n' "$(h 9)" "$(h 99)" "$(h 98)" "$(h 97)" > "$DADOS/resultados.tsv"

SAIDA="$(PATH="$BIN:$PATH" NOITE_WWW="$TMP_RAIZ/www" NOITE_DADOS="$DADOS" bash "$SCRIPT" --simular 2>&1)"; RC=$?
diz() { case "$SAIDA" in *"$1"*) return 0 ;; *) return 1 ;; esac; }
echo "--simular"
confere "sai com 0" [ "$RC" = 0 ]
confere "diz que é simulação" diz "SIMULAÇÃO"
confere "PR 7 roda" diz "PR #7: rodar"
confere "PR 9 pula, pelo vermelho do commit" diz "PR #9: pular - o commit já tem um vermelho"
confere "o 7 vem antes do 9" bash -c "[ \"\$(printf '%s' \"\$1\" | grep -n 'PR #7' | cut -d: -f1)\" -lt \"\$(printf '%s' \"\$1\" | grep -n 'PR #9' | cut -d: -f1)\" ]" _ "$SAIDA"
confere "a main entra no fim" diz "main do site: rodar"
confere "não criou trava" [ ! -e "$DADOS/trava" ]
confere "não criou registro" [ ! -e "$DADOS/ultima-noite.md" ] && [ ! -d "$DADOS/noites" ]

echo "--pr 7"
SAIDA="$(PATH="$BIN:$PATH" NOITE_WWW="$TMP_RAIZ/www" NOITE_DADOS="$DADOS" bash "$SCRIPT" --simular --pr 7 2>&1)"
confere "só o PR 7, sem a main" bash -c "case \"\$1\" in *'PR #9'*|*'main do site'*) exit 1 ;; *'PR #7'*) exit 0 ;; esac; exit 1" _ "$SAIDA"

echo "uso errado"
PATH="$BIN:$PATH" bash "$SCRIPT" --nada > /dev/null 2>&1; RC=$?
confere "sai com 2" [ "$RC" = 2 ]

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
