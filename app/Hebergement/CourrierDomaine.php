<?php

namespace App\Hebergement;

/**
 * Un nom qui sert déjà ailleurs a déjà un propriétaire au travail.
 *
 * L'ouvrir sur un serveur partagé y détournerait les messages que les autres
 * sites hébergés lui envoient : c'est à une personne de vérifier la demande.
 */
class CourrierDomaine
{
    public function sertAilleurs(string $domaine, string $notreIp): bool
    {
        // Sans MX, le courrier va à l'adresse du site : elle compte aussi.
        return $this->lire($domaine, DNS_MX) !== []
            || array_diff(array_column($this->lire($domaine, DNS_A), 'ip'), [$notreIp]) !== []
            || array_diff(array_column($this->lire($domaine, DNS_AAAA), 'ipv6'), [$notreIp]) !== [];
    }

    /** @return array<int, array<string, mixed>> Vide si le nom n'existe pas */
    protected function lire(string $domaine, int $type): array
    {
        $reponse = @dns_get_record($domaine, $type);

        if ($reponse === false) {
            throw new ServeurException("Le DNS de {$domaine} ne répond pas : propriétaire non vérifié.");
        }

        return $reponse;
    }
}
