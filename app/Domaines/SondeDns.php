<?php

namespace App\Domaines;

use App\Domaines\Registraires\RegistraireException;

/** Un nom qui a des serveurs DNS est déjà enregistré ; l'inverse n'est pas sûr. */
class SondeDns
{
    public function estDelegue(string $nom): bool
    {
        // Un tableau vide est une vraie réponse négative. « false » est une panne :
        // la prendre pour un nom libre ferait payer un domaine déjà pris.
        $reponse = @dns_get_record($nom.'.', DNS_NS);

        if ($reponse === false) {
            throw new RegistraireException("Le DNS de {$nom} ne répond pas.", RegistraireException::TEMPORAIRE);
        }

        return $reponse !== [];
    }
}
