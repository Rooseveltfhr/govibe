<?php

namespace App\Http\Controllers;

use App\Domaines\NomDomaine;
use App\Domaines\Registraires\RegistraireException;
use App\Http\Controllers\Concerns\PaieUneCommandeDomaine;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\TarifDomaine;
use App\Services\Domaines\CommandesDomaine;
use App\Services\Domaines\RechercheDomaine;
use App\Services\TarifPasserelle;
use App\Support\Marque;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** Recherche et achat d'un nom de domaine, sans compte. */
class DomaineController extends Controller
{
    use PaieUneCommandeDomaine;

    public function __construct(
        private RechercheDomaine $recherche,
        private CommandesDomaine $commandes,
        private TarifPasserelle $tarifs,
    ) {}

    public function recherche(Request $request)
    {
        $saisie = $this->texte($request, 'q', 100);

        return view(Marque::courante()->vue('domaines.recherche'), [
            'q' => $saisie,
            'recherche' => $saisie === '' ? null : $this->recherche->chercher($saisie),
            'tarifs' => TarifDomaine::enVente(),
            'whatsapp' => $this->whatsapp(),
        ]);
    }

    /** Point d'entrée du transfert : le client saisit le nom qu'il possède. */
    public function transfert(Request $request)
    {
        $tarifs = TarifDomaine::enVente()->filter->transfertPossible()->values();
        $saisie = $this->texte($request, 'nom', 300);
        $nom = NomDomaine::lire($saisie, $tarifs->pluck('extension')->all());

        if ($nom) {
            return redirect()->to(Marque::courante()->lien('domaines.commande', ['nom' => (string) $nom, 'type' => 'transfert']));
        }

        return view(Marque::courante()->vue('domaines.transfert'), [
            'saisie' => $saisie,
            'tarifs' => $tarifs,
            'whatsapp' => $this->whatsapp(),
        ]);
    }

    public function commande(Request $request)
    {
        [$type, $nom, $tarif] = $this->demande($request);

        if (! $nom) {
            return redirect()->to(Marque::courante()->lien('domaines.recherche', ['q' => $this->texte($request, 'nom', 100)]));
        }

        $montants = $tarif->montants($type);

        return view(Marque::courante()->vue('domaines.commande'), [
            'type' => $type,
            'nom' => (string) $nom,
            'tarif' => $tarif,
            'montants' => $montants,
            'moyens' => $this->tarifs->passerellesPour($montants['ttc'], $tarif->devise),
            'whatsapp' => $this->whatsapp(),
        ]);
    }

