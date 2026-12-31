<?php

namespace App\Http\Controllers\ERP;

use App\Domaines\Registraires\RegistraireException;
use App\Domaines\RegistreRegistraires;
use App\Http\Controllers\Controller;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Models\Registraire;
use App\Models\TarifDomaine;
use App\Services\Domaines\CommandesDomaine;
use App\Services\Domaines\CoutsDomaine;
use App\Services\Domaines\ExecutionDomaine;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class DomaineAdminController extends Controller
{
    public function __construct(private CommandesDomaine $commandes) {}

    public function index(Request $request)
    {
        $q = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $commandes = CommandeDomaine::latest('id');
        $domaines = Domaine::with(['client', 'registraire'])->orderBy('expire_le');

        if ($q !== '') {
            $commandes->where(fn ($w) => $w->where('nom', 'like', "%{$q}%")
                ->orWhere('reference', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%"));
            $domaines->where('nom', 'like', "%{$q}%");
        }

        if (is_string($statut = $request->query('statut')) && $statut !== '') {
            $commandes->where('statut', $statut);
        }

        return view('erp.domaines.index', [
            'commandes' => $commandes->paginate(20, ['*'], 'commandes')->withQueryString(),
            'domaines' => $domaines->paginate(20, ['*'], 'domaines')->withQueryString(),
            'stats' => [
                'domaines' => Domaine::geres()->count(),
                'a_verifier' => CommandeDomaine::where('statut', 'a_verifier')->count(),
                'echeances' => Domaine::geres()->whereBetween('expire_le', [now(), now()->addDays(30)])->count(),
            ],
            'registraires' => Registraire::all(),
        ]);
    }

    public function commande(CommandeDomaine $commande)
    {
        $commande->load(['client', 'domaine', 'registraire', 'paiement', 'preuve', 'facture', 'evenements.user']);

        return view('erp.domaines.commande', compact('commande'));
    }

    public function relancer(Request $request, CommandeDomaine $commande)
    {
        $valide = $request->validate(['code_transfert' => 'nullable|string|max:255']);

        return $this->tenter(
            fn () => $this->commandes->relancer($commande, $request->user()->id,
                $request->boolean('achat_exclu'), $valide['code_transfert'] ?? null),
            'Commande relancée.',
        );
    }

    /** L'achat a été fait à la main chez le registraire. */
    public function rattacher(Request $request, CommandeDomaine $commande, ExecutionDomaine $execution)
    {
        $valide = $request->validate([
            'expire_le' => [Rule::requiredIf($commande->registraire->estManuel()), 'nullable', 'date', 'after:today'],
            'cout_reel' => 'nullable|numeric|min:0|max:99999',
        ], ['expire_le.*' => 'Indiquez l\'échéance donnée par le registre, dans le futur.']);

        return $this->tenter(
            fn () => $execution->rattacher(
                $commande,
                $request->user()->id,
                isset($valide['expire_le']) ? Carbon::parse($valide['expire_le']) : null,
                isset($valide['cout_reel']) ? (float) $valide['cout_reel'] : null,
            ),
            'Commande livrée.',
        );
    }

    /**
     * Registre sans API : personne d'autre ne peut corriger une échéance ni
     * constater qu'un nom est perdu, et il resterait invendable pour toujours.
     */
    public function corriger(Request $request, Domaine $domaine)
    {
        abort_unless($domaine->registraire->estManuel(), 404);

        $valide = $request->validate([
            'expire_le' => 'required|date|after:2000-01-01|before:'.now()->addYears(10)->toDateString(),
        ]);

        $avant = $domaine->only('statut', 'expire_le');
        $domaine->update([
            'expire_le' => $valide['expire_le'],
            'statut' => $request->boolean('sorti') ? 'sorti' : 'actif',
            'dernier_rappel' => null,
        ]);
        EvenementDomaine::noter('corrige', 'agent', $domaine, userId: $request->user()->id, donnees: ['avant' => $avant]);

        return back()->with('success', "{$domaine->nom} mis à jour.");
    }

    public function annuler(Request $request, CommandeDomaine $commande)
    {
        $valide = $request->validate(['motif' => 'required|string|max:500']);

        return $this->tenter(
            fn () => $this->commandes->annuler($commande, $valide['motif'], $request->user()->id),
            'Commande annulée. Si le client a payé, remboursez-le depuis la passerelle.',
        );
    }

    // ── Tarifs et registraire ────────────────────────────

    public function tarifs(RegistreRegistraires $registre)
    {
        return view('erp.domaines.tarifs', [
            'registraires' => Registraire::all(),
            'champs' => fn (Registraire $r) => $registre->champsRequis($r->pilote),
            'tarifs' => TarifDomaine::with('registraire')->orderBy('ordre')->orderBy('extension')->get(),
        ]);
    }

    public function storeTarif(Request $request)
    {
        $saisie = $request->input('extension');
        $request->merge(['extension' => is_string($saisie) ? strtolower(ltrim(trim($saisie), '.')) : null]);

        $valide = $request->validate([
            'extension' => ['required', 'max:63', 'regex:/^[a-z]{2,}(\.[a-z]{2,})?$/D',
                'unique:tarifs_domaine,extension', Rule::notIn(config('domaines.extensions_exclues'))],
            'registraire_id' => 'required|exists:registraires,id',
        ], [
            'extension.not_in' => 'Cette extension impose une durée minimale de plus d\'un an : elle n\'est pas encore prise en charge.',
        ]);

        TarifDomaine::create($valide + ['ordre' => (int) TarifDomaine::max('ordre') + 1]);

        return back()->with('success', "Extension .{$valide['extension']} ajoutée. Actualisez les coûts, puis fixez vos prix.");
    }

    public function updateTarif(Request $request, TarifDomaine $tarif)
    {
        // Un registre sans API ne publie pas ses coûts : l'équipe les saisit.
        $couts = $tarif->registraire->estManuel() ? array_fill_keys(
            ['cout_enregistrement', 'cout_renouvellement', 'cout_transfert'], 'nullable|numeric|min:0|max:99999') : [];

        $tarif->fill($request->validate($couts + [
            'prix_enregistrement' => 'nullable|numeric|min:0.01|max:99999',
            'prix_renouvellement' => 'nullable|numeric|min:0.01|max:99999',
            'prix_transfert' => 'nullable|numeric|min:0.01|max:99999',
            'frais_enregistrement' => 'nullable|numeric|min:0|max:99999',
            'frais_renouvellement' => 'nullable|numeric|min:0|max:99999',
            'frais_transfert' => 'nullable|numeric|min:0|max:99999',
            'tca_taux' => 'required|numeric|min:0|max:100',
            'ordre' => 'required|integer|min:0|max:9999',
        ]) + ['actif' => $request->boolean('actif')]);

        $tarif->calculerPrix();

        if ($tarif->actif && $obstacle = $tarif->obstacle()) {
            return back()->withErrors(['tarif' => ".{$tarif->extension} ne peut pas être mise en vente. {$obstacle}"]);
        }

        $tarif->save();

        return back()->with('success', "Tarif .{$tarif->extension} enregistré.");
    }

    public function configurer(Request $request, Registraire $registraire, RegistreRegistraires $registre)
    {
        if ($registraire->estManuel()) {
            $registraire->update(['actif' => $request->boolean('actif')]);

            return back()->with('success', "{$registraire->nom} enregistré.");
        }

        $valide = $request->validate([
            'environnement' => ['required', Rule::in(['test', 'production'])],
            'solde_alerte' => 'required|numeric|min:0|max:999999',
            'identifiants' => 'nullable|array',
            'identifiants.*' => 'nullable|string|max:500',
        ]);

        $change = $valide['environnement'] !== $registraire->environnement;
        $saisis = array_filter($valide['identifiants'] ?? [], 'filled');
        // En changeant de mode, les anciennes clés ne valent plus rien : les
        // garder enverrait les clés de production au serveur de test.
        $cles = $change ? [] : ($registraire->identifiants ?? []);

        foreach (array_keys($registre->champsRequis($registraire->pilote)) as $champ) {
            if (isset($saisis[$champ])) {
                $cles[$champ] = trim($saisis[$champ]);
            }
        }

        $registraire->fill([
            'environnement' => $valide['environnement'],
            'solde_alerte' => $valide['solde_alerte'],
            'identifiants' => $cles ?: null,
            'actif' => $request->boolean('actif'),
        ]);

        if ($change) {
            $registraire->fill(['solde' => null, 'solde_verifie_le' => null]);
        }

        $registraire->save();

        if ($change) {
            // Les coûts de test ne disent rien des coûts réels : la vente se
            // referme jusqu'à la prochaine lecture.
            $registraire->tarifs()->update(['cout_enregistrement' => null, 'cout_renouvellement' => null,
                'cout_transfert' => null, 'couts_verifies_le' => null]);
        }

        return back()->with('success', $registraire->estConfigure()
            ? "{$registraire->nom} enregistré. Actualisez les coûts pour vérifier la connexion."
            : "{$registraire->nom} enregistré, mais ses clés sont incomplètes.");
    }

    public function actualiser(Registraire $registraire, CoutsDomaine $couts)
    {
        if (! $registraire->estConfigure()) {
            return back()->withErrors(['registraire' => 'Saisissez d\'abord les clés du registraire.']);
        }

        try {
            $couts->actualiser($registraire);
        } catch (RegistraireException $e) {
            return back()->withErrors(['registraire' => $e->getMessage()]);
        }

        return back()->with('success', "Connexion réussie. Solde : {$registraire->solde} USD, coûts à jour.");
    }

    private function tenter(callable $action, string $succes)
    {
        try {
            $action();
        } catch (\DomainException $e) {
            return back()->withErrors(['commande' => $e->getMessage()]);
        }

        return back()->with('success', $succes);
    }
}
