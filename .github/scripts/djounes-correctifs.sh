#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# djounes-correctifs.sh — corrige les erreurs relevées par scan_erreurs.
#
# 1. sort() sur null (177 occurrences) : les points d'entrée AJAX « stock par
#    variante » et « images par variante » tombent en 500 quand on les appelle
#    sans options choisies (robots, liens directs). On renvoie une réponse
#    propre au lieu d'un crash, et le helper tolère une entrée vide.
# 2. Bannière #42 → /product/nurse-scrub-set : produit dépublié, lien en 404.
#    Redirigée vers le catalogue, seule destination sûre tant qu'aucune tenue
#    n'est publiée.
#
# Chaque remplacement doit trouver son texte EXACTEMENT une fois, sinon rien
# n'est écrit. Sauvegarde avant, php -l après, vérification HTTP, restauration
# automatique en cas d'échec.
# ---------------------------------------------------------------------------
set -uo pipefail

DOM="${DOMAIN:-djounes.com}"
STAMP=$(date +%Y%m%d%H%M%S)
grp() { echo "::group::$*"; }
egrp() { echo "::endgroup::"; }

PUB="$HOME/domains/$DOM/public_html"; APP="$PUB/core"; ENVF="$APP/.env"
[ -f "$APP/artisan" ] || { echo "::error::application introuvable"; exit 1; }
H="$APP/app/Http/Helpers/helpers.php"
C="$APP/app/Http/Controllers/ProductController.php"
val() { grep "^$1=" "$ENVF" 2>/dev/null | head -1 | cut -d= -f2- | tr -d '"'; }
DBN=$(val DB_DATABASE); DBU=$(val DB_USERNAME); DBP=$(val DB_PASSWORD); DBH=$(val DB_HOST)
SAFE=$(printf '%s' "$DBN" | tr -cd 'A-Za-z0-9_')

grp "Sauvegardes"
BK="$HOME/djounes-backups"; mkdir -p "$BK"
cp -a "$H" "$BK/helpers.php-$STAMP"; cp -a "$C" "$BK/ProductController.php-$STAMP"
CNF=$(mktemp); chmod 600 "$CNF"
printf '[client]\nuser=%s\npassword=%s\nhost=%s\n' "$DBU" "$DBP" "${DBH:-localhost}" > "$CNF"
DUMP="$BK/frontends-$STAMP.sql.gz"
mysqldump --defaults-extra-file="$CNF" --single-transaction "$SAFE" frontends 2>/dev/null | gzip > "$DUMP" \
  || { echo "::error::sauvegarde impossible — rien n'est écrit."; rm -f "$CNF"; exit 1; }
echo "fichiers + table frontends sauvegardés ($STAMP)"
egrp

restaurer() {
  cp -a "$BK/helpers.php-$STAMP" "$H"; cp -a "$BK/ProductController.php-$STAMP" "$C"
  gunzip -c "$DUMP" | mysql --defaults-extra-file="$CNF" "$SAFE" 2>&1 | head -3
  ( cd "$APP" && php artisan optimize:clear >/dev/null 2>&1 ) || true
}

grp "1. sort() sur null — correctif du code"
echo "-- contexte actuel de geStockByVariant --"
grep -n "function geStockByVariant" -A 8 "$C" | head -12
H="$H" C="$C" php <<'PHP'
<?php
function remplace(string $f, string $avant, string $apres, string $nom): bool {
    $s = file_get_contents($f);
    if (strpos($s, $apres) !== false) { echo "  $nom : déjà appliqué\n"; return true; }
    $n = substr_count($s, $avant);
    if ($n !== 1) { echo "  $nom : texte attendu trouvé $n fois — NON appliqué\n"; return false; }
    file_put_contents($f, str_replace($avant, $apres, $s));
    echo "  $nom : appliqué\n"; return true;
}
$H = getenv('H'); $C = getenv('C'); $ok = true;

// Le helper tolère une entrée absente au lieu de faire planter la requête.
$ok = remplace($H,
  "function prepareAttributeValues(\$attributeValues) {\n    sort(\$attributeValues);",
  "function prepareAttributeValues(\$attributeValues) {\n    \$attributeValues = is_array(\$attributeValues) ? \$attributeValues : []; // DJOUNES: entrée absente → []\n    sort(\$attributeValues);",
  'helpers.php prepareAttributeValues') && $ok;

// Correctif du correctif : la garde du stock lisait attribute_values alors
// que geStockByVariant reçoit le paramètre « variant » — elle refusait aussi
// les vrais clients. On la réaligne si elle est déjà en place.
$s = file_get_contents($C);
$faux = "if (!is_array(\$request->attribute_values) || !count(\$request->attribute_values)) {\n            return response()->json(['status' => 'error', 'message' => ['error' => ['Please select the product options']]], 422);\n        }\n        \$product         = Product::where('slug', \$slug)->first();";
if (substr_count($s, $faux) === 1) {
    $bon = "if (!is_array(\$request->variant) || !count(\$request->variant)) {\n            return response()->json(['status' => 'error', 'message' => ['error' => ['Please select the product options']]], 422);\n        }\n        \$product         = Product::where('slug', \$slug)->firstOrFail(); // DJOUNES: 404 au lieu d'un null";
    file_put_contents($C, str_replace($faux, $bon, $s));
    echo "  geStockByVariant : garde réalignée sur « variant »\n";
}

