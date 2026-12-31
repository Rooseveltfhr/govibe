<?php

namespace App\Services\Factures;

use App\Models\Invoice;
use App\Support\Marque;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Le même document pour l'équipe et pour le client. */
class FacturePdf
{
    public function __construct(private FacturesClient $factures) {}

    public function telecharger(Invoice $facture, Marque $marque): Response
    {
        $facture->loadMissing(['client', 'items', 'abonnement.plan', 'paiement']);

        return Pdf::loadView('factures.pdf', [
            'f' => $facture,
            'm' => $marque,
            'lignes' => $this->factures->lignes($facture, $marque),
        ])->setPaper('a4')->download(Str::slug($marque->mot('Facture')).'-'.$facture->reference.'.pdf');
    }
}
