<?php

namespace App\Services;

use App\Models\Client;

class DossierClient
{
    /**
     * La fiche client d'une commande : celle qui porte la même adresse, sinon
     * une nouvelle.
     *
     * Le rapprochement se fait sur l'adresse exacte en minuscules. Rapprocher
     * « à peu près » ferait facturer une commande au dossier d'un tiers.
     */
    public function trouverOuCreer(
        string $email,
        string $nom,
        ?string $entreprise,
        string $telephone,
        string $source,
    ): Client {
        $existant = Client::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();

        if ($existant) {
            return $existant;
        }

        return Client::create([
            // L'énumération de la colonne n'accepte que ces valeurs : une
            // entreprise est « company », un particulier « individual ».
            'type' => filled($entreprise) ? 'company' : 'individual',
            'name' => $entreprise ?: $nom,
            'email' => $email,
            'phone' => $telephone,
            'status' => 'active',
            'source' => $source,
        ]);
    }
}
