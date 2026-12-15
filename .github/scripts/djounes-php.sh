#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# djounes-php.sh — remettre djounes.com sur PHP 8.3 côté web.
#
# Panne du 10 décembre 2026 : le serveur web (LiteSpeed) sert le domaine en
# PHP 5.6.40 alors que l'application est en Laravel 11 (PHP >= 8.2). Chaque
# requête meurt sur une erreur d'analyse dans index.php, avant Laravel : 500
# vide, journal Laravel muet. Le CLI, lui, est en 8.3 — d'où « ça marche en
# ligne de commande ».
#
# Correctif : un bloc délimité en tête de .htaccess qui désigne le PHP 8.3.
# La syntaxe dépend de l'hébergeur ; on essaie les variantes connues une par
# une, chacune vérifiée par une sonde (fichier au nom aléatoire, supprimé
# aussitôt) : la version vue par le web doit être 8.3 ET l'accueil doit
# répondre 200. Sinon, .htaccess est restauré à l'identique.
#
# Le vrai réglage durable reste dans le panneau (DirectAdmin → Domain Setup →
# djounes.com → version PHP 8.3) : ce bloc rétablit le site en attendant, et
# reste sans effet nuisible une fois le panneau corrigé.
# ---------------------------------------------------------------------------
set -uo pipefail

DOM="${DOMAIN:-djounes.com}"
STAMP=$(date +%Y%m%d%H%M%S)
grp() { echo "::group::$*"; }
egrp() { echo "::endgroup::"; }

PUB="$HOME/domains/$DOM/public_html"
HT="$PUB/.htaccess"
[ -f "$PUB/core/artisan" ] || { echo "::error::application introuvable"; exit 1; }
DEB="# ===== DJOUNES : version PHP du web — DEBUT ====="
FIN="# ===== DJOUNES : version PHP du web — FIN ====="

grp "Constat avant correctif"
BK="$HOME/djounes-backups"; mkdir -p "$BK"
cp -a "$HT" "$BK/htaccess-$STAMP" && echo ".htaccess sauvegardé : $BK/htaccess-$STAMP"
echo "-- sélecteur PHP CloudLinux (lecture) --"
selectorctl --user-current 2>/dev/null | head -3 || echo "(selectorctl indisponible)"
egrp

TOK="djphp-$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"
PF="$PUB/$TOK.php"
sonde() {
  printf '%s\n' '<?php echo PHP_VERSION;' > "$PF"; chmod 644 "$PF"
  V=$(curl -sS -m 20 "https://$DOM/$TOK.php" 2>/dev/null | head -c 20)
  rm -f "$PF"
  printf '%s' "$V"
}
accueil() { curl -sS -o /dev/null -m 25 -w '%{http_code}' "https://$DOM/" 2>/dev/null; }

# Retire un éventuel bloc précédent, sans toucher au reste du fichier.
base_sans_bloc() {
  awk -v d="$DEB" -v f="$FIN" '$0==d{s=1;next} $0==f{s=0;next} !s{print}' "$BK/htaccess-$STAMP"
}

grp "Essai des syntaxes"
echo "avant : PHP du web = $(sonde), accueil = $(accueil)"
OK=""
i=0
while IFS= read -r LIGNE; do
  [ -n "$LIGNE" ] || continue
  i=$((i+1))
  { echo "$DEB"; printf '%b\n' "$LIGNE"; echo "$FIN"; base_sans_bloc; } > "$HT.new" && mv "$HT.new" "$HT"
  chmod 644 "$HT"
  sleep 2
  V=$(sonde); C=$(accueil)
  echo "variante $i : PHP du web = ${V:-?}, accueil = $C"
  case "$V" in
    8.3*) if [ "$C" = "200" ]; then OK="$i"; break; fi ;;
  esac
done <<'VARIANTES'
AddHandler application/x-httpd-alt-php83___lsphp .php .php8 .phtml
<IfModule Litespeed>\nAddHandler application/x-lsphp83 .php\n</IfModule>
<FilesMatch "\\.(php|phtml)$">\nSetHandler application/x-httpd-alt-php83\n</FilesMatch>
AddType application/x-httpd-php83 .php
VARIANTES
egrp

grp "Résultat"
if [ -n "$OK" ]; then
  echo "PHP 8.3 rétabli côté web avec la variante $OK."
  echo "-- bloc posé en tête de .htaccess --"; sed -n "1,/$FIN/p" "$HT"
  for p in "" "products" "product/nurse-scrub-set"; do
    echo "https://$DOM/$p → $(curl -sS -o /dev/null -m 25 -w '%{http_code}' "https://$DOM/$p" 2>/dev/null)"
  done
  ( cd "$PUB/core" && php artisan optimize:clear 2>&1 | head -3 ) || true
  echo "Retour en arrière : cp -a $BK/htaccess-$STAMP $HT"
else
  echo "::error::aucune syntaxe .htaccess n'a fait passer le web en PHP 8.3 — .htaccess restauré à l'identique."
  cp -a "$BK/htaccess-$STAMP" "$HT"
  echo "après restauration : accueil = $(accueil)"
  echo "→ Réglage à faire dans le panneau : DirectAdmin → Domain Setup → $DOM → PHP 8.3"
  echo "  (ou « Select PHP Version » → 8.3), ou ticket à l'hébergeur."
  rm -f "$PF"
  exit 1
fi
rm -f "$PF"
egrp
echo "Terminé."
