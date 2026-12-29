#!/usr/bin/env bash
# TAGTOA — déploiement par releases, SANS interruption de service et avec retour arrière.
#
#   tagtoa-deploy release [--zip fichier.zip | --tag vX.Y.Z] [--force]
#   tagtoa-deploy rollback
#   tagtoa-deploy status
#
# À lancer avec l'utilisateur du domaine (ex. « admin »), jamais en root. Lit  <racine>/deploy.conf  (voir README.md).
# Disposition sur le serveur :
#   <racine>/releases/<version>/{tagtoa-app,public_html}   une release = un dossier complet (vendor inclus)
#   <racine>/current                                       lien vers la release active (changé d'un coup, atomique)
#   <racine>/shared/{.env,storage}                         ce qui survit aux releases (secrets, images, sauvegardes)
#   <racine>/public_html                                   dossier web (index.php + ressources, copiés depuis la release)
#
# Règles de sûreté (dans l'ordre) : verrou → vérification du paquet (sha256) → .env cohérent avec l'environnement →
# SAUVEGARDE de la base → migrations → caches → bascule → test de santé → retour arrière automatique si KO.
# Les migrations doivent rester compatibles avec la version précédente (on ajoute avant de retirer) : c'est ce qui
# rend le retour arrière du code possible sans toucher à la base.
set -euo pipefail

RACINE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
[ -f "$RACINE/deploy.conf" ] || RACINE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"   # script posé directement dans la racine
CONF="${TAGTOA_DEPLOY_CONF:-$RACINE/deploy.conf}"
[ -f "$CONF" ] || { echo "ERREUR : $CONF introuvable (voir deploy/README.md)."; exit 1; }
# shellcheck disable=SC1090
. "$CONF"

: "${TAGTOA_ENV:?deploy.conf : TAGTOA_ENV (production|sandbox) manquant}"
case "$TAGTOA_ENV" in production|sandbox) ;; *) echo "ERREUR : TAGTOA_ENV doit valoir production ou sandbox."; exit 1;; esac
PHP="${PHP:-php}"
KEEP="${KEEP:-5}"
GITHUB_REPO="${GITHUB_REPO:-}"
GITHUB_API="${GITHUB_API:-https://api.github.com}"   # surchargé par le test automatisé uniquement
TOKEN_FILE="${TOKEN_FILE:-}"
# La sauvegarde est OBLIGATOIRE en production ; en sandbox on peut l'assouplir (données jetables).
if [ "$TAGTOA_ENV" = production ]; then BACKUP_REQUIRED=1; else BACKUP_REQUIRED="${BACKUP_REQUIRED:-1}"; fi
ENV_ATTENDU=$([ "$TAGTOA_ENV" = production ] && echo production || echo staging)

REL="${RACINE:?}/releases"; SHARED="$RACINE/shared"; WEB="$RACINE/public_html"; LOG="$RACINE/deploy.log"; ETAT="$RACINE/.deploy-state"
mkdir -p "$REL" "$SHARED" "$WEB"

log() { printf '%s [%s] %s\n' "$(date '+%F %T')" "$TAGTOA_ENV" "$*" | tee -a "$LOG" >&2; }
die() {
  log "ÉCHEC : $*"
  # Une release que le serveur est allé chercher et qui a échoué n'est pas retentée en boucle par le cron.
  if [ -n "${TAG_TROUVE:-}" ]; then etat_set bad_tag "$TAG_TROUVE" 2>/dev/null || true; fi
  exit 1
}

# (TAGTOA_ALLOW_ROOT=1 n'existe que pour le test automatisé, qui tourne dans un conteneur en root.)
[ "$(id -u)" -ne 0 ] || [ "${TAGTOA_ALLOW_ROOT:-}" = 1 ] || die "ne pas lancer en root (les fichiers créés seraient illisibles par le serveur web)."
"$PHP" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || die "PHP 8.3 minimum requis (indiquer le bon binaire dans deploy.conf : PHP=...)."

