#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# djounes-banniere-scrub.sh — la bannière « scrubs » (visuel 02-scrubs.png)
# pointe sur l'ensemble scrub publié.
#
# Le produit est trouvé en base, pas deviné : publié ET nom contenant
# « scrub ». S'il y en a zéro ou plusieurs, rien n'est changé et la liste est
# affichée. Sauvegarde de la table frontends avant, page vérifiée à 200 après,
# restauration sinon.
# ---------------------------------------------------------------------------
set -uo pipefail

DOM="${DOMAIN:-djounes.com}"
STAMP=$(date +%Y%m%d%H%M%S)
grp() { echo "::group::$*"; }
egrp() { echo "::endgroup::"; }

PUB="$HOME/domains/$DOM/public_html"; APP="$PUB/core"; ENVF="$APP/.env"
[ -f "$APP/artisan" ] || { echo "::error::application introuvable"; exit 1; }
val() { grep "^$1=" "$ENVF" 2>/dev/null | head -1 | cut -d= -f2- | tr -d '"'; }
DBN=$(val DB_DATABASE); DBU=$(val DB_USERNAME); DBP=$(val DB_PASSWORD); DBH=$(val DB_HOST)
SAFE=$(printf '%s' "$DBN" | tr -cd 'A-Za-z0-9_')
CNF=$(mktemp); chmod 600 "$CNF"
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$DBU" "$DBP" "${DBH:-localhost}" > "$CNF"
trap 'rm -f "$CNF"' EXIT

grp "Sauvegarde"
BK="$HOME/djounes-backups"; mkdir -p "$BK"
DUMP="$BK/frontends-$STAMP.sql.gz"
mysqldump --defaults-extra-file="$CNF" --single-transaction "$SAFE" frontends 2>/dev/null | gzip > "$DUMP" \
  || { echo "::error::sauvegarde impossible — rien n'est écrit."; exit 1; }
echo "table frontends : $DUMP"
egrp

grp "Bannière scrubs → ensemble publié"
CIBLE=$(cd "$APP" && php <<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Frontend; use App\Models\Product;

$scrubs = Product::where('name', 'like', '%scrub%')->orderBy('id')->get(['id','name','slug','is_published']);
foreach ($scrubs as $p) fwrite(STDERR, "  #{$p->id} publié={$p->is_published} /product/{$p->slug} ({$p->name})\n");
$pub = $scrubs->where('is_published', 1)->values();
if ($pub->count() !== 1) { fwrite(STDERR, "  → {$pub->count()} ensemble(s) scrub publié(s) : il en faut exactement un. Rien n'est changé.\n"); exit(2); }
$lien = '/product/' . $pub[0]->slug;

$touchees = 0;
foreach (Frontend::where('data_keys', 'banner.element')->orderBy('id')->get() as $f) {
    $d = $f->data_values;
    $d = (is_object($d) || is_array($d)) ? (object) $d : json_decode((string) $d);
    if (!$d || ($d->slider ?? null) !== '02-scrubs.png' || !property_exists($d, 'link')) continue;
    fwrite(STDERR, "  bannière #{$f->id} : {$d->link} → $lien\n");
    $d->link = $lien; $f->data_values = $d; $f->save(); $touchees++;
}
if (!$touchees) { fwrite(STDERR, "  aucune bannière 02-scrubs.png trouvée\n"); exit(3); }
echo $lien;
PHP
)
RC=$?
[ "$RC" = "0" ] || { echo "::error::rien n'a été changé (code $RC)"; exit 1; }
egrp

grp "Vérification"
( cd "$APP" && php artisan optimize:clear >/dev/null 2>&1 ) || true
C1=$(curl -sS -o /dev/null -m 25 -w '%{http_code}' "https://$DOM$CIBLE" 2>/dev/null)
C2=$(curl -sS -o /dev/null -m 25 -w '%{http_code}' "https://$DOM/" 2>/dev/null)
HTML=$(curl -sS -m 25 "https://$DOM/" 2>/dev/null)
echo "https://$DOM$CIBLE → $C1"
echo "https://$DOM/ → $C2"
case "$HTML" in *"$CIBLE"*) echo "le lien apparaît bien dans le carrousel de l'accueil";; *) echo "::warning::lien absent du HTML de l'accueil";; esac
if [ "$C1" != "200" ] || [ "$C2" != "200" ]; then
  echo "::error::vérification échouée — restauration de la table frontends."
  gunzip -c "$DUMP" | mysql --defaults-extra-file="$CNF" "$SAFE" 2>&1 | head -3
  ( cd "$APP" && php artisan optimize:clear >/dev/null 2>&1 ) || true
  exit 1
fi
egrp
echo "Terminé."
