<?php

namespace App\Http\Controllers\ERP;

use App\Hebergement\ServeurException;
use App\Http\Controllers\Controller;
use App\Models\Abonnement;
use App\Models\CompteHebergement;
use App\Models\Plan;
use App\Models\ServeurHebergement;
use App\Services\Hebergement\ComptesHebergement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HebergementAdminController extends Controller
{
    public function index(Request $request)
    {
        $statut = $request->query('statut');

        return view('erp.hebergement.index', [
            'serveurs' => ServeurHebergement::withCount(['comptes' => fn ($q) => $q->where('statut', '!=', 'annule')])->orderBy('id')->get(),
            'plans' => Plan::whereNotNull('forfait_serveur')->orderBy('ordre')->get(),
            'comptes' => CompteHebergement::with(['serveur', 'abonnement.client', 'commande'])
                ->when(is_string($statut) && $statut !== '', fn ($q) => $q->where('statut', $statut))
                ->latest('id')->paginate(30)->withQueryString(),
        ]);
    }

    public function enregistrer(Request $request, ?ServeurHebergement $serveur = null)
    {
        $serveur ??= new ServeurHebergement;
        $hote = ['required', 'string', 'max:190', 'regex:/^(?=.*[a-z])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/D'];
        $valide = $request->validate([
            'nom' => 'required|string|max:80',
            'hote' => $hote, 'ns1' => $hote, 'ns2' => [...$hote, 'different:ns1'],
            'port' => ['required', Rule::in(['2222', '443', 2222, 443])],
            'utilisateur' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9_.|-]+$/D'],
            'cle' => 'nullable|string|max:500',
            'ip' => 'required|ip',
            'capacite' => 'nullable|integer|min:1|max:100000',
        ], ['hote.regex' => 'Adresse du serveur : un nom comme serveur.exemple.com, sans https://.',
            'ns1.regex' => 'Serveur de noms 1 : un nom comme ns1.exemple.com.', 'ns2.regex' => 'Serveur de noms 2 : un nom comme ns2.exemple.com.']);

        // Une clé enregistrée ne part jamais vers une autre machine.
        $change = $serveur->hote !== $valide['hote'] || $serveur->utilisateur !== $valide['utilisateur'] || $serveur->port !== (int) $valide['port'];
        $cle = trim((string) ($valide['cle'] ?? '')) ?: ($change ? null : $serveur->cle);

        $serveur->fill(['cle' => $cle, 'actif' => false] + $valide);

        if (! $request->boolean('actif')) {
            $serveur->save();

            return back()->with('success', "{$serveur->nom} enregistré. Il ne reçoit pas de nouveaux comptes.");
        }

        // Ouvert seulement s'il répond. Rien n'est enregistré avant la réponse :
        // un serveur ouvert ne manque pas les commandes payées pendant l'essai.
        $erreur = $this->essayer($serveur, $remarques);
        $serveur->fill(['actif' => $erreur === null])->save();

        if ($erreur) {
            return back()->withErrors("Serveur enregistré mais laissé fermé. {$erreur}");
        }

        return $this->reussi("{$serveur->nom} répond et reçoit les nouveaux comptes.", $remarques);
    }

    public function tester(ServeurHebergement $serveur)
    {
        if ($erreur = $this->essayer($serveur, $remarques, $forfaits)) {
            return back()->withErrors($erreur);
        }

        $serveur->save();

        return $this->reussi("{$serveur->nom} répond. Forfaits trouvés : ".(implode(', ', $forfaits) ?: 'aucun').'.', $remarques);
    }

    public function creer(Request $request, Abonnement $abonnement, ComptesHebergement $comptes)
    {
        $valide = $request->validate(['domaine' => 'required|string|max:190']);

        return $this->tenter(function () use ($comptes, $abonnement, $valide) {
            $compte = $comptes->preparerAbonnement($abonnement, $valide['domaine']);

            return $compte->statut === 'a_verifier' ? "Compte à vérifier : {$compte->motif}" : 'Le compte sera créé dans la minute.';
        });
    }

    public function relancer(Request $request, CompteHebergement $compte, ComptesHebergement $comptes)
    {
        $valide = $request->validate(['domaine' => 'nullable|string|max:190']);

        return $this->tenter(function () use ($comptes, $compte, $valide) {
            $doute = $comptes->relancer($compte, $valide['domaine'] ?? null);

            return $doute ? "Domaine changé, à vérifier : {$doute} Réessayez sans le changer pour confirmer." : 'Nouvel essai dans la minute.';
        });
    }

    public function renvoyer(CompteHebergement $compte, ComptesHebergement $comptes)
    {
        return $this->tenter(function () use ($comptes, $compte) {
            if (! $comptes->envoyerAcces($compte)) {
                throw new \DomainException('Le message n\'est pas parti. Vérifiez l\'envoi des courriels du site.');
            }

            $compte->update(['motif' => null]);

            return "Accès renvoyés au client pour {$compte->domaine}.";
        });
    }

    public function annuler(CompteHebergement $compte, ComptesHebergement $comptes)
    {
        return $this->tenter(function () use ($comptes, $compte) {
            $comptes->annuler($compte);

            return 'Création annulée. Rien n\'a été supprimé sur le serveur.';
        });
    }

    /** @param array<int, string> $remarques */
    private function reussi(string $message, array $remarques)
    {
        $retour = back()->with('success', $message);

        return $remarques ? $retour->withErrors($remarques) : $retour;
    }

    private function tenter(callable $action)
    {
        try {
            return back()->with('success', $action());
        } catch (\DomainException $e) {
            return back()->withErrors($e->getMessage());
        }
    }

    /** Message d'erreur, ou null. Les remarques n'empêchent pas d'ouvrir. */
    private function essayer(ServeurHebergement $serveur, ?array &$remarques = [], ?array &$forfaits = []): ?string
    {
        $remarques = [];

        if (blank($serveur->cle)) {
            return 'Saisissez la login key de ce compte.';
        }

        try {
            ['forfaits' => $forfaits, 'ips' => $ips] = $serveur->api()->inventaire();
        } catch (ServeurException $e) {
            return $e->getMessage();
        }

        $serveur->teste_le = now();

        if ($ips && ! in_array($serveur->ip, $ips, true)) {
            $remarques[] = "L'adresse IP {$serveur->ip} n'est pas dans la liste du serveur : ".implode(', ', $ips).'.';
        }

        foreach (Plan::whereNotNull('forfait_serveur')->pluck('forfait_serveur', 'nom') as $plan => $forfait) {
            if (! in_array($forfait, $forfaits, true)) {
                $remarques[] = "Le plan « {$plan} » demande le forfait « {$forfait} », absent du serveur.";
            }
        }

        return null;
    }
}
