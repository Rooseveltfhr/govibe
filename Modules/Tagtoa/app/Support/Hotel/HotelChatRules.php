<?php

namespace Modules\Tagtoa\App\Support\Hotel;

/**
 * TAGTOA HÔTEL (HC-1) — règles de la conversation invité ↔ réception. Fonctions pures et constantes :
 * tout ce qui borne le spam, la durée de vie et la forme d'un message est ici, testable sans base.
 */
final class HotelChatRules
{
    public const BODY_MAX = 500;

    /** Un lien de conversation cesse de fonctionner après ce délai sans activité (jours). */
    public const GUEST_DAYS = 14;

    /** Rétention : les messages d'une conversation inactive depuis ce délai sont EFFACÉS (jours). */
    public const PURGE_DAYS = 30;

    /** Messages d'invité au plus par conversation : un lien partagé ne doit pas devenir un canal de spam. */
    public const GUEST_MSG_MAX = 300;

    /** Plafonds par heure : conversations créées par support (chambre) et par hôtel, messages par conversation et par hôtel. */
    public const START_PER_STAND_HOURLY = 6;
    public const START_PER_HOTEL_HOURLY = 200;
    public const MSG_PER_THREAD_HOURLY = 120;
    public const MSG_PER_HOTEL_HOURLY = 3000;

    /** Messages renvoyés par appel de lecture, et à l'ouverture de la page. */
    public const FEED_MAX = 100;
    public const PAGE_MAX = 200;

    /** Conversations affichées sur l'écran du personnel. */
    public const BOARD_MAX = 100;

    /** Texte d'un message : espaces superflus retirés, caractères de contrôle supprimés, longueur bornée. Vide ou illisible → null. */
    public static function cleanBody(?string $body): ?string
    {
        if ($body === null) {
            return null;
        }
        // Tabulation → espace ; contrôles (hors retour à la ligne) et marques de direction du texte supprimés
        // (une marque RTL permet de faire passer un texte pour un autre). On GARDE le joint de largeur nulle : sans lui,
        // les emojis composés (famille, drapeaux…) se disloquent.
        $body = str_replace(["\t", "\r"], [' ', ''], $body);
        $body = preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $body) ?? '';
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? '';
        $body = trim($body);

        return $body === '' ? null : mb_substr($body, 0, self::BODY_MAX);
    }

    /** Identifiant généré par l'appareil : un UUID (v4 attendu, toute forme hexadécimale canonique acceptée). */
    public static function validUuid(?string $uuid): bool
    {
        return is_string($uuid) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid);
    }

    /** Curseur de lecture : entier ≥ 0, jamais négatif, borné pour ne rien casser. */
    public static function cursor(mixed $since): int
    {
        return is_numeric($since) ? max(0, min((int) $since, PHP_INT_MAX - 1)) : 0;
    }
}
