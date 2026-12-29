<?php

namespace App\Hebergement;

/**
 * Un nom qui reçoit déjà du courrier a déjà un propriétaire au travail.
 *
 * L'ouvrir sur un serveur partagé y détournerait les messages que les autres
 * sites hébergés lui envoient : c'est à une personne de vérifier la demande.
 */
class CourrierDomaine
{
    public function recuAilleurs(string $domaine): bool
    {
        // Liste vide : pas de courrier, ou nom inexistant. Faux : le DNS n'a pas répondu.
        $mx = @dns_get_record($domaine, DNS_MX);

        if ($mx === false) {
            throw new ServeurException("Le DNS de {$domaine} ne répond pas : propriétaire non vérifié.");
        }

        return $mx !== [];
    }
}
