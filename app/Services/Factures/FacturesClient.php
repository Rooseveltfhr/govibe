<?php

namespace App\Services\Factures;

use App\Models\CommandeDomaine;
use App\Models\Invoice;
use App\Support\Marque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Les factures telles qu'un client les voit, sur le site où il se trouve. */
class FacturesClient
{
    public function pour(int $clientId): Builder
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
    public function objets(Collection $factures): array
    {
        $langue = Marque::courante()->langue;
        $domaines = CommandeDomaine::whereIn('invoice_id', $factures->pluck('id'))->pluck('nom', 'invoice_id');

        return $factures->load('abonnement.plan')->mapWithKeys(fn ($f) => [$f->id => $domaines[$f->id]
            ?? $f->abonnement?->plan?->traduit('nom', $langue)
            ?? $f->abonnement?->plan_nom])->filter()->all();
    }

    /**
     * Les lignes de la facture. Leur texte est enregistré en français : sur
     * VOADIX, il est recomposé dans la langue du client.
     *
     * @return array<int, array{texte: string, quantite: float, prix: float, total: float}>
     */
    public function lignes(Invoice $facture, Marque $m): array
    {
        // Une facture sans ligne se décrit de la même façon sur les deux sites.
        $traduit = $m->estVoadix() || $facture->items->isEmpty() ? $this->texteTraduit($facture, $m) : null;

        $lignes = $facture->items->map(fn ($i) => [
            // Une facture de domaine ou d'abonnement n'a qu'une ligne.
            'texte' => $facture->items->count() === 1 && $traduit ? $traduit : $i->description,
            'quantite' => (float) $i->quantity,
            'prix' => (float) $i->unit_price,
            'total' => (float) $i->total,
        ])->all();

        return $lignes ?: [['texte' => $traduit ?? $facture->reference, 'quantite' => 1.0,
            'prix' => (float) $facture->subtotal, 'total' => (float) $facture->subtotal]];
    }

    private function texteTraduit(Invoice $facture, Marque $m): ?string
    {
        $t = fn (string $cle) => trans("voadix.$cle", [], $m->langue);

        if ($a = $facture->abonnement) {
            return implode(' · ', array_filter([
                $a->plan?->traduit('nom', $m->langue) ?? $a->plan_nom,
                $t($a->cycle),
                $facture->periode_debut && $facture->periode_fin
                    ? $m->date($facture->periode_debut).' – '.$m->date($facture->periode_fin) : null,
            ]));
        }

        $c = CommandeDomaine::where('invoice_id', $facture->id)->first();

        return $c ? implode(' · ', [$c->nom, $t("type_{$c->type}"), $t('mois_12')]) : null;
    }
}
