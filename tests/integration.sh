#!/usr/bin/env bash
# Use only the pinned release, a disposable database and keys issued inside this test.
set +x
set -euo pipefail
umask 077
sdk=$(cd "$(dirname "$0")/.." && pwd)
release=4e1e64140901175a5d48e3bca5d16e8193a1875b # Drengi v0.9.7
endpoint=$(docker context inspect --format '{{.Endpoints.docker.Host}}')
[[ $endpoint == unix://* && ${DOCKER_HOST:-$endpoint} == unix://* ]] || { echo 'Local Docker required.' >&2; exit 1; }
unset COMPOSE_FILE COMPOSE_PROFILES COMPOSE_ENV_FILES BUILDX_BUILDER BUILDKIT_HOST
unset SDK_URL SDK_TOKEN SDK_BOT_TOKEN
export COMPOSE_DISABLE_ENV_FILE=1
project="drengi-sdk-$(php -r 'echo bin2hex(random_bytes(12));')"
export DRENGI_IMAGE="$project:integration" DRENGI_DATABASE=drengi_test DRENGI_ORIGIN='' DRENGI_BOOK_NAME='SDK smoke'
port=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0") or exit(1); echo explode(":",stream_socket_get_name($s,false))[1];')
export DRENGI_PORT="$port"
work=$(mktemp -d /tmp/drengi-sdk.XXXXXXXXXX)
export DRENGI_HOME="$work/keys"
compose() { docker compose -p "$project" --env-file /dev/null -f "$work/app/compose.yaml" "$@"; }
admin() { compose run -T --rm --no-deps --user 999:999 -e DRENGI_BOOK_NAME app php bin/console "$@"; }
cleanup() {
    local result=$?
    trap - EXIT
    if [[ -f $work/app/compose.yaml ]]; then
        compose down -v || result=1
        if docker image inspect "$DRENGI_IMAGE" >/dev/null 2>&1; then
            docker image rm "$DRENGI_IMAGE" >/dev/null || result=1
        fi
    fi
    [[ $work == /tmp/drengi-sdk.?????????? ]] && rm -rf -- "$work" || result=1
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' HUP INT TERM
mkdir "$work/app" "$DRENGI_HOME"
repo=${1:-}
if [[ -z $repo ]]; then
    repo="$work/repo"
    git clone --quiet --depth 1 --no-checkout --branch v0.9.7 https://github.com/DrengiApp/drengi.git "$repo"
fi
[[ $(git -C "$repo" rev-parse 'v0.9.7^{commit}') == "$release" ]]
git -C "$repo" archive "$release" | tar -xf - -C "$work/app"
php "$work/app/bin/keys.php"
compose build app
compose up -d --no-build --wait db
admin migrations:migrate --no-interaction --allow-no-migration
admin init
compose up -d --no-build --wait app
[[ $(compose port app 8080) == "127.0.0.1:$port" ]]
url="http://127.0.0.1:$port"
curl --disable --noproxy '*' -fsS --retry 8 --retry-connrefused --retry-delay 1 --max-time 5 "$url/api/v1/openapi.json" >/dev/null
tokens=$(compose exec -T app php <<'PHP'
<?php
require 'vendor/autoload.php';
$db = Drengi\Database::open();
if ($db->fetchOne('SELECT current_database()') !== 'drengi_test') exit(1);
$pair = Drengi\Database::inBook($db, 'personal', static function ($db) {
    if ($db->fetchOne("SELECT name FROM books WHERE book='personal'") !== 'SDK smoke') exit(1);
    $keys = new Drengi\ApiKeys($db);
    $viewer = ['member' => 'me', 'admin' => true];
    $full = $keys->issue(['owner' => 'me', 'name' => 'SDK editor', 'scope' => 'ledger',
        'writes' => ['create', 'update', 'void'], 'catalogWrites' => ['create', 'update', 'delete']], $viewer);
    $bot = $keys->issue(['owner' => 'me', 'name' => 'SDK submit', 'scope' => 'catalog', 'writes' => ['create']], $viewer);
    return [$full['token'], $bot['token']];
}, true, 'me');
echo implode(' ', $pair);
PHP
)
[[ $tokens =~ ^drg_[a-f0-9]{64}[[:space:]]drg_[a-f0-9]{64}$ ]]
SDK_URL="$url" SDK_TOKEN="${tokens% *}" SDK_BOT_TOKEN="${tokens#* }" \
    php -d zend.exception_ignore_args=1 "$sdk/tests/integration.php" 2>&1 | sed -E 's/drg_[0-9a-f]{64}/[redacted]/g'
