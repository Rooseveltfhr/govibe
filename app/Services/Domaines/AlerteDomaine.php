<?php

namespace App\Services\Domaines;

use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\Registraire;
use App\Services\NotificationService;
use App\Support\Marque;

/**
 * Les messages du module. Chaque envoi est isolé (rescue) : un courriel qui ne
 * part pas ne doit jamais remettre en cause une livraison déjà faite.
 */
class AlerteDomaine
{
    public function __construct(private NotificationService $notifications) {}

    public function domaineLivre(CommandeDomaine $c): void
    {
        $m = Marque::de($c);
        $nom = ['nom' => $c->nom];
        $echeance = $m->date($c->domaine?->expire_le);
        $renouvele = $c->type === 'renouvellement';

        $this->client($c, $m->mot($renouvele ? 'Votre domaine :nom est renouvelé' : 'Votre domaine :nom est actif', $nom), array_filter([
            $m->mot($renouvele ? 'Le domaine :nom est renouvelé pour 12 mois.' : 'Le domaine :nom est enregistré à votre nom.', $nom),
            $echeance ? $m->mot('Prochaine échéance : :date.', ['date' => $echeance]) : null,
            $renouvele ? null
                : $m->mot('Vous allez peut-être recevoir un message du registraire vous demandant de confirmer votre adresse e-mail : cliquez sur son lien, sinon le domaine peut être suspendu.'),
            $m->mot('Gérez-le depuis votre espace client : :lien', ['lien' => Marque::lienGovibe('portail.domaines.index')]),
        ]));
    }

    public function transfertLance(CommandeDomaine $c): void
    {
        $m = Marque::de($c);

        $this->client($c, $m->mot('Transfert de :nom lancé', ['nom' => $c->nom]), [
            $m->mot('Le transfert de :nom vers :marque est lancé. Il prend généralement de 5 à 7 jours.', ['nom' => $c->nom]),
            $m->mot('Votre site et vos e-mails continuent de fonctionner pendant ce temps.'),
        ]);
    }

    public function rappel(Domaine $d, int $jours): void
    {
        $m = Marque::de($d->commandes()->latest('id')->first());
        $v = ['nom' => $d->nom, 'date' => $m->date($d->expire_le), 'jours' => $jours, 'lien' => Marque::lienGovibe('portail.domaines.show', $d)];
        $lignes = [
            $m->mot($jours > 1 ? 'Votre domaine :nom expire le :date (dans :jours jours).' : 'Votre domaine :nom expire le :date (dans 1 jour).', $v),
            $m->mot('Sans renouvellement, votre site et vos adresses e-mail cesseront de fonctionner, et un tiers pourra acheter le nom.'),
            $m->mot('Renouveler : :lien', $v),
        ];
        $client = $d->client;

        if (filled($client?->email)) {
            $this->courriel($client->email, $client->name, $m->mot(':nom expire le :date', $v), $lignes, 'domaine', $d->id, $m);
        }

        if (filled($client?->phone)) {
            rescue(fn () => $this->notifications->whatsapp(
                $client->phone, $m->nom()."\n\n".implode("\n\n", $lignes), $client->name, 'domaine', $d->id,
            ));
        }
    }

    public function commandeBloquee(CommandeDomaine $c): void
    {
        $this->equipe("Commande {$c->reference} à vérifier", [
            "{$c->type_libelle} de {$c->nom} — payée, non livrée.",
            'Motif : '.$c->motif,
            Marque::lienGovibe('erp.domaines.commande', $c),
        ]);
    }

    public function absencesMassives(Registraire $r, int $absents, int $lus): void
    {
        $this->equipe("Domaines introuvables chez {$r->nom}", [
            "{$absents} domaines sur {$lus} sont introuvables dans le compte {$r->nom}. Les clés API sont peut-être celles d'un autre compte. Aucun domaine n'a été retiré.",
        ]);
    }

    public function domaineSorti(Domaine $d): void
    {
        $this->equipe("{$d->nom} n'est plus dans le compte", [
            "{$d->nom} est introuvable chez {$d->registraire->nom} depuis trois lectures. Il a été transféré ailleurs ou perdu : ses rappels sont arrêtés.",
        ]);
    }

    public function soldeBas(Registraire $r): void
    {
        $this->equipe("Solde bas chez {$r->nom}", [
            "Il reste {$r->solde} USD sur le compte {$r->nom}. Sans solde, les domaines payés par vos clients ne s'enregistrent pas.",
        ]);
    }

    /** @param array<int, string> $lignes */
    private function client(CommandeDomaine $c, string $sujet, array $lignes): void
    {
        $this->courriel($c->email, $c->nom_complet, $sujet, $lignes, 'commande_domaine', $c->id, Marque::de($c));
    }

    /** @param array<int, string> $lignes */
    private function equipe(string $sujet, array $lignes): void
    {
        $this->courriel(
            config('domaines.email_alertes') ?: config('mail.from.address'),
            'Équipe GOVIBE', $sujet, $lignes, 'alerte_domaine', null,
        );
    }

    /** @param array<int, string> $lignes */
    private function courriel(string $a, string $nom, string $sujet, array $lignes, string $contexte, ?int $id, ?Marque $marque = null): void
    {
        rescue(fn () => $this->notifications->email($a, $nom, $sujet,
            view('emails.domaine', ['sujet' => $sujet, 'nom' => $nom, 'lignes' => $lignes, 'marque' => $marque ?? new Marque])->render(),
            $contexte, $id, $marque?->estVoadix() ? $marque->nom() : null));
    }
}
