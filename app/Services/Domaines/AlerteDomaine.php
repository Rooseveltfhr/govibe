<?php

namespace App\Services\Domaines;

use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\Registraire;
use App\Services\NotificationService;

/**
 * Les messages du module. Chaque envoi est isolé (rescue) : un courriel qui ne
 * part pas ne doit jamais remettre en cause une livraison déjà faite.
 */
class AlerteDomaine
{
    public function __construct(private NotificationService $notifications) {}

    public function domaineLivre(CommandeDomaine $c): void
    {
        $echeance = $c->domaine?->expire_le?->format('d/m/Y');

        $this->client($c, $c->type === 'renouvellement'
            ? "Votre domaine {$c->nom} est renouvelé"
            : "Votre domaine {$c->nom} est actif", array_filter([
                $c->type === 'renouvellement'
                    ? "Le domaine {$c->nom} est renouvelé pour 12 mois."
                    : "Le domaine {$c->nom} est enregistré à votre nom.",
                $echeance ? "Prochaine échéance : {$echeance}." : null,
                $c->type !== 'renouvellement'
                    ? 'Vous allez peut-être recevoir un message du registraire vous demandant de confirmer votre adresse e-mail : cliquez sur son lien, sinon le domaine peut être suspendu.'
                    : null,
                'Gérez-le depuis votre espace client : '.route('portail.domaines.index'),
            ]));
    }

    public function transfertLance(CommandeDomaine $c): void
    {
        $this->client($c, "Transfert de {$c->nom} lancé", [
            "Le transfert de {$c->nom} vers GOVIBE est lancé. Il prend généralement de 5 à 7 jours.",
            'Votre site et vos e-mails continuent de fonctionner pendant ce temps.',
        ]);
    }

    public function rappel(Domaine $d, int $jours): void
    {
        $date = $d->expire_le->format('d/m/Y');
        $lien = route('portail.domaines.show', $d);
        $lignes = [
            "Votre domaine {$d->nom} expire le {$date} (dans {$jours} jour".($jours > 1 ? 's' : '').').',
            'Sans renouvellement, votre site et vos adresses e-mail cesseront de fonctionner, et un tiers pourra acheter le nom.',
            'Renouveler : '.$lien,
        ];
        $client = $d->client;

        if (filled($client?->email)) {
            $this->courriel($client->email, $client->name, "{$d->nom} expire le {$date}", $lignes, 'domaine', $d->id);
        }

        if (filled($client?->phone)) {
            rescue(fn () => $this->notifications->whatsapp(
                $client->phone, "GOVIBE\n\n".implode("\n\n", $lignes), $client->name, 'domaine', $d->id,
            ));
        }
    }

    public function commandeBloquee(CommandeDomaine $c): void
    {
        $this->equipe("Commande {$c->reference} à vérifier", [
            "{$c->type_libelle} de {$c->nom} — payée, non livrée.",
            'Motif : '.$c->motif,
            route('erp.domaines.commande', $c),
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
        $this->courriel($c->email, $c->nom_complet, $sujet, $lignes, 'commande_domaine', $c->id);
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
    private function courriel(string $a, string $nom, string $sujet, array $lignes, string $contexte, ?int $id): void
    {
        rescue(fn () => $this->notifications->email($a, $nom, $sujet,
            view('emails.domaine', ['sujet' => $sujet, 'nom' => $nom, 'lignes' => $lignes])->render(), $contexte, $id));
    }
}