exec 9>"$RACINE/.deploy.lock"
flock -n 9 || die "un autre déploiement est en cours."

etat_get() { [ -f "$ETAT" ] && sed -n "s/^$1=//p" "$ETAT" | head -1 || true; }
etat_set() { # clé valeur
  local tmp; tmp="$(mktemp "$RACINE/.state.XXXXXX")"
  { [ -f "$ETAT" ] && grep -v "^$1=" "$ETAT" || true; echo "$1=$2"; } > "$tmp"; mv "$tmp" "$ETAT"
}
courante() { [ -L "$RACINE/current" ] && basename "$(readlink "$RACINE/current")" || true; }

basculer() { # <nom de release> — change le lien `current` d'un seul coup
  ln -sfn "$REL/$1" "$RACINE/current.new" && mv -Tf "$RACINE/current.new" "$RACINE/current"
}

publier_web() { # copie le dossier public de la release dans le dossier web ; index.php suit le lien current
  local src="$REL/$1/public_html"
  cp -a --no-preserve=ownership "$src/." "$WEB/"
  "$PHP" "$REL/$1/tagtoa-app/deploy/relocate-index.php" "$WEB/index.php" || die "index.php de $1 non réécrit."
  # Les images téléversées vivent dans shared/ : un lien dans le dossier web, créé une fois.
  [ -e "$WEB/storage" ] || [ -L "$WEB/storage" ] || ln -s "$SHARED/storage/app/public" "$WEB/storage"
}

derniere_sauvegarde() { ls -1t "$SHARED"/storage/app/backups/tagtoa-db-* 2>/dev/null | head -1 || true; }

sante() { # 0 = le site répond 200 sur /up
  local url="${HEALTH_URL:-}"
  if [ -z "$url" ]; then url="$(sed -n 's/^APP_URL=//p' "$SHARED/.env" | tr -d "\"'" | head -1)/up"; fi
  [ -n "$url" ] || return 1
  local i; for i in 1 2 3 4 5 6; do
    [ "$(curl -s -o /dev/null -m 15 -w '%{http_code}' "$url" || true)" = 200 ] && return 0
    sleep 2
  done
  return 1
}

# ---------- release ----------

telecharger() { # <tag|""> <dossier> → écrit tagtoa-bundle.zip(+.sha256) dans le dossier
  [ -n "$GITHUB_REPO" ] && [ -f "$TOKEN_FILE" ] || die "GITHUB_REPO et TOKEN_FILE (jeton en LECTURE SEULE) requis dans deploy.conf pour télécharger. Sinon : --zip fichier.zip."
  local api="$GITHUB_API/repos/$GITHUB_REPO" tok; tok="$(tr -d '\r\n ' < "$TOKEN_FILE")"
  local h=(-H "Authorization: Bearer $tok" -H "Accept: application/vnd.github+json" -H "X-GitHub-Api-Version: 2022-11-28")
  local json="$2/releases.json"
  curl -fsS -m 60 "${h[@]}" "$api/releases?per_page=30" -o "$json" || die "GitHub ne répond pas (jeton, réseau ?)."
  # Production : releases « vX.Y.Z » publiées (pas brouillon, pas pré-version). Sandbox : « sandbox-* ».
  local choix; choix="$("$PHP" -r '
    [$f,$env,$tag]=array_slice($argv,1); $r=json_decode(file_get_contents($f),true) ?: [];
    foreach($r as $x){ if(!empty($x["draft"])) continue; $t=(string)($x["tag_name"]??"");
      if($tag!==""){ if($t!==$tag) continue; }
      elseif($env==="production"){ if(!preg_match("/^v\d+\.\d+\.\d+$/",$t)||!empty($x["prerelease"])) continue; }
      else { if(strncmp($t,"sandbox-",8)!==0) continue; }
      $zip=$sha=""; foreach(($x["assets"]??[]) as $a){ if($a["name"]==="tagtoa-bundle.zip")$zip=$a["id"]; if($a["name"]==="tagtoa-bundle.zip.sha256")$sha=$a["id"]; }
      if($zip!==""&&$sha!==""){ echo "$t $zip $sha"; exit(0); } }
    exit(1);' "$json" "$TAGTOA_ENV" "${1:-}")" || die "aucune release ${1:-$([ "$TAGTOA_ENV" = production ] && echo 'vX.Y.Z' || echo 'sandbox-*')} avec son paquet et sa somme de contrôle."
  local tag zip_id sha_id
  read -r tag zip_id sha_id <<<"$choix"
  log "release trouvée : $tag"
  if [ -z "${1:-}" ] && [ -z "${FORCE:-}" ]; then
    [ "$tag" != "$(etat_get tag)" ] || { log "déjà à jour ($tag)."; exit 0; }
    [ "$tag" != "$(etat_get bad_tag)" ] || { log "$tag a déjà échoué : ignorée (pour réessayer : --tag $tag --force)."; exit 0; }
  fi
  curl -fsSL -m 600 "${h[@]}" -H "Accept: application/octet-stream" "$api/releases/assets/$zip_id" -o "$2/tagtoa-bundle.zip" || die "téléchargement du paquet échoué."
  curl -fsSL -m 60  "${h[@]}" -H "Accept: application/octet-stream" "$api/releases/assets/$sha_id" -o "$2/tagtoa-bundle.zip.sha256" || die "téléchargement de la somme de contrôle échoué."
  TAG_TROUVE="$tag"
}