    public function store(Request $request)
    {
        [$type, $nom, $tarif] = $this->demande($request);

        if (! $nom) {
            return redirect()->to(Marque::courante()->lien('domaines.recherche'))
                ->withErrors(['nom' => Marque::courante()->mot('Ce nom de domaine n\'est pas valide.')]);
        }

        $montants = $tarif->montants($type);
        $request->merge(['telephone' => $this->telephone($request)]);

        $valide = $request->validate([
            'prenom' => 'required|string|max:60',
            'nom_famille' => 'required|string|max:60',
            'organisation' => 'nullable|string|max:100',
            'email' => 'required|email:filter|max:190',
            'telephone' => ['required', 'regex:/^\+[1-9]\d{7,14}$/D'],
            'adresse' => 'required|string|max:120',
            'ville' => 'required|string|max:60',
            'region' => 'required|string|max:60',
            'code_postal' => 'required|string|max:16',
            'pays' => ['required', Rule::in(array_keys(config('domaines.pays')))],
            'code_transfert' => [Rule::requiredIf($type === 'transfert'), 'nullable', 'string', 'max:255'],
            'conditions' => 'accepted',
        ] + $this->reglesPaiement($this->tarifs, $montants['ttc'], $tarif->devise), $this->traduire([
            'telephone.regex' => 'Indiquez le numéro avec l\'indicatif du pays, par exemple +509 3700 0000.',
            'conditions.accepted' => 'Confirmez que ces informations sont exactes.',
            'required' => 'Ce champ est obligatoire.',
        ] + $this->messagesPaiement()));

        if ($type === 'enregistrement') {
            try {
                if (! $this->recherche->estCommandable($nom, $tarif)) {
                    return redirect()->to(Marque::courante()->lien('domaines.recherche', ['q' => (string) $nom]))
                        ->withErrors(['nom' => Marque::courante()->mot(':nom n\'est plus disponible. Choisissez-en un autre.', ['nom' => (string) $nom])]);
                }
            } catch (RegistraireException $e) {
                Log::warning('Commande de domaine impossible', ['motif' => $e->getMessage()]);

                return back()->withInput($request->except('code_transfert'))->withErrors([
                    'nom' => Marque::courante()->mot('La disponibilité ne peut pas être vérifiée en ce moment. Réessayez dans quelques minutes.'),
                ]);
            }
        } elseif (Domaine::occupant($tarif->registraire->environnement)->where('nom', (string) $nom)->exists()) {
            return back()->withInput($request->except('code_transfert'))
                ->withErrors(['nom' => Marque::courante()->mot('Ce domaine est déjà géré par :marque. Renouvelez-le depuis votre espace client.')]);
        } elseif (CommandeDomaine::reservantes()->where('environnement', $tarif->registraire->environnement)
            ->where('nom', (string) $nom)->exists()) {
            return back()->withInput($request->except('code_transfert'))
                ->withErrors(['nom' => Marque::courante()->mot('Une demande est déjà en cours pour ce domaine.')]);
        }

        return $this->passerEtPayer($request, $this->commandes, fn ($passerelle) => [
            'type' => $type,
            'nom' => (string) $nom,
            'tarif' => $tarif,
            'passerelle' => $passerelle,
            'acheteur' => [
                'nom_complet' => $valide['prenom'].' '.$valide['nom_famille'],
                'entreprise' => $valide['organisation'] ?? null,
                'email' => $valide['email'],
                'whatsapp' => $valide['telephone'],
            ],
            'titulaire' => [
                'prenom' => $valide['prenom'],
                'nom' => $valide['nom_famille'],
                'organisation' => $valide['organisation'] ?? null,
                'adresse' => $valide['adresse'],
                'ville' => $valide['ville'],
                'region' => $valide['region'],
                'code_postal' => $valide['code_postal'],
                'pays' => $valide['pays'],
                'email' => $valide['email'],
                'telephone' => $valide['telephone'],
            ],
            'codeTransfert' => $type === 'transfert' ? $valide['code_transfert'] : null,
        ], 'domaines.merci');
    }

    public function merci(Request $request)
    {
        // Par la session, jamais par l'URL : la page porte des données
        // personnelles.
        $commande = CommandeDomaine::find(session('commande_domaine_id'));

        if (! $commande) {
            return redirect()->to(Marque::courante()->lien('domaines.recherche'));
        }

        $request->session()->reflash();

        return view(Marque::courante()->vue('domaines.merci'), [
            'commande' => $commande,
            'avertissement' => session('avertissement'),
            'whatsapp' => $this->whatsapp(),
        ]);
    }

    /**
     * Relit le nom et son tarif depuis le catalogue : le prix ne vient jamais
     * du navigateur.
     *
     * @return array{0: string, 1: ?NomDomaine, 2: ?TarifDomaine}
     */
    private function demande(Request $request): array
    {
        $type = $request->input('type') === 'transfert' ? 'transfert' : 'enregistrement';
        $tarifs = TarifDomaine::enVente()
            ->filter(fn ($t) => $type === 'enregistrement' || $t->transfertPossible())
            ->keyBy('extension');
        $nom = NomDomaine::lire($this->texte($request, 'nom', 300), $tarifs->keys()->all());

        return [$type, $nom, $nom ? $tarifs[$nom->extension] : null];
    }

    /**
     * « 3700 0000 » saisi en Haïti devient +50937000000.
     *
     * Hors des cas certains, un numéro sans indicatif est rendu tel quel et
     * refusé : lui ajouter « + » en ferait un numéro valide d'un autre pays,
     * transmis au registre comme contact officiel du titulaire.
     */
    private function telephone(Request $request): string
    {
        $chiffres = preg_replace('/\D+/', '', $this->texte($request, 'telephone', 40));

        $international = str_starts_with(ltrim($this->texte($request, 'telephone', 40), ' ('), '+') || str_starts_with($chiffres, '00');

        return match (true) {
            $international => '+'.preg_replace('/^00/', '', $chiffres),
            strlen($chiffres) === 8 && $request->input('pays') === 'HT' => '+509'.$chiffres,
            strlen($chiffres) === 11 && str_starts_with($chiffres, '509') => '+'.$chiffres,
            strlen($chiffres) === 10 && in_array($request->input('pays'), config('domaines.pays_indicatif_1'), true) => '+1'.$chiffres,
            default => $chiffres,
        };
    }

    private function whatsapp(): string
    {
        return preg_replace('/\D+/', '', (string) config('govibe.whatsapp_verification'));
    }
}
