<?php

namespace App\Services\Factures;

use App\Models\ComptePortail;
use App\Models\Invoice;
use App\Models\Paiement;
use App\Models\PasserellePaiement;
use App\Models\PreuvePaiement;
use App\Services\AbonnementService;
use App\Services\PaiementService;
use App\Services\TarifPasserelle;
use App\Support\Marque;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Le règlement d'une facture par son client, de l'ouverture au constat. */
class ReglementFacture
{
    private const JOURS_AVANT_ABANDON = 3;

    public function __construct(
        private TarifPasserelle $tarifs,
        private PaiementService $paiements,
        private AbonnementService $abonnements,
        private AlerteFacture $alertes,
    ) {}

    /** Ce qui empêche de payer maintenant, ou null. */
    public function obstacle(Invoice $facture): ?string
    {
        return match (true) {
            $facture->status === 'paid' => 'Cette facture est déjà réglée.',
            ! $facture->estAPayer() => 'Cette facture n\'est pas à payer.',
            $facture->reglementEnCours() => 'Votre paiement est déjà en cours de vérification. Inutile de payer une seconde fois.',
            default => null,
        };
    }

    /**
     * Demande à la passerelle ce que sont devenus les paiements commencés.
     *
     * Le client a pu payer puis fermer son navigateur : lui présenter le
     * formulaire sans vérifier le ferait payer deux fois.
     */
    public function relirePaiementsCommences(Invoice $facture, bool $recent = false): void
    {
        // À l'affichage, une lecture par minute suffit ; avant d'encaisser, elle
        // est toujours refaite.
        if (! $facture->estAPayer() || ($recent && ! Cache::add('facture-relue:'.$facture->id, true, 60))) {
            return;
        }

        $commences = $facture->paiements()->where('mode', 'api')->where('statut', 'en_attente')->latest('id')->get();

        $enPanne = [];

        foreach ($commences as $paiement) {
            // En panne pour l'un, en panne pour tous ceux de cette passerelle :
            // inutile de faire attendre le client pour chacun.
            if (! isset($enPanne[$paiement->passerelle_id]) && ! $this->relire($paiement)) {
                $enPanne[$paiement->passerelle_id] = true;
            }
        }

        $facture->refresh();
    }

    /** Rend faux quand la passerelle n'a rien pu dire. */
    public function relire(Paiement $paiement): bool
    {
        try {
            $this->paiements->verifier($paiement);
        } catch (\Throwable $e) {
            report($e);
            $paiement->refresh()->forceFill(['charge_utile' => ['erreur' => 'lecture interrompue']])->save();
        }

        if ($paiement->statut !== 'en_attente') {
            return true;
        }

        if ($paiement->sansReponse()) {
            return false;
        }

        // Jamais terminé, et la passerelle le confirme : il ne se relit plus.
        // Un retour tardif du client le ferait quand même aboutir.
        if ($paiement->created_at->lt(now()->subDays(self::JOURS_AVANT_ABANDON))) {
            $paiement->forceFill(['statut' => 'expire'])->save();
        }

        return true;
    }

    /** Ouvre le paiement. Rien n'est crédité ici. */
    public function ouvrir(
        Invoice $facture,
        PasserellePaiement $passerelle,
        ComptePortail $compte,
        ?UploadedFile $preuve = null,
        ?string $ip = null,
    ): Paiement {
        $reglement = $this->tarifs->pour($passerelle, (float) $facture->total, $facture->devise, $facture->conversion_gelee)
            ?? throw new \DomainException('Ce moyen de paiement n\'est pas disponible. Choisissez-en un autre.');

        // Deux envois du même formulaire franchissent ensemble le contrôle du
        // contrôleur : il est refait ici, un à la fois.
        return Cache::lock('facture:'.$facture->id, 30)->block(10, fn () => DB::transaction(function () use (
            $facture, $passerelle, $compte, $preuve, $ip, $reglement
        ) {
            if ($obstacle = $this->obstacle($facture->refresh())) {
                throw new \DomainException($obstacle);
            }

            $marque = Marque::courante();
            $paiement = $this->paiements->ouvrir(
                $passerelle, $reglement['montant'], $reglement['devise'], $facture, $facture->client_id, $ip,
            );
            $paiement->forceFill(['marque' => $marque->cle, 'langue' => $marque->langue]);

            // Une passerelle automatique confirme elle-même ; ailleurs, la
            // capture attend un agent, et la liste « à valider » la montre.
            if (! $passerelle->estApi()) {
                $recu = $preuve ? PreuvePaiement::recevoir($preuve, $passerelle, $reglement, [
                    'nom' => $compte->nom,
                    'telephone' => $compte->telephone ?: (string) $compte->client?->phone,
                    'email' => $compte->email,
                    'motif' => 'Facture '.$facture->reference,
                    'ip' => $ip,
                ]) : null;
                $paiement->forceFill(['statut' => 'verification', 'preuve_paiement_id' => $recu?->id]);
            }

            $paiement->save();

            return $paiement;
        }));
    }

    /** Le paiement est confirmé, par la passerelle ou par un agent. */
    public function constater(Invoice $facture, Paiement $paiement): void
    {
        DB::transaction(function () use ($facture, $paiement) {
            $facture = Invoice::lockForUpdate()->find($facture->id);

            // Le retour du navigateur et la notification arrivent ensemble.
            if ($facture->paiement_id === $paiement->id) {
                return;
            }

            if ($facture->status === 'paid' || $facture->status === 'cancelled') {
                $motif = $facture->status === 'paid'
                    ? "La facture {$facture->reference} était déjà réglée : somme à rembourser ou à reporter."
                    : "La facture {$facture->reference} est annulée : somme à rembourser ou à reporter.";

                if ($paiement->echec_motif !== $motif) {
                    $paiement->forceFill(['echec_motif' => $motif])->save();
                    $this->alertes->sommeEnTrop($facture, $paiement, $motif);
                }

                return;
            }

            $this->abonnements->encaisser($facture, $paiement);
        });
    }
}
