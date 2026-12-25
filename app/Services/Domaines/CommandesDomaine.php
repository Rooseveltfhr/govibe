<?php

namespace App\Services\Domaines;

use App\Jobs\ExecuterCommandeDomaine;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PasserellePaiement;
use App\Models\PreuvePaiement;
use App\Models\TarifDomaine;
use App\Models\TauxChange;
use App\Paiement\ResultatInitiation;
use App\Services\DossierClient;
use App\Services\PaiementService;
use App\Services\TarifPasserelle;
use App\Support\Marque;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Le cycle commercial d'une commande : la passer, constater son paiement, la clore. */
class CommandesDomaine
{
    public function __construct(
        private TarifPasserelle $tarifs,
        private PaiementService $paiements,
        private DossierClient $dossiers,
        private AlerteDomaine $alertes,
    ) {}

    /**
     * Enregistre la commande et ouvre son paiement. Rien n'est acheté ici.
     *
     * @param  array{nom_complet: string, entreprise?: ?string, email: string, whatsapp: string}  $acheteur
     * @param  array<string, ?string>|null  $titulaire
     */
    public function passer(
        string $type,
        string $nom,
        TarifDomaine $tarif,
        PasserellePaiement $passerelle,
        array $acheteur,
        ?array $titulaire = null,
        ?string $codeTransfert = null,
        ?Domaine $domaine = null,
        ?int $clientId = null,
        ?UploadedFile $preuve = null,
        ?string $ip = null,
    ): CommandeDomaine {
        $montants = $tarif->montants($type);
        // Demandé depuis GOVIBE, un renouvellement garde la marque et la langue
        // de l'achat d'origine ; depuis VOADIX, il prend celles de la page.
        $marque = $domaine && ! Marque::courante()->estVoadix() ? Marque::de($domaine->commandes()->latest('id')->first()) : Marque::courante();
        $reglement = $this->tarifs->pour($passerelle, $montants['ttc'], $tarif->devise)
            ?? throw new \DomainException('Ce moyen de paiement n\'est pas disponible. Choisissez-en un autre.');

        // Deux envois simultanés du même formulaire franchissent ensemble le
        // contrôle du contrôleur : il est refait ici, un nom à la fois.
        return Cache::lock('commande-domaine:'.$nom, 30)->block(10, fn () => DB::transaction(function () use (
            $type, $nom, $tarif, $passerelle, $acheteur, $titulaire, $codeTransfert,
            $domaine, $clientId, $preuve, $ip, $montants, $reglement, $marque
        ) {
            if ($this->nomOccupe($type, $nom, $tarif->registraire->environnement, $domaine)) {
                throw new \DomainException('Une commande est déjà en cours pour ce domaine.');
            }

            $commande = CommandeDomaine::create([
                'reference' => CommandeDomaine::genererReference(),
                'type' => $type,
                'nom' => $nom,
                'extension' => $tarif->extension,
                'annees' => 1,
                'registraire_id' => $tarif->registraire_id,
                'environnement' => $tarif->registraire->environnement,
                'domaine_id' => $domaine?->id,
                // Repère pris avant tout achat : il dira si l'année a été ajoutée.
                'expiration_avant' => $type === 'renouvellement' ? $domaine?->expire_le : null,
                'client_id' => $clientId,
                'prix_ht' => $montants['ht'],
                'tca_taux' => $tarif->tca_taux,
                'montant_ttc' => $montants['ttc'],
                'devise' => $tarif->devise,
                'devise_paiement' => $reglement['devise'],
                'taux_change' => $reglement['taux'],
                'montant_a_payer' => $reglement['montant'],
                'nom_complet' => $acheteur['nom_complet'],
                'entreprise' => $acheteur['entreprise'] ?? null,
                'email' => $acheteur['email'],
                'whatsapp' => $acheteur['whatsapp'],
                'titulaire' => $titulaire,
                'code_transfert' => $codeTransfert,
                'passerelle_id' => $passerelle->id,
                'passerelle_nom' => $passerelle->nom,
                'mode_paiement' => $passerelle->mode,
                'statut' => 'paiement_attente',
                'cle_idempotence' => (string) Str::uuid(),
                'ip' => $ip,
                'marque' => $marque->cle,
                'langue' => $marque->langue,
            ]);

            $recu = $preuve ? $this->enregistrerPreuve($commande, $passerelle, $preuve) : null;

            $paiement = $this->paiements->ouvrir(
                $passerelle, $reglement['montant'], $reglement['devise'], $commande, $clientId, $ip,
            );
            $paiement->forceFill(['preuve_paiement_id' => $recu?->id])->save();

            $commande->update(['paiement_id' => $paiement->id, 'preuve_paiement_id' => $recu?->id]);
            EvenementDomaine::noter('commande_passee', 'client', commande: $commande);

            return $commande;
        }));
    }

