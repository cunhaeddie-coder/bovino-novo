#!/bin/bash
# Publica origin/main da API na homologação (homolog.bovino.agr.br, KVM4).
# Roda como deploy-bovino-lab, nunca root:
#   ssh sysadmin@187.127.51.199 'sudo -u deploy-bovino-lab bash /var/www/bovino-lab/api/current/deploy/atualizar.sh'
# Configuração inicial do servidor: bovino-novo-web/deploy/LEIA-ME.md.
#
# Sem queda: cada versão é montada numa pasta própria em releases/. O site só troca pra ela
# (symlink current) depois de composer, migrações e caches passarem. O nginx entrega ao PHP o
# caminho real ($realpath_root), então a troca vale a partir da próxima requisição; a que já
# estava rodando termina na versão anterior.
#
# Ordem e garantias (achado A14):
#   1. Se houver migração pendente, faz antes uma cópia cifrada do banco (mysqldump + age) em
#      $COPIAS (as 5 últimas). Sem chave, sem age ou com a cópia falhando: NÃO migra, sai com erro.
#   2. Migração que falha: sai com erro e imprime a receita de restauração. Não restaura sozinho
#      (o site antigo pode ter gravado no meio; quem decide é uma pessoa).
#   3. Troca o current e confere URL_SAUDE. Se não responder 200, volta o current para a versão
#      anterior e sai com erro, sem gravar deployed.txt.
#   4. Versão que falhou é apagada; a limpeza mantém as 3 últimas que chegaram a ficar no ar.
#
# REGRA DE MIGRAÇÃO: migração que tira ou renomeia coluna vai em DOIS deploys (primeiro o código
# para de usar a coluna, depois a coluna sai). O código antigo continua rodando sobre o banco novo
# por alguns segundos, entre a migração e a troca do current, e não pode quebrar nesse intervalo.
#
# Variáveis (todas sobrescrevíveis pelo ambiente, para o script poder ser testado):
#   BASE, REPO, URL_SAUDE, RESOLVE_SAUDE, COPIAS, CHAVE_AGE, LOCK, HOME, FECHAR_OUTROS
#
# Dependência: o kvm4-sites (achados 24 e 26) instala /usr/local/lib/kvm4-sites/fechar-outros.sh.
# Sem ele o deploy nem começa. Antes da troca do current ele fecha o que é de "outros" em $BASE e
# deixa abertas só as pastas public de cada versão (o nginx lê por $realpath_root).
set -euo pipefail
umask 027
FECHAR_OUTROS="${FECHAR_OUTROS:-/usr/local/lib/kvm4-sites/fechar-outros.sh}"
[ -x "$FECHAR_OUTROS" ] || { echo "falta $FECHAR_OUTROS: o kvm4-sites tem de estar instalado (achados 24 e 26). Nada foi mudado." >&2; exit 1; }

BASE="${BASE:-/var/www/bovino-lab/api}"
# O repositório fica privado: o servidor entra com uma chave só de leitura, só deste repositório. O apelido
# github-bovino-api está no ~/.ssh/config do deploy-bovino-lab (IdentityFile id_ed25519_api).
REPO="${REPO:-git@github-bovino-api:cunhaeddie-coder/bovino-novo.git}"
URL_SAUDE="${URL_SAUDE:-https://homolog.bovino.agr.br/up}"
# Pelo próprio servidor, mas em HTTPS: desde o certificado (27/10/2026) a porta 80 só redireciona (301).
RESOLVE_SAUDE="${RESOLVE_SAUDE-homolog.bovino.agr.br:443:127.0.0.1}"
COPIAS="${COPIAS:-$BASE/shared/copias-antes-de-migrar}"
CHAVE_AGE="${CHAVE_AGE:-$BASE/shared/age-publica.txt}"
LOCK="${LOCK:-/tmp/bovino-lab-api-deploy.lock}"
export HOME="${HOME:-/home/deploy-bovino-lab}"

exec 200>"$LOCK"
flock -n 200 || { echo "Outro deploy da API em andamento. Abortando."; exit 1; }

REL="$BASE/releases/$(date +%Y%m%d-%H%M%S)"
CREDS=""
NO_AR=0   # 1 depois que a versão nova virou o current e respondeu

limpar() {
    local rc=$?
    [ -n "$CREDS" ] && rm -f "$CREDS"
    if [ "$NO_AR" != "1" ] && [ -d "$REL" ]; then
        rm -rf "$REL"
        [ "$rc" -ne 0 ] && echo "== versão $REL apagada (não foi ao ar)"
    fi
    return 0
}
trap limpar EXIT

get_env() { grep -m1 "^$1=" "$REL/.env" | cut -d'=' -f2- | tr -d '"'"'"; }

