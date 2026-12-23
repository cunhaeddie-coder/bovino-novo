#!/bin/bash
# Testa .github/noite/par-api.sh com um `gh` falso no PATH, sem rede nem GitHub.
# Uso: bash .github/noite/testes/testar-par-api.sh
set -uo pipefail

AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$AQUI/../par-api.sh"
FALHAS=0
TMP_RAIZ=$(mktemp -d)
trap 'rm -rf "$TMP_RAIZ"' EXIT

ok()   { echo "  ok   - $1"; }
erro() { echo "  FALHA - $1"; FALHAS=$((FALHAS + 1)); }
confere() { local d="$1"; shift; if "$@"; then ok "$d"; else erro "$d"; echo "         saída: ${SAIDA:-}"; fi; }
h() { printf '%040x' "$1"; }

BIN="$TMP_RAIZ/bin"; mkdir -p "$BIN"
# O gh falso lê os arquivos da pasta $FALSO e devolve o que o --jq já devolveria.
cat > "$BIN/gh" <<'FALSO'
#!/bin/bash
[ -n "${GH_FALHA:-}" ] && exit 1
case "$*" in
  "pr view "*) cat "$FALSO/pr" ;;
  "api repos/"*"bovino-novo/commits/main "*) printf '%040x\n' 300 ;;
  "api repos/"*"bovino-novo/compare/"*) cat "$FALSO/atras" ;;
  "api repos/"*"bovino-novo/commits/"*) printf '%040x\n' 800 ;;
  "api --paginate repos/"*"/pulls/7/files "*) cat "$FALSO/arquivos" ;;
  "api repos/"*"bovino-lab/git/matching-refs/heads/"*) [ -n "${LAB_FALHA:-}" ] && exit 1; cat "$FALSO/refs-lab" ;;
  "api repos/"*"bovino-lab/commits/main "*) printf '%040x\n' 500 ;;
  "run list "*"--event pull_request"*)
    case "$*" in *"--workflow ci.yml "*) cat "$FALSO/run-ci" ;; *"--workflow prova-mysql.yml "*) cat "$FALSO/run-prova" ;; esac ;;
  "run view "*) cat "$FALSO/jobs-$3" ;;
  *) echo "gh falso: não sei $*" >&2; exit 9 ;;
esac
FALSO
chmod +x "$BIN/gh"

COMMIT=$(h 100); LAB_MAIN=$(h 500); LAB_RAMO=$(h 501)

preparar() { # $1 nome: PR 7 (fix/x), em dia, mudando app/, sem CI e sem registro
  FALSO="$TMP_RAIZ/$1"; mkdir -p "$FALSO"
  export FALSO NOITE_DADOS="$FALSO/dados"; mkdir -p "$NOITE_DADOS"
  echo "$COMMIT fix/x main" > "$FALSO/pr"
  echo 0 > "$FALSO/atras"
  echo "app/Services/VendaService.php" > "$FALSO/arquivos"
  : > "$FALSO/refs-lab"; : > "$FALSO/run-ci"; : > "$FALSO/run-prova"
}
linha() { # $1 parte, $2 resultado, [$3 commit do lab], [$4 commit do PR], [$5 auditoria]
  printf '2026-12-23T12:00:00\tnuvem\tpr7\t%s\t%s\t%s\t%s\t-\t-\t-\t-\t-\t-\t%s\t%s\t-\t-\t6\thttps://claude.ai/code/session_x\n' \
    "${4:-$COMMIT}" "$(h 800)" "$1" "$2" "${5:--}" "${3:--}" >> "$NOITE_DADOS/resultados-api.tsv"
}
trabalho() { printf '%s\t%s\t%s\n' "$2" "$3" "${4:-9}" >> "$FALSO/jobs-$1"; }
ci_verde() { echo 11 > "$FALSO/run-ci"; trabalho 11 test success; trabalho 11 deploy-script success; }
prova_ci() { echo 22 > "$FALSO/run-prova"; trabalho 22 planejar success; trabalho 22 prova-mysql "$1" "${2:-3}"; }

