<?php

namespace App\Services\Hebergement;

use App\Hebergement\CourrierDomaine;
use App\Hebergement\ServeurException;
use App\Models\Abonnement;
use App\Models\CommandeAbonnement;
use App\Models\CompteHebergement;
use App\Models\Domaine;
use App\Models\ServeurHebergement;
use App\Services\AbonnementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * De la commande payée au compte ouvert, puis suspendu ou rouvert selon
 * l'abonnement.
 *
 * Préparer n'écrit que chez nous ; seule la tâche « hebergement:traiter » parle
 * au serveur. Un paiement n'attend donc jamais une machine en panne.
 */
class ComptesHebergement
{
    public function __construct(
        private AbonnementService $abonnements,
        private AlerteHebergement $alertes,
        private CourrierDomaine $courrier,
    ) {}

    /** Null : rien d'automatique pour cette commande, l'équipe la traite comme avant. */
    public function preparerCommande(CommandeAbonnement $commande): ?CompteHebergement
    {
        // Un site ou un WordPress demande un travail de plus : le livrer vide
        // fermerait la commande trop tôt.
        $serveur = $commande->service === 'hebergement' && filled($commande->plan?->forfait_serveur)
            ? ServeurHebergement::disponible() : null;

        if (! $serveur || ! $commande->estPayee() || $commande->estActivee()) {
            return null;
        }

        return DB::transaction(function () use ($commande, $serveur) {
            // Relue sous verrou : un agent a pu l'annuler ou l'activer entre-temps.
            $fraiche = CommandeAbonnement::lockForUpdate()->find($commande->id);

            if (! $fraiche->estPayee() || $fraiche->estActivee()) {
                return null;
            }

            if ($deja = CompteHebergement::where('commande_id', $commande->id)->first()) {
                if ($deja->statut !== 'annule') {
                    return $deja;
                }

                // Commande rétablie : l'essai annulé reste dans l'historique.
                $deja->update(['commande_id' => null]);
            }

            $compte = $this->ouvrir($serveur, (string) $fraiche->domaine, $commande->plan->forfait_serveur, $fraiche->email, ['commande_id' => $fraiche->id]);
            $commande->forceFill(['statut' => 'en_traitement'])->save();

            return $compte;
        });
    }

    /** Depuis l'ERP, pour un abonnement ouvert sans passer par le site. */
    public function preparerAbonnement(Abonnement $abonnement, string $domaine): CompteHebergement
    {
        $forfait = $abonnement->plan?->forfait_serveur;
        $serveur = ServeurHebergement::disponible();

        if (blank($forfait) || ! $serveur || blank($abonnement->client?->email)) {
            throw new \DomainException(match (true) {
                blank($forfait) => 'Le plan n\'a pas de forfait serveur. Renseignez-le dans le catalogue.',
                ! $serveur => 'Aucun serveur actif n\'a de place.',
                default => 'La fiche du client n\'a pas d\'adresse e-mail.',
            });
        }

        self::exigerDomaine(self::nettoyer($domaine));

        return DB::transaction(function () use ($abonnement, $serveur, $domaine, $forfait) {
            Abonnement::lockForUpdate()->find($abonnement->id);

            return CompteHebergement::where('abonnement_id', $abonnement->id)->first()
                ?? $this->ouvrir($serveur, $domaine, $forfait, $abonnement->client->email, ['abonnement_id' => $abonnement->id]);
        });
    }