echo "== nova versão em $REL"
git clone --quiet --depth 1 --branch main "$REPO" "$REL"
SHA=$(git -C "$REL" rev-parse --short HEAD)

cd "$REL"
rm -rf storage
ln -s "$BASE/shared/storage" storage
ln -s "$BASE/shared/.env" .env
composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet

ANTERIOR=$(readlink "$BASE/current" 2>/dev/null || true)
ARQ_COPIA=""

if php artisan migrate:status 2>/dev/null | grep -Eq 'Pending[[:space:]]*$'; then
    echo "== há migração pendente: copiando o banco antes de migrar"
    if [ ! -s "$CHAVE_AGE" ] || ! command -v age >/dev/null 2>&1; then
        echo "ERRO: sem chave pública do age ($CHAVE_AGE) ou sem o comando age. Não migro sem cópia cifrada."
        exit 1
    fi
    mkdir -p "$COPIAS"
    chmod 700 "$COPIAS"
    CREDS=$(mktemp)
    chmod 600 "$CREDS"
    cat > "$CREDS" <<CNF
[client]
user=$(get_env DB_USERNAME)
password=$(get_env DB_PASSWORD)
host=$(get_env DB_HOST)
port=$(get_env DB_PORT)
CNF
    DB=$(get_env DB_DATABASE)
    ARQ_COPIA="$COPIAS/${DB}_$(date +%Y%m%d_%H%M%S)_antes-${SHA}.sql.gz.age"
    if mysqldump --defaults-extra-file="$CREDS" --single-transaction --no-tablespaces --routines --triggers "$DB" 2>/dev/null \
        | gzip | age -R "$CHAVE_AGE" -o "$ARQ_COPIA"; then
        echo "== cópia: $ARQ_COPIA"
        ls -1t "$COPIAS"/*.sql.gz.age | tail -n +6 | xargs -r rm -f
    else
        rm -f "$ARQ_COPIA"
        echo "ERRO: a cópia do banco falhou. Não migro."
        exit 1
    fi

    if ! php artisan migrate --force; then
        echo "ERRO: a migração falhou; a versão anterior continua no ar (current não foi trocado)."
        echo "Parte das migrações pode ter sido aplicada. Para voltar o banco ao estado de antes, uma pessoa decide e roda,"
        echo "com a chave privada do age (guardada fora do servidor):"
        echo "  age -d -i <chave-privada> '$ARQ_COPIA' | gunzip | mysql --defaults-extra-file=<credenciais> '$DB'"
        echo "(confira antes se o site antigo gravou algo desde a cópia)."
        exit 1
    fi
else
    echo "== sem migração pendente: sem cópia do banco"
fi

php artisan config:cache
php artisan route:cache

# A versão nova precisa subir com a config e as rotas em cache antes da troca.
php artisan about --only=environment >/dev/null

# Fecha o que é de "outros" e abre só o public de cada versão: a nova abre antes de entrar no ar,
# as anteriores continuam abertas para o current poder voltar.
ABERTOS=()
for pub in "$BASE"/releases/*/public; do
    [ -d "$pub" ] && [ ! -L "$pub" ] && ABERTOS+=("${pub#"$BASE"/}")
done
"$FECHAR_OUTROS" "$BASE" ${ABERTOS[@]+"${ABERTOS[@]}"}

echo "== trocando a API pra $SHA"
ln -sfn "$REL" "$BASE/current"

CURL_ARGS=(-s -o /dev/null -w "%{http_code}" --max-time 10)
[ -n "$RESOLVE_SAUDE" ] && CURL_ARGS+=(--resolve "$RESOLVE_SAUDE")
code=$(curl "${CURL_ARGS[@]}" "$URL_SAUDE" || true)
if [ "$code" != "200" ]; then
    echo "ERRO: $URL_SAUDE respondeu '${code:-000}' depois da troca."
    if [ -n "$ANTERIOR" ] && [ -d "$ANTERIOR" ]; then
        ln -sfn "$ANTERIOR" "$BASE/current"
        echo "== current voltou para $ANTERIOR"
    else
        echo "ATENÇÃO: não há versão anterior para voltar; confira $BASE/current."
    fi
    [ -n "$ARQ_COPIA" ] && echo "Se a migração desta versão precisa ser desfeita, a cópia de antes dela é $ARQ_COPIA."
    exit 1
fi

NO_AR=1
echo "$SHA" > "$BASE/deployed.txt"
echo "== no ar: $SHA"

# Mantém as 3 últimas versões que ficaram no ar (as que falharam já foram apagadas):
# ln -sfn releases/<anterior> current.
ls -1dt "$BASE"/releases/* | tail -n +4 | xargs -r rm -rf
