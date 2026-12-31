<?php

namespace Modules\Tagtoa\App\Support;

use Modules\Tagtoa\App\Models\Business\Business;

/**
 * TAGTOA — quelles fonctions un COMMERCE reçoit, selon son métier.
 *
 * Le marchand choisit un métier (restaurant, hôtel, quincaillerie…) en créant son
 * commerce. Ce choix décide de ce qu'il voit et de ce qu'il peut utiliser : une
 * quincaillerie n'a ni plan de salle ni écran cuisine, un restaurant n'a pas de
 * chambres. Avant cette classe, la règle était éparpillée (huit contrôleurs
 * testaient `type === 'hotel'` chacun de leur côté, la barre latérale montrait le
 * reste à tout le monde) : rien ne disait, EN UN SEUL ENDROIT, qui reçoit quoi.
 *
 * Deux lecteurs, une seule source :
 *  - la barre latérale (DashboardModules) cache ce qui ne sert pas ce métier ;
 *  - le middleware RequireFeature REFUSE côté serveur ce qui ne le concerne pas
 *    (cacher un lien n'est pas une protection : l'URL reste tapable).
 *
 * Règle de prudence : un commerce dont le métier est inconnu ou illisible (compte
 * qui n'a pas encore créé son commerce, ancien compte) garde TOUT, sauf l'hôtel.
 * On ne retire jamais un outil à quelqu'un parce qu'une ligne manque.
 *
 * Ce n'est PAS une frontière de sécurité entre commerces : l'isolation des
 * données est celle de BelongsToTenant. Ici on décide de ce que CE commerce
 * utilise, jamais de ce qu'il a le droit de lire chez un autre.
 */
final class BusinessFeatures
{
    /** Fonction => ce qu'elle ouvre (sert à documenter et à tester). */
    public const FEATURES = [
        'tables'   => 'Plan de salle : tables vérifiées par QR/NFC',
        'kitchen'  => 'Écran cuisine et écran caisse du service',
        'delivery' => 'Livraison : zones, livreurs, frais',
        'lots'     => 'Lots et dates de péremption',
        'barcodes' => 'Codes-barres et étiquettes d\'article',
        'hotel'    => 'Hôtel : chambres, tarifs, réservations, demandes, messagerie',
    ];

    /**
     * Métier => fonctions. Toute clé de Menu::TYPES doit figurer ici (un test le
     * garantit) : un métier ajouté sans ligne ne recevrait rien, en silence.
     */
    public const MAP = [
        'restaurant'    => ['tables', 'kitchen', 'delivery', 'lots'],
        'cafe'          => ['tables', 'kitchen', 'delivery', 'lots'],
        'bar'           => ['tables', 'kitchen', 'delivery', 'lots'],
        'club'          => ['tables', 'kitchen', 'lots'],
        'lounge'        => ['tables', 'kitchen', 'delivery', 'lots'],
        // L'hôtel peut avoir restaurant et bar : un seul menu, mêmes écrans de service.
        'hotel'         => ['hotel', 'tables', 'kitchen', 'delivery', 'lots'],
        'pharmacy'      => ['delivery', 'lots', 'barcodes'],
        'clinic'        => ['lots'],
        'boutique'      => ['delivery', 'barcodes'],
        'quincaillerie' => ['delivery', 'barcodes'],
        'salon'         => [],
        'service'       => [],
        // « Autre » : ce qui ne rentre dans aucune case garde tout, sauf l'hôtel.
        'other'         => ['tables', 'kitchen', 'delivery', 'lots', 'barcodes'],
    ];

    /** Le métier reçoit-il cette fonction ? `null` = métier inconnu : tout sauf l'hôtel. */
    public static function allows(?string $type, string $feature): bool
    {
        if (! isset(self::FEATURES[$feature])) {
            // Une fonction inconnue est une faute de frappe : on refuse plutôt que d'ouvrir.
            return false;
        }

        if ($type === null || ! isset(self::MAP[$type])) {
            return $feature !== 'hotel';
        }

        return in_array($feature, self::MAP[$type], true);
    }

    /** Métier du commerce COURANT (jamais lu dans la requête). `null` si illisible. */
    public static function currentType(): ?string
    {
        try {
            $id = Tenant::id();
            if ($id === null || $id === '') {
                return null;
            }

            $type = Business::whereKey($id)->value('type');

            return is_string($type) && $type !== '' ? $type : null;
        } catch (\Throwable $e) {
            return null; // test sans base, page publique
        }
    }

    public static function currentAllows(string $feature): bool
    {
        return self::allows(self::currentType(), $feature);
    }
}
