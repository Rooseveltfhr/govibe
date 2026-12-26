#!/usr/bin/env bash
# TAGTOA — installation guidée (à lancer UNE FOIS, dans le dossier tagtoa-app/, avec l'utilisateur du domaine).
#   cd /home/admin/domains/tagtoa.com/tagtoa-app && bash install.sh
# Les mots de passe sont saisis cachés : rien n'est écrit dans l'historique du terminal.
set -euo pipefail
cd "$(dirname "$0")"

[ "$(id -u)" -ne 0 ] || { echo "Ne lancez pas ceci en root : utilisez l'utilisateur du domaine (ex. admin), sinon le serveur web ne pourra pas lire les fichiers créés."; exit 1; }
PHP="${PHP:-php}"
"$PHP" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "PHP 8.3 minimum requis (trouvé : $("$PHP" -v | head -1)). Indiquez le bon binaire : PHP=/usr/local/php83/bin/php bash install.sh"; exit 1; }
[ ! -f .env ] || { echo "Un .env existe déjà : installation déjà faite ? (supprimez-le pour recommencer)"; exit 1; }

read -rp  "Nom de la base MySQL : " DB_NAME
read -rp  "Utilisateur MySQL     : " DB_USER
read -rsp "Mot de passe MySQL    : " DB_PASS; echo
read -rp  "Adresse du site (ex. https://tagtoa.com) : " URL
read -rp  "E-mail du fondateur (super-admin)         : " ADMIN

cp .env.example .env
set_env() { # clé valeur — sans sed, pour que « / & | » dans un mot de passe ne cassent rien
  "$PHP" -r '[$f,$k,$v]=array_slice($argv,1); $s=file_get_contents($f); $l=$k."=".(preg_match("/[\\s#\"\\\\\$]/",$v)?"\"".addcslashes($v,"\"\\\$")."\"":$v); $s=preg_match("/^".preg_quote($k,"/")."=.*$/m",$s)?preg_replace_callback("/^".preg_quote($k,"/")."=.*$/m",fn()=>$l,$s):$s."\n".$l; file_put_contents($f,$s);' .env "$1" "$2"
}
set_env DB_DATABASE "$DB_NAME"; set_env DB_USERNAME "$DB_USER"; set_env DB_PASSWORD "$DB_PASS"; set_env APP_URL "$URL"
chmod 600 .env

"$PHP" artisan key:generate --force
"$PHP" artisan migrate --force
"$PHP" artisan storage:link || true
"$PHP" artisan tagtoa:super-admin "$ADMIN"
"$PHP" artisan config:cache && "$PHP" artisan route:cache && "$PHP" artisan view:cache
chmod -R u+rwX storage bootstrap/cache
echo; echo "Terminé. Ouvrez $URL"
