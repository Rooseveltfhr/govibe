<?php

namespace App\Http\Controllers\Portail;

use App\Http\Controllers\Concerns\PaieUneCommandeDomaine;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PasserellePaiement;
use App\Services\Factures\FacturePdf;
use App\Services\Factures\FacturesClient;
use App\Services\Factures\ReglementFacture;
use App\Services\PaiementService;
use App\Services\TarifPasserelle;
use App\Support\Marque;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Lire, télécharger et régler une facture depuis l'espace client. */
class FactureController extends Controller
{
    use PaieUneCommandeDomaine;

    public function __construct(
        private FacturesClient $factures,
        private ReglementFacture $reglements,
        private TarifPasserelle $tarifs,
    ) {}

    public function show(string $reference)
    {
        $facture = $this->trouver($reference);
        $this->reglements->relirePaiementsCommences($facture, recent: true);
        $marque = Marque::courante();
        $obstacle = $this->reglements->obstacle($facture);

        return view($marque->vue('portail.facture'), [
            'facture' => $facture,
            'lignes' => $this->factures->lignes($facture, $marque),
            'payable' => $obstacle === null,
            'enVerification' => $facture->estAPayer() && $obstacle !== null,
            'dernierRefuse' => $obstacle === null && $facture->paiements()->latest('id')->value('statut') === 'echoue',
            'moyens' => $obstacle === null
                ? $this->tarifs->passerellesPour((float) $facture->total, $facture->devise, $facture->conversion_gelee) : [],
            'montants' => ['ttc' => (float) $facture->total],
        ]);
    }

    public function pdf(string $reference, FacturePdf $pdf)
    {
        return $pdf->telecharger($this->trouver($reference), Marque::courante());
    }

    public function payer(Request $request, string $reference, PaiementService $paiements): RedirectResponse
    {
        $facture = $this->trouver($reference);
        $this->reglements->relirePaiementsCommences($facture);

        if ($obstacle = $this->reglements->obstacle($facture)) {
            return $this->versLaFacture($facture)->withErrors(['moyen_paiement' => $this->mot($obstacle)]);
        }

        $request->validate(
            $this->reglesPaiement($this->tarifs, (float) $facture->total, $facture->devise, $facture->conversion_gelee),
            $this->traduire($this->messagesPaiement()),
        );

        $passerelle = PasserellePaiement::public()->where('code', $request->input('moyen_paiement'))->firstOrFail();

        try {
            $paiement = $this->reglements->ouvrir($facture, $passerelle, auth('client')->user(), $request->file('preuve'), $request->ip());
        } catch (\DomainException $e) {
            return $this->versLaFacture($facture)->withErrors(['moyen_paiement' => $this->mot($e->getMessage())]);
        }

        if (! $passerelle->estApi()) {
            return $this->versLaFacture($facture)
                ->with('succes', $this->mot('Merci. Nous vérifions votre paiement et vous écrivons dès qu\'il est confirmé.'));
        }

        $resultat = $paiements->initier($paiement);

        return $resultat->reussi && $resultat->urlRedirection
            ? redirect()->away($resultat->urlRedirection)
            : $this->versLaFacture($facture)
                ->with('avertissement', $this->mot('Le paiement automatique n\'a pas pu démarrer. Réessayez ou contactez-nous.'));
    }

    /** Celle d'un autre client répond comme une facture qui n'existe pas. */
    private function trouver(string $reference): Invoice
    {
        return $this->factures->pour(auth('client')->user()->client_id)
            ->with(['items', 'client', 'abonnement.plan', 'paiement'])
            ->where('reference', $reference)->firstOrFail();
    }

    private function versLaFacture(Invoice $facture): RedirectResponse
    {
        return redirect()->to(Marque::courante()->lien('portail.factures.show', $facture->reference));
    }
}
