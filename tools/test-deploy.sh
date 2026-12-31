#!/usr/bin/env bash
# TAGTOA — test de bout en bout du script de déploiement (tagtoa-deploy), sur un faux domaine local.
# Prouve, avec le VRAI paquet : première installation, mise à jour, migration qui échoue (la version active ne
# bouge pas), version cassée (retour arrière automatique), retour arrière manuel, paquet altéré, mauvais
# environnement, verrou, ménage. Aucun accès réseau ni MySQL : SQLite + serveur PHP intégré.
#
# Usage : tools/test-deploy.sh chemin/vers/tagtoa-bundle.zip
set -euo pipefail
export TAGTOA_ALLOW_ROOT=1   # le script refuse root en production ; le test tourne en conteneur

BASE_ZIP="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
SCRIPT="$(cd "$(dirname "$0")/../tagtoa-app/deploy" && pwd)/tagtoa-deploy.sh"
W="$(mktemp -d)"
PORT="${DEPLOY_TEST_PORT:-8098}"
PID=""
cleanup() { [ -z "$PID" ] || kill "$PID" 2>/dev/null || true; [ -z "${PID_API:-}" ] || kill "$PID_API" 2>/dev/null || true; rm -rf "${W:?}"; }
trap cleanup EXIT
fail() { echo "ÉCHEC : $*"; [ -f "$W/domaine/deploy.log" ] && tail -15 "$W/domaine/deploy.log"; exit 1; }
ok()   { echo "  ✓ $*"; }

R="$W/domaine"; mkdir -p "$R/bin" "$R/shared" "$R/public_html" "$W/zips"
URL="http://127.0.0.1:$PORT"

# ---- variantes du paquet : même zip, autre version / fichiers ajoutés ou remplacés ----
variante() { # nom version [chemin=contenu ...]   → $W/zips/nom/tagtoa-bundle.zip (+ .sha256)
  local nom="$1" version="$2"; shift 2
  mkdir -p "$W/zips/$nom"
  # Le script testé est TOUJOURS celui du dépôt (les releases le réinstallent à chaque déploiement).
  python3 - "$BASE_ZIP" "$W/zips/$nom/tagtoa-bundle.zip" "$version" "$SCRIPT" "$@" <<'PY'
import sys, zipfile
src, dst, version, script, *edits = sys.argv[1:]
extra = dict(e.split("=", 1) for e in edits)
with zipfile.ZipFile(src) as zi, zipfile.ZipFile(dst, "w", zipfile.ZIP_DEFLATED) as zo:
    for it in zi.infolist():
        data = zi.read(it.filename)
        if it.filename == "tagtoa-app/RELEASE":
            data = f"version={version}\ncommit=test\nbuilt_at=now\n".encode()
        if it.filename == "tagtoa-app/deploy/tagtoa-deploy.sh":
            data = open(script, "rb").read()
        if it.filename in extra:
            data = extra.pop(it.filename).encode()
        zo.writestr(it, data)
    for name, content in extra.items():
        zo.writestr(name, content)
PY
  ( cd "$W/zips/$nom" && sha256sum tagtoa-bundle.zip > tagtoa-bundle.zip.sha256 )
}
zip_de() { echo "$W/zips/$1/tagtoa-bundle.zip"; }

MIGR_OK='<?php
use Illuminate\Database\Migrations\Migration; use Illuminate\Database\Schema\Blueprint; use Illuminate\Support\Facades\Schema;
return new class extends Migration { public function up(): void { Schema::create("zz_test_deploy", fn (Blueprint $t) => $t->id()); } public function down(): void { Schema::dropIfExists("zz_test_deploy"); } };'
MIGR_KO='<?php
use Illuminate\Database\Migrations\Migration;
return new class extends Migration { public function up(): void { throw new RuntimeException("migration volontairement cassée"); } public function down(): void {} };'
GATE_KO='<?php
namespace App\Http\Middleware;
class SandboxGate { public function handle($request, \Closure $next) { throw new \RuntimeException("version cassée"); } }'

variante v1 sandbox-v1
variante v2 sandbox-v2 "tagtoa-app/database/migrations/2099_01_01_000001_zz_test_deploy.php=$MIGR_OK"
variante v3 sandbox-v3 "tagtoa-app/database/migrations/2099_01_01_000002_zz_cassee.php=$MIGR_KO"
variante v4 sandbox-v4 "tagtoa-app/app/Http/Middleware/SandboxGate.php=$GATE_KO"
variante v5 sandbox-v5
variante v6 sandbox-v6
variante v7 sandbox-v7