// Stock par variante : sans options choisies, réponse 422 propre.
$s = file_get_contents($C);
if (strpos($s, 'DJOUNES: options manquantes (stock)') !== false) {
    echo "  geStockByVariant : déjà appliqué\n";
} elseif (preg_match('/(public function geStockByVariant\([^)]*\)\s*\{)/', $s, $m) && substr_count($s, $m[1]) === 1) {
    $garde = $m[1] . "\n        // DJOUNES: options manquantes (stock) — 422 au lieu d'un crash sort(null)\n"
           . "        if (!is_array(\$request->variant) || !count(\$request->variant)) {\n"
           . "            return response()->json(['status' => 'error', 'message' => ['error' => ['Please select the product options']]], 422);\n"
           . "        }";
    file_put_contents($C, str_replace($m[1], $garde, $s));
    echo "  geStockByVariant : appliqué\n";
} else { echo "  geStockByVariant : signature introuvable — NON appliqué\n"; $ok = false; }

// Images par variante : JSON absent ou invalide, et produit inexistant.
$ok = remplace($C,
  "        \$attributeArray = json_decode(\$request->attribute_values);\n        sort(\$attributeArray);",
  "        \$attributeArray = json_decode((string) \$request->attribute_values);\n        // DJOUNES: options manquantes (images) — 422 au lieu d'un crash sort(null)\n        if (!is_array(\$attributeArray) || !count(\$attributeArray)) {\n            return response()->json(['status' => 'error', 'message' => ['error' => ['Please select the product options']]], 422);\n        }\n        sort(\$attributeArray);",
  'getImagesByVariant (options)') && $ok;
$ok = remplace($C,
  "        \$product = Product::with('galleryImages', 'displayImage')->find(\$productId);",
  "        \$product = Product::with('galleryImages', 'displayImage')->findOrFail(\$productId); // DJOUNES: 404 au lieu d'un null",
  'getImagesByVariant (produit)') && $ok;

exit($ok ? 0 : 3);
PHP
RC=$?
php -l "$H" | tail -1; php -l "$C" | tail -1
if [ "$RC" != "0" ] || ! php -l "$H" >/dev/null 2>&1 || ! php -l "$C" >/dev/null 2>&1; then
  echo "::error::correctif du code incomplet ou invalide — restauration."; restaurer; rm -f "$CNF"; exit 1
fi
egrp

grp "2. Bannière vers un produit dépublié"
cd "$APP" && php <<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Frontend; use App\Models\Product;
$publies = Product::where('is_published', 1)->pluck('slug')->all();
foreach (Frontend::where('data_keys', 'banner.element')->orderBy('id')->get() as $f) {
    $d = $f->data_values;
    $d = (is_object($d) || is_array($d)) ? (object) $d : json_decode((string) $d);
    if (!$d || !property_exists($d, 'link') || !is_string($d->link)) continue;
    if (preg_match('~^/product/([^/?#]+)~', $d->link, $m) && !in_array($m[1], $publies, true)) {
        echo "  #{$f->id} : {$d->link} (produit non publié) → /products\n";
        $d->link = '/products';
        $f->data_values = $d; $f->save();
    }
}
echo "  vérification terminée\n";
PHP
cd - >/dev/null
egrp

grp "Vidage des caches et vérification"
( cd "$APP" && php artisan optimize:clear 2>&1 | head -3 ) || true
OK=1
for p in "" "products" "product/compression-socks" "product/soap-bar"; do
  c=$(curl -sS -o /dev/null -m 25 -w '%{http_code}' "https://$DOM/$p" 2>/dev/null)
  echo "https://$DOM/$p → $c"; [ "$c" = "200" ] || OK=0
done
# Les deux points d'entrée qui plantaient : appelés sans options, ils doivent
# répondre proprement (4xx), plus jamais 500.
S=$(curl -sS -o /dev/null -m 25 -w '%{http_code}' -H 'X-Requested-With: XMLHttpRequest' \
     "https://$DOM/product/compression-socks/stock-by-variant" 2>/dev/null)
echo "stock-by-variant sans options → $S"; [ "$S" = "500" ] && OK=0
IMG=$(cd "$APP" && php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo route("product.variant.image",[2,1]);' 2>/dev/null)
if [ -n "$IMG" ]; then
  I=$(curl -sS -o /dev/null -m 25 -w '%{http_code}' -H 'X-Requested-With: XMLHttpRequest' "$IMG" 2>/dev/null)
  echo "variant-image sans options → $I"; [ "$I" = "500" ] && OK=0
fi
# Et surtout : un vrai choix de variante doit toujours fonctionner.
REAL=$(cd "$APP" && php -r '
  require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $v = App\Models\ProductVariant::whereHas("product", function($q){ $q->where("is_published",1); })->where("is_published",1)->first();
  if (!$v) exit;
  $ids = is_array($v->attribute_values) ? $v->attribute_values : json_decode($v->attribute_values, true);
  echo $v->product->slug, "|", http_build_query(["variant"=>$ids]);' 2>/dev/null)
if [ -n "$REAL" ]; then
  SL=${REAL%%|*}; QS=${REAL#*|}
  RB=$(curl -sS -m 25 -w '\n%{http_code}' -H 'X-Requested-With: XMLHttpRequest' "https://$DOM/product/$SL/stock-by-variant?$QS" 2>/dev/null)
  RC=$(printf '%s' "$RB" | tail -1)
  echo "stock-by-variant avec un vrai choix ($SL) → $RC : $(printf '%s' "$RB" | head -1 | cut -c1-160)"
  [ "$RC" = "200" ] || OK=0
fi
if [ "$OK" != "1" ]; then
  echo "::error::vérification échouée — restauration complète."; restaurer; rm -f "$CNF"; exit 1
fi
rm -f "$CNF"
echo "Retour en arrière : fichiers *-$STAMP et $DUMP dans $BK"
egrp
echo "Terminé."