    /**
     * L'équipe a regardé : on reprend. Rend le doute qui reste sur un nouveau
     * domaine ; relancer une seconde fois sans le changer vaut confirmation.
     */
    public function relancer(CompteHebergement $compte, ?string $domaine = null): ?string
    {
        $champs = ['motif' => null, 'tentatives' => 0, 'prochaine_tentative_le' => null];
        $doute = null;

        if ($compte->cree_le === null) {
            $domaine = self::nettoyer($domaine ?: $compte->domaine);
            self::exigerDomaine($domaine);
            $change = $domaine !== $compte->domaine;

            if ($change) {
                $this->exigerAbsentDuServeur($compte);
                $doute = $this->doute($domaine, $compte->email, $compte->id);
            }

            $champs = ['statut' => $doute ? 'a_verifier' : 'a_creer', 'domaine' => $domaine, 'motif' => $doute,
                'domaine_douteux' => $doute !== null,
                // Une panne n'est pas un doute levé : le domaine reste à contrôler.
                'confirme' => ! $change && ($compte->confirme || $compte->domaine_douteux),
                // Le nom du forfait a pu être corrigé dans le catalogue.
                'forfait' => $compte->commande?->plan?->forfait_serveur ?: $compte->abonnement?->plan?->forfait_serveur ?: $compte->forfait] + $champs;
        }

        // Une création en cours n'est pas relancée : elle partirait deux fois.
        if (! CompteHebergement::whereKey($compte->id)->whereNotIn('statut', ['en_cours', 'annule'])->update($champs)) {
            throw new \DomainException('Ce compte est annulé, ou en cours de création. Réessayez dans quelques minutes.');
        }

        return $doute;
    }

    /** Avant création seulement : un compte qui existe n'est jamais supprimé d'ici. */
    public function annuler(CompteHebergement $compte): void
    {
        $this->exigerAbsentDuServeur($compte);

        $pris = CompteHebergement::whereKey($compte->id)->whereNull('cree_le')->where('statut', '!=', 'en_cours')
            ->update(['statut' => 'annule', 'abonnement_id' => null, 'mot_de_passe' => null]);

        if (! $pris) {
            throw new \DomainException('Ce compte est créé, ou en cours de création : il ne peut plus être annulé ici.');
        }
    }

    /** Un nouveau lien : l'ancien cesse d'ouvrir la page. */
    public function envoyerAcces(CompteHebergement $compte): bool
    {
        if (! $compte->cree_le || ! $compte->mot_de_passe) {
            throw new \DomainException('Le mot de passe n\'est plus gardé ici. Changez-le dans DirectAdmin et donnez-le au client.');
        }

        $jeton = Str::random(48);
        $compte->update(['jeton_acces' => hash('sha256', $jeton), 'acces_le' => now()]);

        if ($this->alertes->pret($compte->refresh(), $jeton)) {
            return true;
        }

        // Sans envoi réussi, le mot de passe est gardé pour le prochain essai.
        $compte->update(['acces_le' => null, 'motif' => 'Le message d\'accès n\'est pas parti. Renvoyez les accès au client.']);
        $this->alertes->aVerifier($compte);

        return false;
    }

    /** Une création dont la réponse s'est perdue a peut-être abouti : l'oublier laisserait un site sans facture. */
    private function exigerAbsentDuServeur(CompteHebergement $compte): void
    {
        if (! $compte->appele_le || $compte->cree_le) {
            return;
        }

        try {
            $existe = $compte->serveur->api()->compte($compte->identifiant);
        } catch (ServeurException $e) {
            throw new \DomainException('Impossible de savoir si le compte existe déjà. '.$e->getMessage());
        }

        if ($existe) {
            throw new \DomainException("Le compte {$compte->identifiant} existe déjà sur le serveur. Réessayez sans changer le domaine, ou supprimez-le d'abord dans DirectAdmin.");
        }
    }