rodar() { SAIDA="$(PATH="$BIN:$PATH" bash "$SCRIPT" "${@:-7}" 2>&1)"; RC=$?; }
diz() { case "$SAIDA" in *"$1"*) return 0 ;; *) return 1 ;; esac; }

echo "1. as duas partes verdes na nuvem"
preparar c1; linha suite VERDE; linha provas VERDE "$LAB_MAIN"
rodar
confere "sai com 0" [ "$RC" = 0 ]
confere "diz o commit inteiro" diz "PAR alvo=pr7 commit=$COMMIT "
confere "as duas partes" diz "suite=VERDE provas=VERDE lab=main@${LAB_MAIN:0:7} RESULTADO=VERDE fonte=nuvem 2026-12-23"

echo "2. falta uma parte"
preparar c2; linha suite VERDE
rodar
confere "sem as provas" diz "provas=SEM_RESULTADO"
confere "SEM_RESULTADO, sai com 1" [ "$RC" = 1 ]
preparar c2b; linha provas VERDE "$LAB_MAIN"
rodar
confere "sem a suíte" diz "suite=SEM_RESULTADO provas=VERDE"
confere "não é verde" [ "$RC" = 1 ]

echo "3. resultado de outro commit do PR não vale"
preparar c3; linha suite VERDE - "$(h 99)"; linha provas VERDE "$LAB_MAIN" "$(h 99)"
rodar
confere "SEM_RESULTADO" diz "RESULTADO=SEM_RESULTADO"

echo "4. vermelho vale mais que verde"
preparar c4; linha suite VERMELHO; linha suite VERDE; linha provas VERDE "$LAB_MAIN"
rodar
confere "VERMELHO" diz "suite=VERMELHO provas=VERDE"
confere "sai com 1" [ "$RC" = 1 ]
preparar c4b; ci_verde; prova_ci success; linha provas VERMELHO "$LAB_MAIN"
rodar
confere "prova vermelha na nuvem vence a CI verde" diz "provas=VERMELHO"

echo "5. atrasado em relação à main"
preparar c5; linha suite VERDE; linha provas VERDE "$LAB_MAIN"; echo 1 > "$FALSO/atras"
rodar
confere "ATRASADO, mesmo com tudo verde" diz "RESULTADO=ATRASADO"
confere "sai com 1" [ "$RC" = 1 ]

echo "6. PR que não toca os caminhos da prova"
preparar c6; printf 'tests/Feature/XTest.php\n.github/noite/par-api.sh\ndocs/app/x.md\n' > "$FALSO/arquivos"; linha suite VERDE
LAB_FALHA=1 rodar
confere "VERDE sem provas e sem consultar o laboratório" [ "$RC" = 0 ]
confere "NAO_EXIGE" diz "provas=NAO_EXIGE lab=-"
confere "e diz" diz "Não precisa delas."
for arq in app/x.php bootstrap/app.php config/x.php database/m.php routes/api.php composer.json composer.lock .github/workflows/prova-mysql.yml .github/prova-mysql/chave-publica.asc; do
  preparar "c6-${arq//\//_}"; printf 'README.md\n%s\n' "$arq" > "$FALSO/arquivos"; linha suite VERDE
  rodar
  confere "$arq exige" diz "provas=SEM_RESULTADO"