    /**
     * Le titulaire qui renouvelle n'est bloqué que par ses propres commandes :
     * sinon n'importe quel visiteur, avec une fausse demande de transfert et une
     * image quelconque, l'empêcherait de renouveler jusqu'à la perte du nom.
     */
    private function nomOccupe(string $type, string $nom, string $environnement, ?Domaine $domaine): bool
    {
        if ($type === 'renouvellement') {
            return CommandeDomaine::reservantes()->where('domaine_id', $domaine?->id)->exists();
        }

        return Domaine::occupant($environnement)->where('nom', $nom)->exists()
            || CommandeDomaine::reservantes()->where('environnement', $environnement)->where('nom', $nom)->exists();
    }

    /** Envoie le client vers la passerelle automatique ; null pour un moyen manuel. */
    public function initier(CommandeDomaine $commande): ?ResultatInitiation
    {
        return $commande->mode_paiement === 'api'
            ? $this->paiements->initier($commande->paiement)
            : null;
    }

    /**
     * Le paiement est confirmé, par la passerelle ou par un agent.
     *
     * Relu sous verrou : le retour du navigateur et la notification arrivent
     * souvent ensemble, et une seule facture doit naître.
     */
    public function constaterPaiement(CommandeDomaine $commande): void
    {
        DB::transaction(function () use ($commande) {
            $commande = CommandeDomaine::lockForUpdate()->find($commande->id);

            if ($commande->statut === 'annulee') {
                // L'argent est arrivé après l'annulation. Le nom a pu partir,
                // ou le client recommander entre-temps : un agent tranche.
                $this->bloquer($commande, 'Paiement reçu après l\'annulation de la commande.');

                return;
            }

            if ($commande->statut !== 'paiement_attente') {
                return;
            }

            $commande->client_id ??= $this->dossiers->trouverOuCreer(
                $commande->email, $commande->nom_complet, $commande->entreprise,
                $commande->whatsapp, 'Commande en ligne — Noms de domaine',
            )->id;
            $commande->statut = 'payee';
            $commande->invoice_id = $this->facturer($commande)->id;
            $commande->save();

            EvenementDomaine::noter('paiement_constate', 'systeme', commande: $commande);
            ExecuterCommandeDomaine::dispatch($commande->id)->afterCommit();
        });
    }

    /** Confie la commande à l'équipe : l'argent est encaissé, le service n'est pas rendu. */
    public function bloquer(CommandeDomaine $commande, string $motif): void
    {
        $commande->update([
            'statut' => 'a_verifier',
            'motif' => mb_substr($motif, 0, 500),
            'en_cours_depuis' => null,
            'prochaine_tentative_le' => null,
        ]);
        EvenementDomaine::noter('bloquee', 'systeme', commande: $commande, donnees: ['motif' => $motif]);
        DB::afterCommit(fn () => $this->alertes->commandeBloquee($commande));
    }

    /**
     * Remet en file une commande bloquée.
     *
     * @param  bool  $achatExclu  L'agent a vérifié chez le registraire que
     *                            l'achat n'a PAS eu lieu : il peut être renvoyé.
     * @param  ?string  $codeTransfert  Remplace un code refusé.
     */
    public function relancer(
        CommandeDomaine $commande,
        int $userId,
        bool $achatExclu = false,
        ?string $codeTransfert = null,
    ): void {
        DB::transaction(function () use ($commande, $userId, $achatExclu, $codeTransfert) {
            $commande = CommandeDomaine::lockForUpdate()->find($commande->id);

            if (! in_array($commande->statut, ['a_verifier', 'transfert_en_cours'], true)) {
                throw new \DomainException('Seule une commande à vérifier se relance.');
            }

            if ($commande->type === 'transfert' && filled($codeTransfert)) {
                $commande->update(['code_transfert' => $codeTransfert]);
            }

            // Réglée après annulation : elle n'a encore ni client ni facture.
            if (! $commande->invoice_id) {
                $commande->update(['statut' => 'paiement_attente', 'motif' => null]);
                $this->constaterPaiement($commande);

                return;
            }

            $commande->fill(['statut' => 'payee', 'motif' => null, 'tentatives' => 0,
                'prochaine_tentative_le' => null, 'traitee_par' => $userId, 'traitee_le' => now()]);

            if ($achatExclu) {
                $commande->fill(['appel_lance_le' => null,
                    // La première clé rejouerait la première réponse, donc le même refus.
                    'cle_idempotence' => (string) Str::uuid()]);
            }

            $commande->save();
            EvenementDomaine::noter('relancee', 'agent', commande: $commande,
                donnees: ['achat_exclu' => $achatExclu], userId: $userId);
            ExecuterCommandeDomaine::dispatch($commande->id)->afterCommit();
        });
    }