definir() { # fichier clé valeur — sans sed, pour que « / & | » dans un mot de passe ne cassent rien
  "$PHP" -r '[$f,$k,$v]=array_slice($argv,1); $s=file_get_contents($f); $l=$k."=".(preg_match("/[\\s#\"\\\\\$]/",$v)?"\"".addcslashes($v,"\"\\\$")."\"":$v); $s=preg_match("/^".preg_quote($k,"/")."=.*$/m",$s)?preg_replace_callback("/^".preg_quote($k,"/")."=.*$/m",fn()=>$l,$s):$s."\n".$l; file_put_contents($f,$s);' "$1" "$2" "$3"
}

creer_env() { # premier déploiement : fabrique shared/.env depuis le modèle de la release
  local app="$REL/$1/tagtoa-app" modele
  modele="$app/$([ "$TAGTOA_ENV" = production ] && echo .env.example || echo .env.sandbox.example)"
  [ -f "$modele" ] || die "modèle $modele absent du paquet."
  log "premier déploiement : création de shared/.env"
  local db user pass url
  if [ -n "${TAGTOA_NONINTERACTIVE:-}" ]; then
    db="${DB_NAME:?}"; user="${DB_USER:?}"; pass="${DB_PASS-}"; url="${SITE_URL:?}"
  else
    [ -t 0 ] || die "premier déploiement : lancer dans un terminal (les mots de passe sont saisis cachés)."
    read -rp  "Nom de la base MySQL ($TAGTOA_ENV) : " db
    read -rp  "Utilisateur MySQL                  : " user
    read -rsp "Mot de passe MySQL                 : " pass; echo
    read -rp  "Adresse du site (ex. https://tagtoa.com) : " url
  fi
  cp "$modele" "$SHARED/.env"
  definir "$SHARED/.env" DB_DATABASE "$db"; definir "$SHARED/.env" DB_USERNAME "$user"
  definir "$SHARED/.env" DB_PASSWORD "$pass"; definir "$SHARED/.env" APP_URL "$url"
  chmod 600 "$SHARED/.env"
  if [ "$TAGTOA_ENV" = sandbox ]; then
    local su sp
    if [ -n "${TAGTOA_NONINTERACTIVE:-}" ]; then su="${SANDBOX_USER:?}"; sp="${SANDBOX_PASS:?}"
    else read -rp "Utilisateur d'accès au sandbox : " su; read -rsp "Mot de passe d'accès au sandbox : " sp; echo; fi
    local hash; hash="$("$PHP" -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$sp")"
    # Le hash contient des « $ » : il va entre apostrophes simples (Laravel ne l'interprète alors pas).
    "$PHP" -r '[$f,$u,$h]=array_slice($argv,1); $s=file_get_contents($f); $s=preg_replace_callback("/^SANDBOX_USER=.*$/m",fn()=>"SANDBOX_USER=".$u,$s); $s=preg_replace_callback("/^SANDBOX_PASSWORD_HASH=.*$/m",fn()=>"SANDBOX_PASSWORD_HASH=\x27".$h."\x27",$s); file_put_contents($f,$s);' "$SHARED/.env" "$su" "$hash"
  fi
  NOUVEL_ENV=1
}