done
# Os caminhos do script são os do workflow: se um mudar sem o outro, este teste quebra.
do_workflow="$(grep -oE "grep -Eq '[^']+'" "$AQUI/../../workflows/prova-mysql.yml" | grep -F '(app|' | cut -d"'" -f2)"
do_script="$(grep -E "^CAMINHOS=" "$SCRIPT" | cut -d"'" -f2)"
SAIDA="workflow=$do_workflow script=$do_script"
confere "os caminhos são os do prova-mysql.yml" [ -n "$do_workflow" -a "$do_workflow" = "$do_script" ]

echo "7. o laboratório que vai entrar junto"
preparar c7; linha suite VERDE; linha provas VERDE "$LAB_MAIN"
echo "refs/heads/fix/x $LAB_RAMO" > "$FALSO/refs-lab"
rodar
confere "com o branch no laboratório, a prova contra a main não vale" diz "provas=SEM_RESULTADO lab=fix/x@${LAB_RAMO:0:7}"
linha provas VERDE "$LAB_RAMO"
rodar
confere "contra o branch vale" diz "RESULTADO=VERDE"
preparar c7b; linha suite VERDE; linha provas VERDE "$LAB_MAIN"
echo "refs/heads/fix/x-outro $LAB_RAMO" > "$FALSO/refs-lab"
rodar
confere "branch de nome parecido não conta: vale a main" diz "lab=main@${LAB_MAIN:0:7} RESULTADO=VERDE"
preparar c7c; linha suite VERDE; linha provas VERDE "$(h 499)"
rodar
confere "a main do laboratório andou: provas de novo" diz "provas=SEM_RESULTADO"
LAB_FALHA=1 rodar
confere "erro no laboratório: sai com 3" [ "$RC" = 3 ]

echo "8. a CI do GitHub verde também vale"
preparar c8; ci_verde; prova_ci success
rodar
confere "VERDE" [ "$RC" = 0 ]
confere "a fonte é a CI" diz "fonte=ci execução 11; ci execução 22"
preparar c8b; ci_verde; linha provas VERDE "$LAB_MAIN"
rodar
confere "suíte da CI e provas da nuvem" diz "RESULTADO=VERDE fonte=ci execução 11; nuvem 2026-12-23"

echo "9. trabalho pulado, incompleto ou que nem começou não é verde"
preparar c9; echo 11 > "$FALSO/run-ci"; trabalho 11 test success; trabalho 11 deploy-script skipped 0; prova_ci skipped 0
rodar
confere "pulado" diz "suite=SEM_RESULTADO provas=SEM_RESULTADO"
preparar c9b; echo 11 > "$FALSO/run-ci"; trabalho 11 test success
rodar
confere "só um dos dois trabalhos" diz "suite=SEM_RESULTADO"
preparar c9c; echo 11 > "$FALSO/run-ci"; trabalho 11 test failure 0; trabalho 11 deploy-script failure 0; prova_ci failure 0
linha suite VERDE; linha provas VERDE "$LAB_MAIN"
rodar
confere "a CI barrada por cobrança não pinta de vermelho" [ "$RC" = 0 ]
preparar c9d; echo 11 > "$FALSO/run-ci"; trabalho 11 test failure; trabalho 11 deploy-script success; linha suite VERDE; linha provas VERDE "$LAB_MAIN"
rodar
confere "falha de verdade na CI é vermelho, mesmo com a nuvem verde" diz "suite=VERMELHO"

echo "10. aviso da auditoria"
preparar c10; linha suite VERDE - "$COMMIT" alerta; linha provas VERDE "$LAB_MAIN"
rodar
confere "avisa e segue verde" [ "$RC" = 0 ]
confere "o aviso" diz "AVISO: o composer audit"

echo "11. consultas, base e uso"
preparar c11
GH_FALHA=1 rodar
confere "GitHub fora: sai com 3" [ "$RC" = 3 ]
: > "$FALSO/arquivos"; rodar
confere "PR sem arquivos: sai com 3" [ "$RC" = 3 ]
echo "$COMMIT fix/x outra" > "$FALSO/pr"; rodar
confere "PR que não é para a main" [ "$RC" = 1 ]
rodar main
confere "uso errado: sai com 2" [ "$RC" = 2 ]

echo
if [ "$FALHAS" -eq 0 ]; then echo "Tudo certo."; exit 0; fi
echo "$FALHAS falha(s)."; exit 1
