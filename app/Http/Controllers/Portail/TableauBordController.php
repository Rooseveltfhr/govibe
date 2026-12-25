<?php

namespace App\Http\Controllers\Portail;

use App\Http\Controllers\Controller;
use App\Models\Abonnement;
use App\Models\Booking;
use App\Models\CommandeAbonnement;
use App\Models\CommandeDomaine;
use App\Models\DemandeAgentIa;
use App\Models\Domaine;
use App\Models\InscriptionSession;
use App\Models\Invoice;
use App\Support\Marque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TableauBordController extends Controller
{
    /**
     * Le portail GOVIBE rassemble toutes les unités d'affaires. Celui de
     * VOADIX ne montre que ce que VOADIX vend : ailleurs, le client n'a pas à
     * découvrir ses formations ou ses réservations sous une autre marque.
     */
    public function index()
    {
        $compte = auth('client')->user();
        $clientId = $compte->client_id;
        $factures = $this->facturesDe($clientId)->latest('issued_date')->take(5)->get();

        return view(Marque::courante()->vue('portail.tableau-bord'), [
            'compte' => $compte,
            'client' => $compte->client,
            'factures' => $factures,
            'objets' => $this->objets($factures),
            // Un total par devise : additionner des gourdes et des dollars
            // donnerait un montant que personne ne doit.
            'aRegler' => $this->facturesDe($clientId)->whereIn('status', ['sent', 'overdue'])
                ->selectRaw('devise, SUM(total) as somme')->groupBy('devise')->orderBy('devise')->pluck('somme', 'devise'),
            'services' => $this->servicesDuClient($clientId),
            'aRenouveler' => Domaine::geres()->where('client_id', $clientId)
                ->whereBetween('expire_le', [now(), now()->addDays(31)])->orderBy('expire_le')->limit(10)->get(),
        ]);
    }

    public function services()
    {
        $compte = auth('client')->user();

        return view(Marque::courante()->vue('portail.services'), [
            'compte' => $compte,
            'services' => $this->servicesDuClient($compte->client_id),
        ]);
    }

    public function factures()
    {
        $compte = auth('client')->user();
        $factures = $this->facturesDe($compte->client_id)->latest('issued_date')->paginate(20);

        return view(Marque::courante()->vue('portail.factures'), [
            'compte' => $compte,
            'factures' => $factures,
            'objets' => $this->objets($factures->getCollection()),
        ]);
    }

    private function facturesDe(int $clientId): Builder
    {
        $marque = Marque::courante();

        return Invoice::where('client_id', $clientId)
            // Un brouillon n'est pas encore une facture.
            ->where('status', '!=', 'draft')
            ->when($marque->estVoadix(), fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('abonnement', fn ($a) => $a->whereIn('service', $marque->services()))
                ->orWhereIn('id', CommandeDomaine::where('client_id', $clientId)->whereNotNull('invoice_id')->select('invoice_id'))));
    }

    /**
     * Ce que chaque facture règle : une référence seule ne dit rien au client.
     *
     * @param  Collection<int, Invoice>  $factures
     * @return array<int, string>
     */
    private function objets(Collection $factures): array
    {
        $langue = Marque::courante()->langue;
        $domaines = CommandeDomaine::whereIn('invoice_id', $factures->pluck('id'))->pluck('nom', 'invoice_id');

        return $factures->load('abonnement.plan')->mapWithKeys(fn ($f) => [$f->id => $domaines[$f->id]
            ?? $f->abonnement?->plan?->traduit('nom', $langue)
            ?? $f->abonnement?->plan_nom])->filter()->all();
    }

    /**
     * Chaque unité d'affaires rend la même forme, pour que le portail les
     * présente ensemble sans connaître leurs tables.
     */
    private function servicesDuClient(int $clientId): array
    {
        $m = Marque::courante();
        $voadix = $m->estVoadix();
        $nomService = fn (string $service, string $defaut) => $voadix && ($a = Marque::adresse($service))
            ? __("voadix.pages.{$a}.menu") : $defaut;

        $abonnements = Abonnement::with('plan')->where('client_id', $clientId)->when($voadix, fn ($q) => $q->whereIn('service', $m->services()))->latest()->get()
            ->map(fn ($a) => [
                'unite' => $nomService($a->service, 'Abonnements'),
                'icone' => 'fa-arrows-rotate',
                'titre' => $voadix ? ($a->plan?->traduit('nom', $m->langue) ?? $a->plan_nom) : $a->plan_nom,
                'detail' => $voadix
                    ? __("voadix.{$a->cycle}").' · '.$m->prix($a->montant_ttc, $a->devise)
                    : $a->cycle_libelle.' · '.number_format($a->montant_ttc, 2, ',', ' ').' '.$a->devise,
                'statut' => $m->mot($a->statut_libelle),
                'etat' => match ($a->statut) {
                    'actif', 'essai' => 'actif',
                    'resilie', 'expire' => 'termine',
                    default => 'en_cours',
                },
                'date' => $a->created_at,
                'reference' => $a->reference,
            ]);

        // Les commandes figurent à côté des abonnements : entre le règlement et
        // la mise en service il s'écoule des heures, et le client doit voir que
        // sa commande existe au lieu d'un portail vide.
        $commandes = CommandeAbonnement::with('plan')->where('client_id', $clientId)
            // Mise en service, une commande apparaît déjà comme abonnement.
            ->when($voadix, fn ($q) => $q->whereIn('service', $m->services())->whereNull('abonnement_id'))->latest()->get()
            ->map(fn ($c) => [
                'unite' => $voadix ? __('voadix.compte.commande') : 'Commandes',
                'icone' => 'fa-bag-shopping',
                'titre' => $voadix ? ($c->plan?->traduit('nom', $m->langue) ?? $c->plan_nom) : $c->plan_nom,
                'detail' => $nomService($c->service, $c->service_libelle).' · '
                    .($voadix ? $m->prix($c->montant_a_payer, $c->devise_paiement) : $c->montant_affiche),
                'statut' => $m->mot($c->statut_libelle),
                'etat' => match ($c->statut) {
                    'livree' => 'actif',
                    'annulee' => 'termine',
                    default => 'en_cours',
                },
                'date' => $c->created_at,
                'reference' => $c->reference,
            ]);

        $domaines = Domaine::where('client_id', $clientId)->latest()->get()
            ->map(fn ($d) => [
                'unite' => $nomService('domaine', 'Noms de domaine'),
                'icone' => 'fa-globe',
                'titre' => $d->nom,
                'detail' => $d->expire_le ? $m->mot('Échéance le :date', ['date' => $m->date($d->expire_le)]) : null,
                'statut' => $m->mot($d->statut_libelle),
                'etat' => match (true) {
                    $d->statut !== 'actif' || $d->estExpire() => 'termine',
                    $d->statut_libelle === 'À renouveler' => 'en_cours',
                    default => 'actif',
                },
                'date' => $d->created_at,
                'reference' => '.'.$d->extension,
            ]);

        if ($voadix) {
            return $abonnements->concat($commandes)->concat($domaines)->sortByDesc('date')->values()->all();
        }

        $agents = DemandeAgentIa::where('client_id', $clientId)->latest()->get()
            ->map(fn ($d) => [
                'unite' => 'Agents IA',
                'icone' => 'fa-robot',
                'titre' => $d->agent_nom,
                'detail' => $d->canal_lisible,
                'statut' => $d->statut_libelle,
                'etat' => $d->statut === 'actif' ? 'actif' : ($d->statut === 'termine' ? 'termine' : 'en_cours'),
                'date' => $d->created_at,
                'reference' => $d->reference,
            ]);

        $formations = InscriptionSession::with('session')->where('client_id', $clientId)->latest()->get()
            ->map(fn ($i) => [
                'unite' => 'Formations',
                'icone' => 'fa-graduation-cap',
                'titre' => $i->session?->titre ?? 'Formation',
                'detail' => $i->mode_lisible,
                'statut' => $i->statut_libelle,
                'etat' => $i->statut === 'confirmee' ? 'actif' : ($i->statut === 'rejetee' ? 'termine' : 'en_cours'),
                'date' => $i->created_at,
                'reference' => $i->reference,
            ]);

        $reservations = Booking::where('client_id', $clientId)->latest()->get()
            ->map(fn ($b) => [
                'unite' => 'Espaces',
                'icone' => 'fa-calendar-check',
                'titre' => $b->title ?: 'Réservation',
                'detail' => $b->start_datetime?->format('d/m/Y H:i'),
                'statut' => ucfirst((string) $b->status),
                'etat' => $b->status === 'cancelled' ? 'termine' : 'en_cours',
                'date' => $b->created_at,
                'reference' => $b->reference,
            ]);

        return $abonnements->concat($commandes)->concat($domaines)->concat($agents)
            ->concat($formations)->concat($reservations)
            ->sortByDesc('date')->values()->all();
    }
}
