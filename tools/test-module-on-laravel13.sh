#!/usr/bin/env bash
# TAGTOA — la suite COMPLÈTE du module, sur Laravel 13 (Testbench 11, PHPUnit 12).
#
# Pourquoi : la production tourne sur Laravel 13 (tagtoa-app), alors que le composer.json
# du module épingle Testbench 8 (Laravel 10) pour rester compatible avec l'ancien hôte.
# Sans ce test, rien ne dirait qu'un changement du module casse sur le framework réel.
# Le module est copié dans un dossier jetable : son composer.json n'est pas modifié.
#
# Usage : tools/test-module-on-laravel13.sh [arguments phpunit, ex. --filter=Hotel]
set -euo pipefail
RACINE="$(cd "$(dirname "$0")/.." && pwd)"
SCENE="$(mktemp -d)"
trap 'rm -rf "$SCENE"' EXIT
export COMPOSER_ALLOW_SUPERUSER=1

# Même profondeur que dans le dépôt : un test lit ../../../../tests/bootstrap.php.
mkdir -p "$SCENE/Modules/Tagtoa" "$SCENE/tests"
tar -C "$RACINE/Modules/Tagtoa" --exclude=./vendor -cf - . | tar -C "$SCENE/Modules/Tagtoa" -xf -
cp "$RACINE/tests/bootstrap.php" "$SCENE/tests/bootstrap.php"

cd "$SCENE/Modules/Tagtoa"
rm -f composer.lock
python3 - <<'PY'
import json
c = json.load(open('composer.json'))
c['require-dev'] = {"orchestra/testbench": "^11.0", "phpunit/phpunit": "^12.0"}
c.setdefault('config', {})['platform'] = {"php": "8.3.6"}
c['config']['allow-plugins'] = True
json.dump(c, open('composer.json', 'w'), indent=2)
PY
composer update --no-interaction --no-progress --prefer-dist >/dev/null
php vendor/bin/phpunit -c phpunit.xml "$@"