cmd_release() {
  local zip="" tag="" FORCE_L=""
  while [ $# -gt 0 ]; do case "$1" in
    --zip) zip="${2:?--zip demande un fichier}"; shift 2;; --tag) tag="${2:?--tag demande une étiquette}"; shift 2;;
    --force) FORCE_L=1; FORCE=1; shift;;
    *) die "option inconnue : $1";; esac; done

  tmp="$(mktemp -d "$REL/.tmp.XXXXXX")"   # global : le trap EXIT le lit après le retour de la fonction
  # Au départ (succès ou échec) : le dossier temporaire part, et une release qui n'est PAS devenue active aussi
  # (sinon un échec laisserait un dossier qui bloque la relance de la même version).
  RELEASE_A_NETTOYER=""
  trap 'rm -rf "${tmp:?}"; [ -z "$RELEASE_A_NETTOYER" ] || rm -rf "${RELEASE_A_NETTOYER:?}"' EXIT
  TAG_TROUVE=""
  if [ -z "$zip" ]; then telecharger "$tag" "$tmp"; zip="$tmp/tagtoa-bundle.zip"; else [ -f "$zip" ] || die "$zip introuvable."; fi

  # 1. Somme de contrôle (si fournie à côté du zip) : un paquet tronqué ou modifié ne passe pas.
  local sha="${zip}.sha256"
  if [ -f "$sha" ]; then
    ( cd "$(dirname "$zip")" && sed "s# .*# $(basename "$zip")#" "$sha" | sha256sum -c --status - ) || die "somme de contrôle INVALIDE : paquet corrompu ou modifié."
    log "somme de contrôle vérifiée."
  elif [ -n "$TAG_TROUVE" ]; then die "somme de contrôle absente."
  else log "ATTENTION : aucune somme de contrôle (.sha256) à côté du zip — intégrité non vérifiée."; fi

  # 2. Décompression et contrôle de structure.
  unzip -q "$zip" -d "$tmp/x"
  local app="$tmp/x/tagtoa-app"
  local f; for f in artisan vendor/autoload.php RELEASE .env.example; do [ -e "$app/$f" ] || die "paquet invalide : tagtoa-app/$f manquant."; done
  [ -f "$tmp/x/public_html/index.php" ] || die "paquet invalide : public_html/index.php manquant."
  [ ! -e "$app/.env" ] || die "paquet invalide : contient un .env."
  local version; version="$(sed -n 's/^version=//p' "$app/RELEASE" | head -1 | tr -cd 'A-Za-z0-9._-')"
  [ -n "$version" ] || die "RELEASE sans version."
  local nom="$version"
  if [ -e "$REL/$nom" ]; then
    [ -n "$FORCE_L" ] || die "la release $nom existe déjà (--force pour la refaire)."
    [ "$(courante)" != "$nom" ] || die "$nom est la release ACTIVE : refus de l'écraser."
    rm -rf "${REL:?}/${nom:?}"
  fi
  mv "$tmp/x" "$REL/$nom"
  RELEASE_A_NETTOYER="$REL/$nom"
  local dir="$REL/$nom/tagtoa-app"
  log "release $nom déposée."

  # 3. Ce qui survit aux releases : storage et .env sont partagés.
  if [ ! -d "$SHARED/storage" ]; then mv "$dir/storage" "$SHARED/storage"; else rm -rf "${dir:?}/storage"; fi
  mkdir -p "$SHARED/storage/app/public" "$SHARED/storage/framework/"{cache/data,sessions,views} "$SHARED/storage/logs"
  ln -s "$SHARED/storage" "$dir/storage"
  echo "../../../public_html" > "$dir/.public-path"
  NOUVEL_ENV=""
  [ -f "$SHARED/.env" ] || creer_env "$nom"
  ln -s "$SHARED/.env" "$dir/.env"
  chmod -R u+rwX "$SHARED/storage" "$dir/bootstrap/cache"

  # 4. Garde-fou : le .env doit correspondre à l'environnement de CE serveur.
  local appenv; appenv="$(sed -n 's/^APP_ENV=//p' "$SHARED/.env" | tr -d "\"' " | head -1)"
  [ "$appenv" = "$ENV_ATTENDU" ] || die "APP_ENV=$appenv dans shared/.env, mais ce serveur est « $TAGTOA_ENV » (attendu : $ENV_ATTENDU). La version active n'a pas bougé."
  if [ "$TAGTOA_ENV" = production ]; then
    grep -qE '^APP_DEBUG=false' "$SHARED/.env" || die "production avec APP_DEBUG != false : refusé."
  fi
  if ! grep -q '^APP_KEY=base64:' "$SHARED/.env"; then
    [ -z "$(courante)" ] || die "APP_KEY absente d'un .env existant : on ne la régénère JAMAIS (les sessions et données chiffrées seraient perdues)."
    ( cd "$dir" && "$PHP" artisan key:generate --force >/dev/null )
  fi

  # 5. Sauvegarde de la base AVANT toute migration (rien à sauvegarder au tout premier déploiement).
  if [ -z "$NOUVEL_ENV" ]; then
    if ! ( cd "$dir" && "$PHP" artisan tagtoa:backup-db --if-pending ); then
      if [ "$BACKUP_REQUIRED" = 1 ]; then die "sauvegarde de la base ÉCHOUÉE : migration annulée, la version active n'a pas bougé."; fi
      log "ATTENTION : sauvegarde échouée, poursuite autorisée par BACKUP_REQUIRED=0."
    fi
  fi

  # 6. Migrations (nouvelle release), puis caches.
  ( cd "$dir" && "$PHP" artisan migrate --force ) || die "migration ÉCHOUÉE : la version active n'a pas bougé. Dernière sauvegarde : $(derniere_sauvegarde)"
  ( cd "$dir" && { "$PHP" artisan storage:link >/dev/null 2>&1 || true; } && "$PHP" artisan config:cache >/dev/null && "$PHP" artisan route:cache >/dev/null && "$PHP" artisan view:cache >/dev/null ) || die "construction des caches échouée : la version active n'a pas bougé."

  # 6bis. Pré-vol : la nouvelle release sert de vraies requêtes AVANT d'être activée (le test HTTP après bascule
  # ne suffit pas : un serveur web peut encore servir l'ancien code pendant quelques minutes).
  ( cd "$dir" && "$PHP" deploy/preflight.php ) || die "pré-vol ÉCHOUÉ : la nouvelle version ne démarre pas. Rien n'a été activé, la version active n'a pas bougé."

  # 7. Premier déploiement : le fondateur.
  if [ -n "$NOUVEL_ENV" ]; then
    local admin
    if [ -n "${TAGTOA_NONINTERACTIVE:-}" ]; then admin="${ADMIN_EMAIL:?}"; else read -rp "E-mail du fondateur (super-admin) : " admin; fi
    ( cd "$dir" && "$PHP" artisan tagtoa:super-admin "$admin" ) || die "création du fondateur échouée."
  fi

  # 8. Bascule.
  local avant; avant="$(courante)"
  publier_web "$nom"
  basculer "$nom"
  etat_set previous "$avant"; etat_set current "$nom"
  if [ -n "$TAG_TROUVE" ]; then etat_set tag "$TAG_TROUVE"; echo "$TAG_TROUVE" > "$REL/$nom/.tag"; fi
  RELEASE_A_NETTOYER=""
  log "bascule : ${avant:-<aucune>} → $nom"

  # 9. Santé, sinon retour arrière automatique.
  if ! sante; then
    log "le site ne répond pas (200 sur /up) après la bascule."
    if [ -n "$avant" ] && [ -d "$REL/$avant" ]; then
      publier_web "$avant"; basculer "$avant"; etat_set current "$avant"; etat_set previous ""
      etat_set tag "$(cat "$REL/$avant/.tag" 2>/dev/null || true)"
      RELEASE_A_NETTOYER="$REL/$nom"
      die "RETOUR ARRIÈRE effectué vers $avant. La base n'est pas restaurée (migrations compatibles) ; sauvegarde : $(derniere_sauvegarde)"
    fi
    die "premier déploiement sans version précédente : rien vers quoi revenir. Voir shared/storage/logs."
  fi
  etat_set bad_tag ""
  "$PHP" "$REL/$nom/tagtoa-app/artisan" queue:restart >/dev/null 2>&1 || true

  # 10. Ménage : on garde les N dernières releases (jamais l'active ni la précédente), et ce script est mis à jour.
  local n=0 d
  while IFS= read -r d; do
    n=$((n+1)); [ "$n" -gt "$KEEP" ] || continue
    [ "$d" != "$nom" ] && [ "$d" != "$avant" ] || continue
    rm -rf "${REL:?}/${d:?}"
  done < <(ls -1t "$REL" | grep -v '^\.' || true)
  if [ -f "$dir/deploy/tagtoa-deploy.sh" ]; then
    mkdir -p "$RACINE/bin"
    cp "$dir/deploy/tagtoa-deploy.sh" "$RACINE/bin/.tagtoa-deploy.new" && chmod 755 "$RACINE/bin/.tagtoa-deploy.new" && mv -f "$RACINE/bin/.tagtoa-deploy.new" "$RACINE/bin/tagtoa-deploy"
  fi
  log "TERMINÉ : $nom actif."
}

