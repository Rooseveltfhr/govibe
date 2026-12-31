<?php

namespace App\Http\Controllers;

use App\Models\CompteHebergement;
use App\Support\Marque;

/** Les accès d'un hébergement, par le lien reçu ou depuis l'espace client. */
class HebergementController extends Controller
{
    public function acces(string $jeton)
    {
        $compte = CompteHebergement::where('jeton_acces', hash('sha256', $jeton))
            ->where('acces_le', '>=', now()->subDays(config('hebergement.acces_jours')))->first();

        return $this->page($compte, $compte ? 200 : 404);
    }

    public function depuisEspace(CompteHebergement $compte)
    {
        $compte->loadMissing('abonnement');
        abort_unless($compte->cree_le && $compte->abonnement?->client_id === auth('client')->user()->client_id, 404);

        return $this->page($compte);
    }

    private function page(?CompteHebergement $compte, int $code = 200)
    {
        // Jamais en cache : la page porte un secret.
        return response()->view(Marque::courante()->vue('portail.hebergement'), [
            'compte' => $compte, 'panneau' => $compte?->serveur->api()->adressePanneau(),
        ], $code)->header('Cache-Control', 'no-store, private');
    }
}