    /** Passe unique de la tâche planifiée. */
    public function traiter(): int
    {
        // Tâche tuée en plein appel : le serveur sera relu avant de recréer.
        CompteHebergement::where('statut', 'en_cours')->where('en_cours_depuis', '<', now()->subMinutes(15))
            ->update(['statut' => 'a_creer', 'en_cours_depuis' => null]);

        CompteHebergement::whereNotNull('mot_de_passe')->where('acces_le', '<', now()->subDays(config('hebergement.acces_jours')))
            ->update(['mot_de_passe' => null, 'jeton_acces' => null]);

        $faits = 0;

        foreach (CompteHebergement::where('statut', 'a_creer')->du()->oldest('id')->limit(20)->pluck('id') as $id) {
            $this->creer($id);
            $faits++;
        }

        foreach (CompteHebergement::desaccordes()->du()->oldest('updated_at')->limit(20)->pluck('id') as $id) {
            // Relu juste avant : le client a pu payer pendant les appels précédents.
            if ($compte = CompteHebergement::desaccordes()->with('serveur')->find($id)) {
                $this->accorder($compte);
                $faits++;
            }
        }

        return $faits;
    }

    public function creer(int $id): void
    {
        // Prise atomique : deux passages ne créent pas le même compte.
        $pris = CompteHebergement::whereKey($id)->where('statut', 'a_creer')
            ->update(['statut' => 'en_cours', 'en_cours_depuis' => now(), 'tentatives' => DB::raw('tentatives + 1')]);

        if (! $pris) {
            return;
        }

        $compte = CompteHebergement::with(['serveur', 'commande', 'abonnement.client'])->find($id);

        try {
            $this->creerOuRetrouver($compte);
        } catch (ServeurException $e) {
            $this->echec($compte, $e);
        } catch (\Throwable $e) {
            // Un compte illisible ne doit pas bloquer ceux des autres clients.
            report($e);
            $this->confier($compte, 'Erreur interne pendant la création. Elle est dans le journal du site.');
        }
    }

    private function creerOuRetrouver(CompteHebergement $compte): void
    {
        $annulee = $compte->commande?->statut === 'annulee';

        if ($annulee && ! $compte->appele_le) {
            $this->fermer($compte);

            return;
        }

        if ($compte->commande && ! $compte->commande->estPayee()) {
            $this->confier($compte, 'La commande n\'est plus marquée comme payée. Constatez le paiement, puis réessayez.');

            return;
        }

        $api = $compte->serveur->api();
        $existant = $api->compte($compte->identifiant);

        if ($annulee) {
            $existant ? $this->confierAnnulee($compte)
                : $this->fermer($compte);

            return;
        }

        if ($existant && $existant['domaine'] !== $compte->domaine) {
            $compte->update(['identifiant' => $this->identifiantLibre($compte->serveur, $compte->domaine)]);
            $existant = null;
        }

        // Déjà là : la réponse du premier appel s'était perdue.
        if (! $existant) {
            // Un domaine que nous gérons a déjà été reconnu comme celui du client.
            if (! $compte->confirme && ! Domaine::geres()->where('nom', $compte->domaine)->exists() && $this->courrier->sertAilleurs($compte->domaine, $compte->serveur->ip)) {
                $this->confier($compte, 'Ce domaine sert déjà ailleurs, pour un site ou des e-mails. Vérifiez qu\'il est bien à ce client, puis réessayez sans le changer.', true);

                return;
            }

            $compte->update(['appele_le' => now()]);
            $api->creer($compte->identifiant, $compte->mot_de_passe, $compte->email, $compte->domaine, $compte->forfait);
        }

        $this->livrer($compte);
    }