cmd_rollback() {
  local cur prev; cur="$(courante)"; prev="$(etat_get previous)"
  [ -n "$prev" ] && [ -d "$REL/$prev" ] || die "pas de version précédente disponible."
  publier_web "$prev"; basculer "$prev"
  etat_set current "$prev"; etat_set previous "$cur"
  # Le cron ne doit pas remettre aussitôt la version qu'on vient de quitter.
  etat_set bad_tag "$(etat_get tag)"; etat_set tag "$(cat "$REL/$prev/.tag" 2>/dev/null || true)"
  log "retour arrière manuel : $cur → $prev"
  sante || die "le site ne répond pas après le retour arrière."
  log "TERMINÉ : $prev actif."
}

cmd_status() {
  echo "Environnement : $TAGTOA_ENV"
  echo "Active        : $(courante)"
  echo "Précédente    : $(etat_get previous)"
  echo "Releases      : $(ls -1t "$REL" | grep -v '^\.' | tr '\n' ' ')"
  if sante; then echo "Santé         : OK"; else echo "Santé         : NE RÉPOND PAS"; fi
}

sub="${1:-}"; shift || true
case "$sub" in
  release)  cmd_release "$@";;
  rollback) cmd_rollback;;
  status)   cmd_status;;
  *) echo "Usage : tagtoa-deploy release [--zip f.zip | --tag vX.Y.Z] [--force] | rollback | status"; exit 2;;
esac
