<?php

namespace App\Http\Controllers\Concerns;

use App\Models\PasserellePaiement;
use App\Services\Domaines\CommandesDomaine;
use App\Services\TarifPasserelle;
use App\Support\Marque;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Le règlement, identique pour un achat public et un renouvellement au portail. */
trait PaieUneCommandeDomaine
{
    /** Une saisie texte, ou une chaîne vide si le navigateur envoie autre chose. */
    private function texte(Request $request, string $champ, int $max): string
    {
        $valeur = $request->input($champ);

        return is_string($valeur) ? trim(mb_substr($valeur, 0, $max)) : '';
    }

    private function reglesPaiement(TarifPasserelle $tarifs, float $montant, string $devise): array
    {
        // Seules les passerelles réellement proposables sont acceptées.
        $modes = collect($tarifs->passerellesPour($montant, $devise))
            ->mapWithKeys(fn ($m) => [$m['passerelle']->code => $m['passerelle']->mode]);

        return [
            'montant_vu' => $this->regleMontantVu($montant),
            'moyen_paiement' => ['required', Rule::in($modes->keys()->all())],
            // Exigée des moyens manuels seulement. Le SVG est refusé : il peut
            // porter du script exécuté par le navigateur de l'équipe.
            'preuve' => [
                Rule::requiredIf(fn () => is_string(request('moyen_paiement'))
                    && $modes->has(request('moyen_paiement'))
                    && $modes[request('moyen_paiement')] !== 'api'),
                'nullable', 'file', 'mimes:jpeg,jpg,png,webp,heic,pdf', 'max:8192',
            ],
        ];
    }

    /**
     * Le prix a pu changer pendant la saisie : le client confirme le nouveau
     * total plutôt que de devoir autre chose que ce qu'il a lu.
     */
    private function regleMontantVu(float $montant): array
    {
        return ['nullable', 'numeric', fn ($champ, $vu, $refus) => round((float) $vu, 2) === round($montant, 2)
            ?: $refus(Marque::courante()->mot('Le prix vient de changer. Vérifiez le nouveau total avant de commander. Si vous avez déjà payé, contactez-nous.'))];
    }

    /**
     * Les messages, dans la langue du site. VOADIX reçoit aussi les règles
     * que GOVIBE laisse au texte par défaut du cadre.
     *
     * @param  array<string, string>  $messages
     * @return array<string, string>
     */
    private function traduire(array $messages): array
    {
        $marque = Marque::courante();

        if ($marque->estVoadix()) {
            $messages += [
                'required' => 'Ce champ est obligatoire.',
                'email' => 'Cette adresse e-mail ne semble pas valide.',
                'max' => 'Ce texte est trop long.',
                'in' => 'Choisissez une des options proposées.',
                'string' => 'Cette valeur n\'est pas valide.',
                'file' => 'Le fichier n\'a pas pu être lu. Envoyez-le de nouveau.',
                'uploaded' => 'Le fichier n\'a pas pu être lu. Envoyez-le de nouveau.',
            ];
        }

        return array_map(fn ($m) => $marque->mot($m), $messages);
    }

    private function messagesPaiement(): array
    {
        return [
            'moyen_paiement.required' => 'Choisissez votre moyen de paiement.',
            'moyen_paiement.in' => 'Ce moyen de paiement n\'est pas disponible. Choisissez-en un autre.',
            'preuve.required' => 'Ajoutez la capture d\'écran de votre paiement.',
            'preuve.mimes' => 'Envoyez une image (JPG, PNG, WEBP, HEIC) ou un PDF.',
            'preuve.max' => 'Le fichier dépasse 8 Mo. Réduisez-le avant de l\'envoyer.',
        ];
    }

    /** @param callable(PasserellePaiement): array<string, mixed> $donnees */
    private function passerEtPayer(
        Request $request,
        CommandesDomaine $commandes,
        callable $donnees,
        string $routeSuite,
        ?string $succes = null,
    ): RedirectResponse {
        $passerelle = PasserellePaiement::public()->where('code', $request->input('moyen_paiement'))->firstOrFail();

        try {
            $commande = $commandes->passer(...$donnees($passerelle), ...[
                // Une passerelle automatique confirme elle-même : une capture
                // jointe ferait passer une commande impayée pour réglée.
                'preuve' => $passerelle->estApi() ? null : $request->file('preuve'),
                'ip' => $request->ip(),
            ]);
        } catch (\DomainException $e) {
            return back()->withInput($request->except('code_transfert', 'preuve'))
                ->withErrors(['moyen_paiement' => Marque::courante()->mot($e->getMessage())]);
        }

        $resultat = $commandes->initier($commande);

        if ($resultat?->reussi && $resultat->urlRedirection) {
            return redirect()->away($resultat->urlRedirection);
        }

        return redirect()->to(Marque::courante()->lien($routeSuite))
            ->with('commande_domaine_id', $commande->id)
            ->with('avertissement', $resultat
                // Le motif de la passerelle est en français, souvent technique.
                ? ((Marque::courante()->estVoadix() ? null : $resultat->erreur)
                    ?: Marque::courante()->mot('Le paiement automatique n\'a pas pu démarrer. Réessayez ou contactez-nous.'))
                : null)
            // Jamais annoncé quand le paiement n'a pas pu démarrer.
            ->with('succes', $resultat ? null : $succes);
    }
}