    /** Suspend ou rouvre, selon ce que dit l'abonnement maintenant. */
    public function accorder(CompteHebergement $compte): void
    {
        $ouvrir = Abonnement::serviceOuvert()->whereKey($compte->abonnement_id)->exists();
        // Noté avant l'appel : si la réponse se perd et que le client paie
        // entre-temps, l'état du serveur sera quand même relu.
        $compte->update(['a_relire' => true]);

        try {
            $api = $compte->serveur->api();
            $ouvrir ? $api->retablir($compte->identifiant) : $api->suspendre($compte->identifiant);
        } catch (\Throwable $e) {
            $connu = $e instanceof ServeurException;
            $connu || report($e);
            $n = min($compte->tentatives + 1, 200);
            $compte->update(['tentatives' => $n, 'motif' => $connu ? $e->getMessage() : 'Erreur interne. Elle est dans le journal du site.',
                'prochaine_tentative_le' => now()->addMinutes(min(5 * 2 ** min($n, 8), 360))]);

            if ($n === 3) {
                $this->alertes->aVerifier($compte);
            }

            return;
        }

        $avant = $compte->statut;
        $compte->update(['statut' => $ouvrir ? 'actif' : 'suspendu', 'suspendu_le' => $ouvrir ? null : ($compte->suspendu_le ?? now()),
            'a_relire' => false, 'tentatives' => 0, 'motif' => null, 'prochaine_tentative_le' => null]);

        if ($avant !== $compte->statut) {
            $ouvrir ? $this->alertes->retabli($compte) : $this->alertes->suspendu($compte);
        }
    }

    // ── Interne ──────────────────────────────────────────

    /** @param array<string, int> $origine */
    private function ouvrir(ServeurHebergement $serveur, string $domaine, string $forfait, string $email, array $origine): CompteHebergement
    {
        $domaine = self::nettoyer($domaine);
        $doute = $this->doute($domaine, $email);

        do {
            $motDePasse = Str::password(18, symbols: false);
        } while (! preg_match('/[a-z]/', $motDePasse) || ! preg_match('/[A-Z]/', $motDePasse) || ! preg_match('/\d/', $motDePasse));

        $compte = CompteHebergement::create($origine + [
            'serveur_id' => $serveur->id,
            'identifiant' => $this->identifiantLibre($serveur, $domaine),
            'domaine' => $domaine, 'forfait' => $forfait, 'email' => $email,
            'mot_de_passe' => $motDePasse,
            'statut' => $doute ? 'a_verifier' : 'a_creer', 'motif' => $doute, 'domaine_douteux' => $doute !== null,
        ]);

        if ($doute) {
            $this->alertes->aVerifier($compte);
        }

        return $compte;
    }

    /** Pourquoi un humain doit regarder avant de créer, ou null. */
    private function doute(string $domaine, string $email, ?int $sauf = null): ?string
    {
        if (! self::domaineValide($domaine)) {
            return 'Le nom de domaine donné par le client n\'est pas complet ou pas valide.';
        }

        if (self::estProtege($domaine)) {
            return 'Ce nom de domaine est protégé.';
        }

        // « blog.exemple.com » appartient à qui tient « exemple.com ».
        $parents = [];
        for ($d = $domaine; str_contains($d, '.'); $d = explode('.', $d, 2)[1]) {
            $parents[] = $d;
        }

        if (CompteHebergement::whereIn('domaine', $parents)->whereKeyNot($sauf ?? 0)->whereNotIn('statut', ['annule', 'a_verifier'])->exists()) {
            return 'Ce nom de domaine a déjà un hébergement chez nous.';
        }

        foreach (Domaine::geres()->with('client')->whereIn('nom', $parents)->get() as $gere) {
            if (strcasecmp((string) $gere->client?->email, $email) !== 0) {
                return 'Ce nom de domaine appartient à un autre client.';
            }
        }

        return null;
    }

    private function livrer(CompteHebergement $compte): void
    {
        $fini = ['statut' => 'actif', 'cree_le' => now(), 'motif' => null,
            'tentatives' => 0, 'prochaine_tentative_le' => null, 'en_cours_depuis' => null];

        try {
            // D'un bloc : un compte livré a toujours un abonnement qui le facture.
            DB::transaction(function () use ($compte, $fini) {
                $abonnement = $compte->commande ? $this->abonnements->activerCommande($compte->commande) : $compte->abonnement;
                $compte->update($fini + ['abonnement_id' => $abonnement?->id]);
            });
        } catch (\DomainException $e) {
            $commande = $compte->commande?->fresh();

            if ($commande?->statut === 'annulee') {
                $this->confierAnnulee($compte);

                return;
            }

            if ($commande && ! $commande->estPayee()) {
                $this->confier($compte, 'La commande n\'est plus marquée comme payée. Constatez le paiement, puis réessayez.');

                return;
            }

            // Le client a payé et le compte existe : il le reçoit, et l'équipe
            // règle la facturation.
            $compte->update(['motif' => $e->getMessage()] + $fini);
            $this->alertes->aVerifier($compte);
        }

        $this->envoyerAcces($compte);
    }