    /** Clôt sans livrer. Le remboursement, lui, se fait dans la passerelle. */
    public function annuler(CommandeDomaine $commande, string $motif, ?int $userId = null): void
    {
        // Rien n'est annulé pendant que la commande s'exécute : elle finirait
        // livrée à un client déjà remboursé.
        $verrou = Cache::lock('domaine:'.$commande->nom, 30);

        if (! $verrou->get()) {
            throw new \DomainException('Cette commande est en cours d\'exécution. Réessayez dans un instant.');
        }

        try {
            $this->cloreSansLivrer($commande, $motif, $userId);
        } finally {
            $verrou->release();
        }
    }

    private function cloreSansLivrer(CommandeDomaine $commande, string $motif, ?int $userId): void
    {
        DB::transaction(function () use ($commande, $motif, $userId) {
            $commande = CommandeDomaine::lockForUpdate()->find($commande->id);

            if (! in_array($commande->statut, ['paiement_attente', 'a_verifier', 'transfert_en_cours'], true)) {
                throw new \DomainException('Cette commande ne peut plus être annulée.');
            }

            $commande->update(['statut' => 'annulee', 'motif' => $motif,
                'traitee_par' => $userId, 'traitee_le' => now()]);
            $commande->facture?->update(['status' => 'cancelled']);
            EvenementDomaine::noter('annulee', $userId ? 'agent' : 'systeme', commande: $commande,
                donnees: ['motif' => $motif], userId: $userId);
        });
    }

    /**
     * Un renouvellement abandonné en cours de paiement cède la place au suivant.
     *
     * La passerelle est interrogée d'abord : le client a pu payer puis fermer
     * son navigateur, et payerait alors deux fois.
     */
    public function remplacerRenouvellementAbandonne(Domaine $domaine): void
    {
        CommandeDomaine::where('domaine_id', $domaine->id)
            ->where('type', 'renouvellement')->where('statut', 'paiement_attente')->get()
            ->each(function (CommandeDomaine $c) {
                if ($c->mode_paiement === 'api' && $c->paiement?->statut === 'en_attente') {
                    rescue(fn () => $this->paiements->verifier($c->paiement));
                }

                if ($c->refresh()->statut !== 'paiement_attente' || $c->paiement?->refresh()->statut === 'verification') {
                    throw new \DomainException('Votre paiement précédent est déjà en cours de traitement pour ce domaine.');
                }

                $this->annuler($c, 'Remplacée par une nouvelle commande.');
            });
    }

    private function facturer(CommandeDomaine $commande): Invoice
    {
        $taux = TauxChange::actuel($commande->devise, 'HTG');

        do {
            $reference = 'FA-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (Invoice::where('reference', $reference)->exists());

        $facture = Invoice::create([
            'reference' => $reference,
            'client_id' => $commande->client_id,
            'subtotal' => $commande->prix_ht,
            'tax_rate' => $commande->tca_taux,
            'tax_amount' => round((float) $commande->montant_ttc - (float) $commande->prix_ht, 2),
            'discount' => 0,
            'total' => $commande->montant_ttc,
            'status' => 'paid',
            'issued_date' => now(),
            'due_date' => now(),
            'paid_at' => now(),
            'payment_method' => $commande->passerelle_nom,
            'devise' => $commande->devise,
            'taux_change' => $taux,
            'montant_converti' => $taux ? round((float) $commande->montant_ttc * $taux, 2) : null,
            'devise_convertie' => $taux && $commande->devise !== 'HTG' ? 'HTG' : null,
        ]);

        InvoiceItem::create([
            'invoice_id' => $facture->id,
            'description' => "{$commande->type_libelle} du domaine {$commande->nom} — 12 mois",
            'quantity' => 1,
            'unit_price' => $commande->prix_ht,
            'total' => $commande->prix_ht,
        ]);

        return $facture;
    }

    private function enregistrerPreuve(
        CommandeDomaine $commande,
        PasserellePaiement $passerelle,
        UploadedFile $fichier,
    ): PreuvePaiement {
        return PreuvePaiement::create([
            'reference' => PreuvePaiement::genererReference(),
            'nom' => $commande->nom_complet,
            'telephone' => $commande->whatsapp,
            'email' => $commande->email,
            'moyen' => $passerelle->code,
            'moyen_nom' => $passerelle->nom,
            'montant' => $commande->montant_a_payer,
            'devise' => $commande->devise_paiement,
            'motif' => mb_substr("Commande {$commande->reference} — {$commande->nom}", 0, 200),
            // Disque privé : lisible par l'ERP seulement.
            'fichier' => $fichier->store('preuves-paiement'),
            'fichier_nom_origine' => $fichier->getClientOriginalName(),
            'fichier_taille' => $fichier->getSize(),
            'fichier_mime' => $fichier->getMimeType(),
            'ip' => $commande->ip,
        ]);
    }
}