# ---- faux domaine ----
cat > "$R/deploy.conf" <<EOF
TAGTOA_ENV=sandbox
BACKUP_REQUIRED=0
KEEP=3
HEALTH_URL=$URL/up
EOF
cp "$SCRIPT" "$R/bin/tagtoa-deploy"; chmod +x "$R/bin/tagtoa-deploy"
HASH="$(php -r 'echo password_hash("x", PASSWORD_BCRYPT, ["cost"=>4]);')"
cat > "$R/shared/.env" <<EOF
APP_NAME=TAGTOA
APP_ENV=staging
APP_KEY=
APP_DEBUG=false
APP_URL=$URL
DB_CONNECTION=sqlite
DB_DATABASE=$W/db.sqlite
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
SESSION_SECURE_COOKIE=false
SANDBOX_USER=equipe
SANDBOX_PASSWORD_HASH='$HASH'
EOF
touch "$W/db.sqlite"
cat > "$W/router.php" <<EOF
<?php
\$racine = '$R/public_html'; \$p = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_contains(\$_SERVER['REQUEST_URI'], 'fail=1')) { http_response_code(500); exit('panne simulée'); }
if (\$p !== '/' && is_file(\$racine.\$p)) return false;
chdir(\$racine); require \$racine.'/index.php';
EOF
php -S "127.0.0.1:$PORT" "$W/router.php" >"$W/server.log" 2>&1 &
PID=$!
sleep 1

D="$R/bin/tagtoa-deploy"
courante()   { basename "$(readlink "$R/current")"; }
code()       { curl -s -o /dev/null -m 15 -w '%{http_code}' "$@"; }
nb_releases(){ ls -1 "$R/releases" | grep -vc '^\.' || true; }

echo "1. Première installation"
"$D" release --zip "$(zip_de v1)" >/dev/null 2>&1 || fail "première release"
[ "$(courante)" = sandbox-v1 ]                       || fail "current != v1"
[ "$(code "$URL/up")" = 200 ]                        || fail "/up != 200"
[ "$(code "$URL/login")" = 401 ]                     || fail "le sandbox devrait demander un mot de passe"
grep -q "readlink(__DIR__.'/../current')" "$R/public_html/index.php" || fail "index.php ne suit pas le lien current"
[ -L "$R/public_html/storage" ]                      || fail "lien storage absent du dossier web"
[ -L "$R/releases/sandbox-v1/tagtoa-app/storage" ] && [ -L "$R/releases/sandbox-v1/tagtoa-app/.env" ] || fail "storage/.env non partagés"
[ "$(stat -c %a "$R/shared/.env")" = 600 ] || chmod 600 "$R/shared/.env"
ok "v1 active, santé OK, storage et .env partagés"

echo "2. Mise à jour avec migration"
"$D" release --zip "$(zip_de v2)" >/dev/null 2>&1 || fail "mise à jour v2"
[ "$(courante)" = sandbox-v2 ]                       || fail "current != v2"
[ "$(sed -n 's/^previous=//p' "$R/.deploy-state")" = sandbox-v1 ] || fail "previous != v1"
( cd "$R/current/tagtoa-app" && php artisan db:table zz_test_deploy >/dev/null 2>&1 ) || fail "la migration n'a pas été appliquée"
ok "v2 active, migration appliquée, v1 gardée pour le retour arrière"

echo "3. Migration qui échoue : la version active ne bouge pas"
if "$D" release --zip "$(zip_de v3)" >/dev/null 2>&1; then fail "v3 aurait dû être refusée"; fi
[ "$(courante)" = sandbox-v2 ]                       || fail "current a bougé malgré l'échec"
[ ! -e "$R/releases/sandbox-v3" ]                    || fail "la release échouée traîne"
[ "$(code "$URL/up")" = 200 ]                        || fail "site cassé après une migration échouée"
ok "v2 toujours active et saine, release échouée nettoyée"

echo "4. Version cassée : refusée AVANT d'être activée (pré-vol)"
if "$D" release --zip "$(zip_de v4)" >/dev/null 2>&1; then fail "v4 aurait dû être refusée"; fi
[ "$(courante)" = sandbox-v2 ]                       || fail "current a bougé"
[ "$(code "$URL/up")" = 200 ]                        || fail "site cassé"
grep -q 'pré-vol ÉCHOUÉ' "$R/deploy.log"             || fail "pré-vol non journalisé"
[ ! -e "$R/releases/sandbox-v4" ]                    || fail "la release cassée traîne"
ok "v4 refusée avant la bascule, v2 jamais interrompue"