    /** Annulé avant toute création : l'abonnement pourra recevoir un autre compte. */
    private function fermer(CompteHebergement $compte): void
    {
        $compte->update(['statut' => 'annule', 'abonnement_id' => null, 'mot_de_passe' => null, 'en_cours_depuis' => null,
            'motif' => 'Commande annulée avant la création.']);
    }

    private function confier(CompteHebergement $compte, string $motif, bool $domaineDouteux = false): void
    {
        $compte->update(['statut' => 'a_verifier', 'domaine_douteux' => $domaineDouteux, 'motif' => $motif, 'en_cours_depuis' => null, 'prochaine_tentative_le' => null]);
        $this->alertes->aVerifier($compte);
    }

    private function confierAnnulee(CompteHebergement $compte): void
    {
        $this->confier($compte, "Commande annulée, mais le compte {$compte->identifiant} existe sur le serveur. Supprimez-le dans DirectAdmin, puis annulez ici.");
    }

    private function echec(CompteHebergement $compte, ServeurException $e): void
    {
        $abandon = $e->nature === ServeurException::REFUS || $compte->tentatives >= config('hebergement.tentatives_max');

        if ($abandon) {
            $this->confier($compte, $e->getMessage());

            return;
        }

        $compte->update(['statut' => 'a_creer', 'motif' => $e->getMessage(), 'en_cours_depuis' => null,
            'prochaine_tentative_le' => now()->addMinutes([2, 5, 15, 60, 180][min($compte->tentatives, 5) - 1])]);
    }

    /** Huit caractères au plus, une lettre d'abord : la règle de DirectAdmin. */
    private function identifiantLibre(ServeurHebergement $serveur, string $domaine): string
    {
        $debut = substr(preg_replace('/[^a-z]/', '', explode('.', $domaine)[0]), 0, 4) ?: 'vx';

        do {
            $identifiant = $debut.strtolower(Str::random(8 - strlen($debut)));
        } while (CompteHebergement::where('serveur_id', $serveur->id)->where('identifiant', $identifiant)->exists());

        return $identifiant;
    }

    private static function nettoyer(string $domaine): string
    {
        return mb_substr(preg_replace('/^www\./', '', rtrim(mb_strtolower(trim($domaine)), '.')), 0, 190);
    }

    private static function exigerDomaine(string $domaine): void
    {
        if (! self::domaineValide($domaine)) {
            throw new \DomainException('Ce nom de domaine n\'est pas valide.');
        }

        if (self::estProtege($domaine)) {
            throw new \DomainException('Ce nom de domaine est protégé : le créer détournerait le courrier d\'autres personnes.');
        }
    }

    /** Un nom de tous (gmail.com), le nôtre, ou une extension entière (com.ht). */
    private static function estProtege(string $domaine): bool
    {
        return preg_match('/^(?:com|net|org|co|gov|gouv|edu|ac|info|art|pro|firm|asso|coop|med|pol|rel|shop|adult|perso)\.[a-z]{2}$/D', $domaine)
            || collect(config('hebergement.domaines_proteges'))->contains(fn ($p) => $domaine === $p || str_ends_with($domaine, '.'.$p));
    }

    public static function domaineValide(string $domaine): bool
    {
        return (bool) preg_match('/^(?=.{4,190}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/D', $domaine);
    }
}
