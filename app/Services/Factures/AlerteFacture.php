<?php

namespace App\Services\Factures;

use App\Models\Abonnement;
use App\Models\Invoice;
use App\Models\Paiement;
use App\Services\NotificationService;
use App\Support\Marque;
use Illuminate\Support\Facades\DB;

/**
 * Les messages de facturation, dans la marque et la langue du client.
 *
 * Tous partent après la transaction : un courriel n'annonce jamais un paiement
 * que la base aurait ensuite refusé, et un envoi manqué n'annule rien.
 */
class AlerteFacture
{
    public function __construct(private NotificationService $notifications) {}

    public function emise(Invoice $f): void
    {
        $m = Marque::de($f);
        $v = $this->valeurs($f, $m);

        $this->client($f, $m, $m->mot('Votre facture :reference est disponible', $v), [
            $m->mot('Montant : :montant. À régler avant le :date.', $v),
        ], $m->mot('Voir et payer la facture'));
    }

    public function reglee(Invoice $f, ?Paiement $p): void
    {
        $m = Marque::de($p?->marque ? $p : $f);
        $v = $this->valeurs($f, $m);

        $this->client($f, $m, $m->mot('Paiement reçu pour la facture :reference', $v), [
            $m->mot('Nous avons bien reçu votre paiement de :montant. Merci.', [
                'montant' => $p ? $m->prix($p->montant, $p->devise) : $v['montant']]),
        ], $m->mot('Voir la facture'));
    }

    public function refusee(Invoice $f, Paiement $p): void
    {
        $m = Marque::de($p->marque ? $p : $f);
        $v = $this->valeurs($f, $m);

        $this->client($f, $m, $m->mot('Paiement non confirmé pour la facture :reference', $v), [
            $m->mot('Nous n\'avons pas pu confirmer votre paiement. La facture reste à régler.'),
            $m->mot('Si l\'argent a quitté votre compte, répondez-nous avec le reçu avant de payer de nouveau.'),
        ], $m->mot('Voir et payer la facture'));
    }

    public function rappel(Invoice $f): void
    {
        $m = Marque::de($f);
        $v = $this->valeurs($f, $m);
        $sujet = $m->mot('Rappel : facture :reference à régler', $v);
        $texte = $m->mot('Votre facture de :montant devait être réglée avant le :date.', $v);

        $this->client($f, $m, $sujet, [$texte], $m->mot('Voir et payer la facture'));

        if (filled($f->client?->phone)) {
            rescue(fn () => $this->notifications->whatsapp($f->client->phone,
                implode("\n\n", [$m->nom(), $sujet, $texte, $this->lien($f, $m)]), $f->client->name, Invoice::class, $f->id));
        }
    }

    public function sommeEnTrop(Invoice $f, Paiement $p, string $motif): void
    {
        $this->equipe("Paiement en trop : {$p->reference}", [$motif, "Reçu : {$p->montant_affiche} par {$p->passerelle_nom}.",
            Marque::lienGovibe('erp.transactions.show', $p)]);
    }

    public function sansObjet(Abonnement $a, Paiement $p): void
    {
        $this->equipe("Paiement à rembourser : {$p->reference}", ["L'abonnement {$a->reference} est terminé et n'a plus rien à régler.",
            "Reçu : {$p->montant_affiche} par {$p->passerelle_nom}.", Marque::lienGovibe('erp.transactions.show', $p)]);
    }

    public function suspenduRegle(Abonnement $a, Invoice $f): void
    {
        $this->equipe("Service à rétablir : {$a->reference}", [
            "Le client a réglé la facture {$f->reference}, mais son service « {$a->plan_nom} » est toujours suspendu.",
            Marque::lienGovibe('erp.abonnements.show', $a)]);
    }

    /** @return array<string, string> */
    private function valeurs(Invoice $f, Marque $m): array
    {
        return ['reference' => $f->reference, 'montant' => $m->prix($f->total, $f->devise), 'date' => (string) $m->date($f->due_date)];
    }

    private function lien(Invoice $f, Marque $m): string
    {
        return $m->lien('portail.factures.show', $f->reference);
    }

    /** @param array<int, string> $lignes */
    private function client(Invoice $f, Marque $m, string $sujet, array $lignes, string $bouton): void
    {
        if (filled($f->client?->email)) {
            $this->courriel($f->client->email, $f->client->name, $sujet, $lignes, $m, $f->id, [$bouton, $this->lien($f, $m)]);
        }
    }

    /** @param array<int, string> $lignes */
    private function equipe(string $sujet, array $lignes): void
    {
        $this->courriel(config('domaines.email_alertes') ?: config('mail.from.address'), 'Équipe GOVIBE', $sujet, $lignes, new Marque);
    }

    /** @param array<int, string> $lignes */
    private function courriel(string $a, string $nom, string $sujet, array $lignes, Marque $m, ?int $id = null, ?array $bouton = null): void
    {
        DB::afterCommit(fn () => rescue(fn () => $this->notifications->email($a, $nom, $sujet,
            view('emails.domaine', ['sujet' => $sujet, 'nom' => $nom, 'lignes' => $lignes, 'marque' => $m, 'bouton' => $bouton])->render(),
            Invoice::class, $id, $m->estVoadix() ? $m->nom() : null)));
    }
}