echo "4bis. Panne visible seulement APRÈS la bascule : retour arrière automatique"
variante v8 sandbox-v8
printf 'TAGTOA_ENV=sandbox\nBACKUP_REQUIRED=0\nKEEP=3\nHEALTH_URL=%s/up?fail=1\n' "$URL" > "$W/panne.conf"
if TAGTOA_DEPLOY_CONF="$W/panne.conf" "$D" release --zip "$(zip_de v8)" >/dev/null 2>&1; then fail "v8 aurait dû être annulée"; fi
[ "$(courante)" = sandbox-v2 ]                       || fail "pas de retour arrière vers v2"
[ "$(code "$URL/up")" = 200 ]                        || fail "site cassé après le retour arrière"
grep -q 'RETOUR ARRIÈRE effectué vers sandbox-v2' "$R/deploy.log" || fail "retour arrière non journalisé"
[ ! -e "$R/releases/sandbox-v8" ]                    || fail "la release annulée traîne"
ok "v8 annulée automatiquement, v2 rétablie"

echo "5. Retour arrière manuel"
"$D" release --zip "$(zip_de v5)" >/dev/null 2>&1 || fail "v5"
[ "$(courante)" = sandbox-v5 ]                       || fail "current != v5"
"$D" rollback >/dev/null 2>&1                        || fail "rollback"
[ "$(courante)" = sandbox-v2 ]                       || fail "rollback n'a pas rétabli v2"
[ "$(code "$URL/up")" = 200 ]                        || fail "site cassé après rollback"
"$D" status | grep -q 'Santé         : OK'           || fail "status"
ok "retour à v2 en une commande"

echo "6. Paquet altéré / refusé"
variante alt sandbox-alt
echo "x" >> "$(zip_de alt)"                               # le zip change, la somme de contrôle non
if "$D" release --zip "$(zip_de alt)" >/dev/null 2>&1; then fail "paquet altéré accepté"; fi
[ "$(courante)" = sandbox-v2 ] && [ ! -e "$R/releases/sandbox-alt" ] || fail "paquet altéré : état modifié"
if "$D" release --zip "$(zip_de v1)" >/dev/null 2>&1; then fail "release déjà présente acceptée sans --force"; fi
if "$D" release --zip "$(zip_de v2)" --force >/dev/null 2>&1; then fail "écrasement de la release ACTIVE accepté"; fi
[ "$(courante)" = sandbox-v2 ] || fail "current a bougé"
ok "somme de contrôle, doublon et écrasement de l'active refusés"

echo "7. Mauvais environnement"
printf 'TAGTOA_ENV=production\nHEALTH_URL=%s/up\n' "$URL" > "$W/prod.conf"
if TAGTOA_DEPLOY_CONF="$W/prod.conf" "$D" release --zip "$(zip_de v6)" >/dev/null 2>&1; then fail "un .env staging a été déployé en production"; fi
[ "$(courante)" = sandbox-v2 ] && [ ! -e "$R/releases/sandbox-v6" ] || fail "mauvais environnement : état modifié"
ok "un serveur « production » refuse un .env de sandbox"

echo "8. Verrou"
( flock 9; sleep 6 ) 9>"$R/.deploy.lock" &
PID_VERROU=$!
sleep 1
if "$D" release --zip "$(zip_de v6)" >/dev/null 2>&1; then fail "deux déploiements en même temps"; fi
wait "$PID_VERROU"
ok "second déploiement refusé pendant qu'un autre tourne"

echo "9. Ménage (KEEP=3)"
"$D" release --zip "$(zip_de v6)" >/dev/null 2>&1 || fail "v6"
"$D" release --zip "$(zip_de v7)" >/dev/null 2>&1 || fail "v7"
[ "$(nb_releases)" -le 3 ] || fail "trop de releases gardées : $(ls "$R/releases")"
[ -d "$R/releases/$(courante)" ] && [ -d "$R/releases/$(sed -n 's/^previous=//p' "$R/.deploy-state")" ] || fail "l'active ou la précédente a été supprimée"
[ "$(code "$URL/up")" = 200 ] || fail "site cassé après le ménage"
ok "$(nb_releases) releases gardées, active et précédente intactes"

echo "9bis. KEEP=1 : la version précédente survit toujours (le retour arrière reste possible)"
variante v9 sandbox-v9
printf 'TAGTOA_ENV=sandbox\nBACKUP_REQUIRED=0\nKEEP=1\nHEALTH_URL=%s/up\n' "$URL" > "$W/keep1.conf"
AVANT_V9="$(courante)"
TAGTOA_DEPLOY_CONF="$W/keep1.conf" "$D" release --zip "$(zip_de v9)" >/dev/null 2>&1 || fail "v9"
[ -d "$R/releases/$AVANT_V9" ] || fail "la version précédente ($AVANT_V9) a été supprimée avec KEEP=1"
"$D" rollback >/dev/null 2>&1 || fail "rollback après ménage"
[ "$(courante)" = "$AVANT_V9" ] || fail "rollback n'a pas rétabli $AVANT_V9"
ok "précédente conservée, rollback possible"

