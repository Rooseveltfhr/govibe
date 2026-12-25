<?php

namespace App\Services;

use App\Models\CommandeAbonnement;
use App\Models\CommandeDomaine;
use App\Models\ComptePortail;
use App\Models\DemandeAgentIa;
use Illuminate\Support\Facades\DB;

class RattachementServicesClient
{
    /**
     * Rattache au compte client ce qu'il a déjà commandé avant d'avoir un
     * compte : sinon le portail s'ouvre sur une page vide alors que la
     * personne travaille avec GOVIBE depuis des mois.
     *
     * Appelé uniquement après vérification de l'adresse. Avant, rien ne prouve
     * que la personne possède l'email qu'elle a saisi — et le rattachement
     * donnerait accès aux commandes d'un tiers.
     *
     * @return int Nombre d'éléments rattachés
     */
    public function rattacher(ComptePortail $compte): int
    {
        if (! $compte->estVerifie()) {
            return 0;
        }

        $email = mb_strtolower($compte->email);

        return DB::transaction(function () use ($compte, $email) {
            $total = 0;

            $total += DemandeAgentIa::whereNull('client_id')
                ->whereRaw('LOWER(email) = ?', [$email])
                ->update(['client_id' => $compte->client_id]);

            $total += CommandeAbonnement::whereNull('client_id')
                ->whereRaw('LOWER(email) = ?', [$email])
                ->update(['client_id' => $compte->client_id]);

            $total += CommandeDomaine::whereNull('client_id')
                ->whereRaw('LOWER(email) = ?', [$email])
                ->update(['client_id' => $compte->client_id]);

            // Les inscriptions aux formations ne portent qu'un numéro WhatsApp,
            // et rien ne prouve celui qu'un client saisit en s'inscrivant : le
            // rapprocher donnerait l'inscription d'un tiers à qui connaît son
            // numéro. Elles ne sont donc pas rattachées automatiquement.

            return $total;
        });
    }
}
