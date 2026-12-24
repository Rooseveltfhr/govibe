<?php

namespace App\Domaines;

/** Un nom qui a des serveurs DNS est déjà enregistré ; l'inverse n'est pas sûr. */
class SondeDns
{
    public function estDelegue(string $nom): bool
    {
        return checkdnsrr($nom.'.', 'NS');
    }
}
