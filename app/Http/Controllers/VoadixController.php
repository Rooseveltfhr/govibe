<?php

namespace App\Http\Controllers;

use App\Models\PasserellePaiement;
use App\Models\Plan;
use App\Models\TarifDomaine;
use App\Support\Marque;
use Illuminate\Http\Request;

/** Les pages propres au site VOADIX. La commande passe par les contrôleurs communs. */
class VoadixController extends Controller
{
    public function accueil()
    {
        return view('voadix.accueil', [
            'ouverts' => Plan::where('actif', true)->distinct()->pluck('service')
                ->when(TarifDomaine::enVente()->isNotEmpty(), fn ($s) => $s->push('domaine'))->all(),
            // Ceux qui servent vraiment : une passerelle sans numéro ni clé
            // n'est pas proposée à la commande, elle n'est pas annoncée ici.
            'moyens' => PasserellePaiement::public()->get()->reject->est_incomplete->pluck('nom')->unique()->values(),
        ]);
    }

    public function service(string $adresse)
    {
        $service = collect(config('voadix.familles'))->collapse()->get($adresse);
        abort_if($service === null, 404);

        $plans = Plan::actif()->pourService($service)->get();

        return view('voadix.service', [
            'adresse' => $adresse,
            'plans' => $plans,
            'bientot' => $plans->isEmpty() && (Plan::catalogue()[$service]['bientot'] ?? false),
            'voisins' => collect(config('voadix.familles'))->first(fn ($f) => isset($f[$adresse])),
        ]);
    }

    public function plan()
    {
        $adresses = collect(config('voadix.langues'))->keys()->map(fn ($langue) => new Marque('voadix', $langue))
            ->flatMap(fn (Marque $m) => collect(config('voadix.familles'))->collapse()->map(fn ($s) => $m->lienService($s))
                ->prepend($m->lien('home'))->push($m->lien('domaines.transfert'))->values());

        return response()->view('voadix.sitemap', ['adresses' => $adresses])->header('Content-Type', 'application/xml');
    }

    public function inconnu(Request $request)
    {
        // L'espace client est commun et vit sur le domaine de GOVIBE.
        if ($request->isMethodSafe() && $request->is('portail', 'portail/*')) {
            return redirect()->away(Marque::racineGovibe().$request->getRequestUri());
        }

        $langue = array_key_exists($request->segment(1), config('voadix.langues')) ? $request->segment(1) : 'en';
        (new Marque('voadix', $langue))->activer();

        return response()->view('voadix.introuvable', [], 404);
    }

    public function sansWww(Request $request)
    {
        return redirect()->away($request->getScheme().'://'.config('voadix.domaine').$request->getRequestUri(),
            $request->isMethodSafe() ? 301 : 308);
    }
}