echo "11. Télécharger depuis GitHub (faux serveur d'API) : choix de la release, jeton, pas de boucle sur un échec"
API_PORT="${DEPLOY_TEST_API_PORT:-8097}"; mkdir -p "$W/api/assets"
API_ID=100
api_add() { # étiquette prerelease(true|false) variante
  local id=$API_ID; API_ID=$((API_ID+2))
  cp "$W/zips/$3/tagtoa-bundle.zip" "$W/api/assets/$id"; cp "$W/zips/$3/tagtoa-bundle.zip.sha256" "$W/api/assets/$((id+1))"
  python3 - "$W/api/releases.json" "$1" "$2" "$id" <<'PY'
import sys, json, os
f, tag, pre, i = sys.argv[1:]; i = int(i)
r = json.load(open(f)) if os.path.exists(f) else []
r.insert(0, {"tag_name": tag, "prerelease": pre == "true", "draft": False,
             "assets": [{"name": "tagtoa-bundle.zip", "id": i}, {"name": "tagtoa-bundle.zip.sha256", "id": i + 1}]})
json.dump(r, open(f, "w"))
PY
}
cat > "$W/api-router.php" <<FIN
<?php
if ((\$_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer jeton-de-test') { http_response_code(401); exit; }
\$u = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (\$u === '/repos/o/r/releases') { header('Content-Type: application/json'); readfile('$W/api/releases.json'); exit; }
if (preg_match('#^/repos/o/r/releases/assets/([0-9]+)\$#', \$u, \$m) && is_file('$W/api/assets/'.\$m[1])) { readfile('$W/api/assets/'.\$m[1]); exit; }
http_response_code(404);
FIN
variante g1 sandbox-g1
variante g2 sandbox-g2 "tagtoa-app/database/migrations/2099_01_01_000003_zz_cassee.php=$MIGR_KO"
variante g3 sandbox-g3
variante gp v1.0.0
echo '[]' > "$W/api/releases.json"
api_add sandbox-g1 true g1
api_add v1.0.0 false gp          # la vraie release de production
api_add v1.0.1 true gp           # étiquette « v » MAIS pré-version : jamais pour la production
php -S "127.0.0.1:$API_PORT" "$W/api-router.php" >"$W/api.log" 2>&1 &
PID_API=$!; sleep 1
R3="$W/domaine3"; mkdir -p "$R3/bin" "$R3/shared"
cp "$R/shared/.env" "$R3/shared/.env"; sed -i "s#^DB_DATABASE=.*#DB_DATABASE=$W/db3.sqlite#" "$R3/shared/.env"; touch "$W/db3.sqlite"
printf 'jeton-de-test\n' > "$W/token"; printf 'mauvais\n' > "$W/token-mauvais"
cat > "$R3/deploy.conf" <<FIN
TAGTOA_ENV=sandbox
BACKUP_REQUIRED=0
HEALTH_URL=$URL/up
GITHUB_REPO=o/r
GITHUB_API=http://127.0.0.1:$API_PORT
TOKEN_FILE=$W/token
FIN
cp "$SCRIPT" "$R3/bin/tagtoa-deploy"; D3="$R3/bin/tagtoa-deploy"
c3() { basename "$(readlink "$R3/current")"; }

"$D3" release >/dev/null 2>&1 || fail "téléchargement de sandbox-g1"
[ "$(c3)" = sandbox-g1 ] || fail "g1 non déployée : $(c3)"
"$D3" release 2>&1 | grep -q 'déjà à jour' || fail "pas de « déjà à jour »"
ok "la dernière pré-version sandbox est prise, puis « déjà à jour »"

api_add sandbox-g2 true g2                                  # migration cassée
if "$D3" release >/dev/null 2>&1; then fail "g2 (migration cassée) acceptée"; fi
[ "$(c3)" = sandbox-g1 ] || fail "g1 n'est plus active"
"$D3" release 2>&1 | grep -q 'a déjà échoué' || fail "g2 retentée en boucle"
[ "$(grep -c 'release sandbox-g2 déposée' "$R3/deploy.log")" = 1 ] || fail "g2 téléchargée plusieurs fois"
ok "une release en échec n'est pas retentée en boucle"

api_add sandbox-g3 true g3
"$D3" release >/dev/null 2>&1 || fail "g3 après l'échec de g2"
[ "$(c3)" = sandbox-g3 ] || fail "g3 non active"
ok "une release plus récente est prise normalement"

"$D3" rollback >/dev/null 2>&1 || fail "rollback"
"$D3" release 2>&1 | grep -q 'a déjà échoué' || fail "après un rollback, le cron remet la version quittée"
[ "$(c3)" = sandbox-g1 ] || fail "le cron a remis g3 après le rollback"
ok "après un retour arrière, la version quittée n'est pas remise toute seule"

sed -i "s#^TOKEN_FILE=.*#TOKEN_FILE=$W/token-mauvais#" "$R3/deploy.conf"
if "$D3" release --tag sandbox-g3 >/dev/null 2>&1; then fail "mauvais jeton accepté"; fi
sed -i "s#^TOKEN_FILE=.*#TOKEN_FILE=$W/token#" "$R3/deploy.conf"
"$D3" release --tag sandbox-g3 --force >/dev/null 2>&1 || fail "--tag explicite"
[ "$(c3)" = sandbox-g3 ] || fail "--tag n'a pas redéployé g3"
ok "jeton faux refusé ; --tag permet de réessayer explicitement"

printf 'TAGTOA_ENV=production\nBACKUP_REQUIRED=0\nHEALTH_URL=%s/up\nGITHUB_REPO=o/r\nGITHUB_API=http://127.0.0.1:%s\nTOKEN_FILE=%s\n' "$URL" "$API_PORT" "$W/token" > "$W/prod-api.conf"
TAGTOA_DEPLOY_CONF="$W/prod-api.conf" "$D3" release >/dev/null 2>&1 || true     # échoue (le .env est staging), mais après avoir CHOISI la release
grep -q "release trouvée : v1.0.0$" "$R3/deploy.log" || fail "la production devait choisir v1.0.0 (publiée)"
! grep -q "release trouvée : v1.0.1" "$R3/deploy.log" || fail "la production a choisi une pré-version"
! grep -q "release trouvée : sandbox-" <(grep '\[production\]' "$R3/deploy.log") || fail "la production a choisi une pré-version sandbox"
[ "$(c3)" = sandbox-g3 ] || fail "la production a changé la version du sandbox"
ok "la production ne prend que les vX.Y.Z publiées (ni sandbox-*, ni pré-version)"
kill "$PID_API" 2>/dev/null || true

echo "10. Premier déploiement : fabrication du .env (non interactif)"
R2="$W/domaine2"; mkdir -p "$R2/bin"
printf 'TAGTOA_ENV=sandbox\nBACKUP_REQUIRED=0\nHEALTH_URL=%s/up\n' "$URL" > "$R2/deploy.conf"
cp "$D" "$R2/bin/tagtoa-deploy"
TAGTOA_NONINTERACTIVE=1 DB_NAME=base DB_USER=u DB_PASS='p&ss/w|rd $x' SITE_URL=https://sandbox.example.test \
  SANDBOX_USER=equipe SANDBOX_PASS='Zx9-secret-unique' ADMIN_EMAIL=a@example.test \
  "$R2/bin/tagtoa-deploy" release --zip "$(zip_de v1)" >/dev/null 2>&1 || true     # MySQL absent : la migration échoue, c'est voulu
E="$R2/shared/.env"
[ -f "$E" ] && [ "$(stat -c %a "$E")" = 600 ]        || fail ".env absent ou lisible par d'autres"
grep -q '^APP_ENV=staging' "$E"                      || fail "APP_ENV"
grep -q '^APP_URL=https://sandbox.example.test' "$E" || fail "APP_URL"
grep -qF 'DB_PASSWORD="p&ss/w|rd \$x"' "$E"          || fail "mot de passe avec caractères spéciaux mal écrit : $(grep DB_PASSWORD "$E")"
grep -q "^SANDBOX_PASSWORD_HASH='\\\$2y\\\$" "$E"     || fail "hash du sandbox absent"
! grep -q 'Zx9-secret-unique' "$E"                        || fail "le mot de passe du sandbox est écrit en clair"
[ ! -e "$R2/current" ]                               || fail "bascule malgré la migration échouée"
ok ".env créé (600), caractères spéciaux préservés, mot de passe du sandbox haché, rien d'activé sans base"

echo "OK : déploiement — installation, mise à jour, migration échouée, version cassée (pré-vol), panne après bascule (retour arrière auto), rollback manuel, paquet altéré, environnement, verrou, ménage."
