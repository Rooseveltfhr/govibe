#!/usr/bin/env bash
# TAGTOA — fabrique le paquet de déploiement (zip) de l'application autonome.
#
# Sortie : <dossier>/tagtoa-bundle.zip contenant DEUX dossiers à déposer côte à côte
# (ex. /home/admin/domains/tagtoa.com/) :
#   tagtoa-app/   le code + vendor/ (jamais lisible depuis le web)
#   public_html/  index.php, .htaccess, ressources publiques
# Le paquet est COMPLET (vendor inclus) : le serveur n'a besoin ni de Composer ni
# d'accès à Packagist pour le recevoir.
#
# Usage : [TAGTOA_VERSION=v1.2.3] tools/build-tagtoa-bundle.sh [dossier-de-sortie]
#   TAGTOA_VERSION nomme la release (sandbox-<sha>, vX.Y.Z) ; sans elle : dev-<sha>-<horodatage>.
set -euo pipefail

RACINE="$(cd "$(dirname "$0")/.." && pwd)"
SORTIE="$(mkdir -p "${1:-$RACINE/dist}" && cd "${1:-$RACINE/dist}" && pwd)"
SCENE="$(mktemp -d)"
trap 'rm -rf "$SCENE"' EXIT

echo "→ 1/5 Copie de l'application et du module (sans vendor, sans tests, sans secrets)"
# Même disposition que dans le dépôt (tagtoa-app/ à côté de Modules/Tagtoa/) : le chemin
# relatif « ../Modules/Tagtoa » écrit dans composer.lock reste donc valable tel quel.
mkdir -p "$SCENE/tagtoa-app" "$SCENE/Modules/Tagtoa"
tar -C "$RACINE/tagtoa-app" \
  --exclude=./vendor --exclude=./node_modules --exclude=./.env --exclude=./tests --exclude=./.phpunit.cache \
  --exclude=./public/storage --exclude='./bootstrap/cache/*.php' --exclude='./storage/logs/*' --exclude='./storage/framework/cache/data/*' \
  --exclude='./storage/framework/sessions/*' --exclude='./storage/framework/views/*' -cf - . \
  | tar -C "$SCENE/tagtoa-app" -xf -
tar -C "$RACINE/Modules/Tagtoa" --exclude=./vendor --exclude=./tests -cf - . | tar -C "$SCENE/Modules/Tagtoa" -xf -

# Identité de la release : lue par tagtoa-deploy (nom du dossier de release) et visible par le support.
COMMIT="$(git -C "$RACINE" rev-parse --short=12 HEAD 2>/dev/null || echo inconnu)"
VERSION="${TAGTOA_VERSION:-dev-$COMMIT-$(date -u +%Y%m%d%H%M%S)}"
case "$VERSION" in *[!A-Za-z0-9._-]*|"") echo "ERREUR : TAGTOA_VERSION invalide (lettres, chiffres, . _ - seulement)."; exit 1;; esac
printf 'version=%s\ncommit=%s\nbuilt_at=%s\n' "$VERSION" "$COMMIT" "$(date -u +%FT%TZ)" > "$SCENE/tagtoa-app/RELEASE"

echo "→ 2/5 Installation de la production (sans outils de développement)"
cd "$SCENE/tagtoa-app"
export COMPOSER_ALLOW_SUPERUSER=1
composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts

[ -f vendor/tagtoa/tagtoa/module.json ] || { echo "ERREUR : le module n'est pas dans vendor/"; exit 1; }
[ ! -d vendor/tagtoa/tagtoa/vendor ] || { echo "ERREUR : le module embarque son propre vendor/"; exit 1; }
[ ! -d vendor/phpunit ] || { echo "ERREUR : des outils de développement sont dans le paquet"; exit 1; }

# Découverte des paquets faite ICI : le serveur n'aura pas à la lancer.
php artisan package:discover >/dev/null
[ -f bootstrap/cache/packages.php ] || { echo "ERREUR : package:discover n'a rien produit"; exit 1; }
! grep -qE "Pail|Collision|Pao" bootstrap/cache/*.php || { echo "ERREUR : le cache de paquets référence des outils de développement"; exit 1; }

echo "→ 3/5 Dossier public séparé (public_html)"
mkdir -p "$SCENE/public_html"
cp -a public/. "$SCENE/public_html/"
rm -rf public
# index.php : le code est dans ../tagtoa-app, pas dans ../
python3 - "$SCENE/public_html/index.php" <<'PY'
import sys
p = sys.argv[1]
s = open(p).read()
for ancien, nouveau in [
    ("__DIR__.'/../storage/framework/maintenance.php'", "__DIR__.'/../tagtoa-app/storage/framework/maintenance.php'"),
    ("__DIR__.'/../vendor/autoload.php'",               "__DIR__.'/../tagtoa-app/vendor/autoload.php'"),
    ("__DIR__.'/../bootstrap/app.php'",                 "__DIR__.'/../tagtoa-app/bootstrap/app.php'"),
]:
    if ancien not in s:
        sys.exit("ERREUR : motif introuvable dans index.php : " + ancien)
    s = s.replace(ancien, nouveau)
open(p, "w").write(s)
PY
echo "../public_html" > "$SCENE/tagtoa-app/.public-path"

echo "→ 4/5 Dossiers d'exécution"
mkdir -p storage/app/public storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
touch storage/logs/.gitkeep

echo "→ 5/5 Archive"
cd "$SCENE"
rm -rf Modules
# Aucun .env, aucune clé, aucun journal ne doit voyager dans le zip.
if find tagtoa-app public_html -name '.env' -o -name '*.key' -o -name 'auth.json' | grep -q .; then
  echo "ERREUR : un fichier secret est dans le paquet"; exit 1
fi
rm -f "$SORTIE/tagtoa-bundle.zip"
zip -qr "$SORTIE/tagtoa-bundle.zip" tagtoa-app public_html
( cd "$SORTIE" && sha256sum tagtoa-bundle.zip > tagtoa-bundle.zip.sha256 )
echo "OK : $SORTIE/tagtoa-bundle.zip ($(du -h "$SORTIE/tagtoa-bundle.zip" | cut -f1))"
