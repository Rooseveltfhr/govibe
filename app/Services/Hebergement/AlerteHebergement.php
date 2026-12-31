<?php

namespace App\Services\Hebergement;

use App\Models\CompteHebergement;
use App\Models\Domaine;
use App\Services\NotificationService;
use App\Support\Marque;
use Illuminate\Support\Facades\DB;

/** Les messages du module. Un envoi manqué ne défait jamais un compte créé. */
class AlerteHebergement
{
    public function __construct(private NotificationService $notifications) {}

    /**
     * Le mot de passe n'est pas dans le message : l'ERP garde une copie de tout
     * courriel envoyé. Le client le lit sur une page qui se ferme seule.
     */
    public function pret(CompteHebergement $c, string $jeton): bool
    {
        $m = self::marque($c);
        $v = ['domaine' => $c->domaine, 'ns1' => $c->serveur->ns1, 'ns2' => $c->serveur->ns2, 'jours' => config('hebergement.acces_jours')];

        return $this->client($c, $m, $m->mot('Votre hébergement pour :domaine est prêt', $v), [
            $m->mot('Votre identifiant et votre mot de passe vous attendent sur la page ci-dessous. Elle reste ouverte :jours jours : notez-les avant.', $v),
            $m->mot('Pour mettre votre site en ligne, donnez à :domaine ces serveurs de noms : :ns1 et :ns2.', $v),
            $m->mot(Domaine::geres()->where('nom', $c->domaine)->exists()
                ? 'Vous pouvez le faire depuis votre espace client, dans la page du domaine.'
                : 'Cela se fait là où le domaine a été acheté.'),
            $m->mot('Si ce domaine a déjà un site ou des e-mails ailleurs, écrivez-nous avant ce changement : ils cesseraient de fonctionner.'),
        ], [$m->mot('Voir mes accès'), $m->lien('hebergement.acces', $jeton)]);
    }

    public function suspendu(CompteHebergement $c): void
    {
        $m = self::marque($c);

        // Trois raisons, trois messages : promettre un retour après paiement à
        // qui a été coupé pour abus serait faux.
        $lignes = match (true) {
            (bool) $c->abonnement?->suspenduPourImpaye() => [
                'Une facture reste à régler. Vos fichiers et vos e-mails sont conservés.',
                'Le site revient quelques minutes après la confirmation de votre paiement.',
            ],
            $c->abonnement?->statut === 'suspendu' => ['Notre équipe a suspendu ce service. Vos fichiers et vos e-mails sont conservés. Écrivez-nous pour le rétablir.'],
            default => ['Votre abonnement est terminé. Vos fichiers et vos e-mails sont conservés pour le moment : écrivez-nous pour les récupérer ou reprendre le service.'],
        };

        $this->client($c, $m, $m->mot('Votre hébergement pour :domaine est suspendu', ['domaine' => $c->domaine]),
            array_map(fn ($l) => $m->mot($l), $lignes), [$m->mot('Voir mes factures'), $m->lien('portail.factures')]);
    }

    public function retabli(CompteHebergement $c): void
    {
        $m = self::marque($c);

        $this->client($c, $m, $m->mot('Votre hébergement pour :domaine est de nouveau en ligne', ['domaine' => $c->domaine]), [
            $m->mot('Votre site et vos e-mails fonctionnent de nouveau. Merci.'),
        ]);
    }

    public function aVerifier(CompteHebergement $c): void
    {
        $this->equipe("Hébergement à vérifier : {$c->domaine}", [
            $c->cree_le ? "Le compte {$c->identifiant} existe et demande votre attention." : 'Commande payée, compte non créé.',
            'Motif : '.$c->motif,
            Marque::lienGovibe('erp.hebergement.index'),
        ]);
    }

    public static function marque(CompteHebergement $c): Marque
    {
        return Marque::de($c->commande ?? $c->abonnement?->factures()->latest('id')->first());
    }

    /** @param array<int, string> $lignes */
    private function client(CompteHebergement $c, Marque $m, string $sujet, array $lignes, ?array $bouton = null): bool
    {
        $nom = $c->abonnement?->client?->name ?? $c->commande?->nom_complet ?? '';

        // L'adresse d'aujourd'hui : celle de la commande a pu changer.
        return $this->courriel($c->abonnement?->client?->email ?: $c->email, $nom, $sujet, $lignes, $m, $c->id, $bouton);
    }

    /** @param array<int, string> $lignes */
    private function equipe(string $sujet, array $lignes): void
    {
        $this->courriel(config('domaines.email_alertes') ?: config('mail.from.address'), 'Équipe GOVIBE', $sujet, $lignes, new Marque);
    }

    /** @param array<int, string> $lignes */
    private function courriel(string $a, string $nom, string $sujet, array $lignes, Marque $m, ?int $id = null, ?array $bouton = null): bool
    {
        // Jamais dans une transaction, sauf l'alerte à l'équipe d'une commande
        // préparée pendant son encaissement : elle attend alors la validation.
        $parti = true;
        DB::afterCommit(function () use (&$parti, $a, $nom, $sujet, $lignes, $m, $id, $bouton) {
            $parti = (bool) rescue(fn () => $this->notifications->email($a, $nom, $sujet,
                view('emails.domaine', ['sujet' => $sujet, 'nom' => $nom, 'lignes' => $lignes, 'marque' => $m, 'bouton' => $bouton])->render(),
                CompteHebergement::class, $id, $m->estVoadix() ? $m->nom() : null), false);
        });

        return $parti;
    }
}
