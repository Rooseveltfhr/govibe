#!/usr/bin/env bash
# TAGTOA — test de fumée du paquet de déploiement : on le DÉZIPE comme le ferait le
# serveur, on le migre et on lui parle en HTTP. C'est le seul test qui prouve que ce
# qui part en production démarre vraiment (autoload sans outils de développement,
# index.php relocalisé, dossier public séparé, migrations du module, en-têtes).
#
# Usage : tools/smoke-tagtoa-bundle.sh chemin/vers/tagtoa-bundle.zip
set -euo pipefail

ZIP="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
DIR="$(mktemp -d)"
PORT="${SMOKE_PORT:-8099}"
BASE="http://127.0.0.1:$PORT"
PID=""
cleanup() { [ -n "$PID" ] && kill "$PID" 2>/dev/null || true; rm -rf "$DIR"; }
trap cleanup EXIT
fail() { echo "ÉCHEC : $*"; [ -f "$DIR/server.log" ] && tail -20 "$DIR/server.log"; exit 1; }

unzip -q "$ZIP" -d "$DIR"
cd "$DIR/tagtoa-app"
cp .env.example .env
sed -i 's/^DB_CONNECTION=mysql/DB_CONNECTION=sqlite/; s#^APP_URL=.*#APP_URL='"$BASE"'#; s/^SESSION_SECURE_COOKIE=true/SESSION_SECURE_COOKIE=false/; /^DB_HOST=/d; /^DB_PORT=/d; /^DB_DATABASE=/d; /^DB_USERNAME=/d; /^DB_PASSWORD=/d' .env
touch database/database.sqlite
php artisan key:generate --force >/dev/null
php artisan migrate --force >/dev/null || fail "migrate"
php artisan storage:link >/dev/null
[ -L "$DIR/public_html/storage" ] || fail "storage:link n'a pas créé le lien dans public_html (.public-path ignoré ?)"

(cd "$DIR/public_html" && exec php -S "127.0.0.1:$PORT" index.php >"$DIR/server.log" 2>&1) &
PID=$!
for _ in $(seq 1 30); do curl -s -o /dev/null "$BASE/up" && break; sleep 0.3; done

code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
[ "$(code "$BASE/")" = 200 ]            || fail "accueil != 200"
[ "$(code "$BASE/login")" = 200 ]       || fail "/login != 200"
[ "$(code "$BASE/register")" = 200 ]    || fail "/register != 200"
[ "$(code "$BASE/up")" = 200 ]          || fail "/up != 200"
[ "$(code "$BASE/pay/introuvable-xyz")" = 404 ] || fail "page inconnue != 404"
curl -sI "$BASE/" | grep -qi '^x-content-type-options: nosniff' || fail "en-têtes de sécurité absents"
[ "$(code "$BASE/.env")" != 200 ]       || fail ".env servi par le web !"
[ "$(code "$BASE/tagtoa-app/.env")" != 200 ] || fail "tagtoa-app/.env servi par le web !"
[ "$(code "$BASE/tagtoa/home")" = 302 ] || fail "back-office accessible sans connexion"

# Inscription → tableau de bord, avec une vraie session et un vrai jeton CSRF.
JAR="$DIR/jar"
TOK=$(curl -s -c "$JAR" -b "$JAR" "$BASE/register" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
[ -n "$TOK" ] || fail "jeton CSRF introuvable"
R=$(curl -s -c "$JAR" -b "$JAR" -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode "_token=$TOK" \
  -d 'first_name=Test&last_name=Fumee&email=fumee@example.com&contact=%2B50900000000&password=Motdepasse2026&password_confirmation=Motdepasse2026&term_policy_check=on&redirect=/tagtoa/home' "$BASE/register")
[ "$R" = "302 $BASE/tagtoa/home" ] || fail "inscription : $R"
[ "$(code -b "$JAR" "$BASE/tagtoa/home")" = 200 ] || fail "tableau de bord != 200 après inscription"

echo "OK : le paquet démarre, migre, sert les pages et protège le back-office."
