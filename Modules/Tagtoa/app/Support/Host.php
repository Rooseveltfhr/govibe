<?php

namespace Modules\Tagtoa\App\Support;

use Illuminate\Support\Collection;
use Modules\Tagtoa\App\Models\Host\HostVcard;

/**
 * TAGTOA — LA porte unique vers l'application qui l'héberge (Biztap aujourd'hui, une application autonome demain).
 *
 * Tout ce que TAGTOA emprunte à l'hôte passe ICI et nulle part ailleurs : le compte et l'utilisateur connectés, le rôle super-admin,
 * les cartes de visite. Un test (HostSeamTest) interdit toute nouvelle référence directe — c'est ce qui rend possible de séparer
 * TAGTOA de Biztap : changer d'hôte = réécrire cette classe, pas 100 fichiers.
 *
 * Comportement actuel STRICTEMENT inchangé : on utilise les helpers de l'hôte quand ils existent, sinon l'utilisateur authentifié.
 */
final class Host
{
    /** Le COMPTE connecté (le propriétaire, pas le commerce). */
    public static function accountId(): ?string
    {
        if (function_exists('getLogInTenantId')) {
            try {
                return getLogInTenantId();
            } catch (\Throwable $e) {
                // helper indisponible : on continue avec l'utilisateur
            }
        }

        return optional(auth()->user())->tenant_id;
    }

    /** L'utilisateur connecté. */
    public static function user()
    {
        if (function_exists('getLogInUser')) {
            try {
                return getLogInUser();
            } catch (\Throwable $e) {
                // ignore
            }
        }

        return auth()->user();
    }

    /** Le fondateur de la plateforme ? Faux au moindre doute (rôle indisponible → comportement sûr). */
    public static function isSuperAdmin($user = null): bool
    {
        try {
            $user ??= self::user() ?: auth()->user();

            return (bool) ($user && method_exists($user, 'hasRole') && $user->hasRole('super_admin'));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Classe des cartes de visite : celle de l'hôte si elle existe, sinon le modèle lecture seule de TAGTOA. */
    public static function vcardClass(): string
    {
        return class_exists(\App\Models\Vcard::class) ? \App\Models\Vcard::class : HostVcard::class;
    }

    /**
     * Cartes de visite du commerce COURANT (id, name), pour les listes déroulantes des formulaires. Jamais une exception :
     * table absente (application autonome, test) → liste vide.
     */
    public static function vcards(): Collection
    {
        try {
            $classe = self::vcardClass();

            return $classe::query()->where('tenant_id', Tenant::id())->orderBy('name')->get(['id', 'name']);
        } catch (\Throwable $e) {
            return collect();
        }
    }
}
