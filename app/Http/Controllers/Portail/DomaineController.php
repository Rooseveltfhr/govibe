<?php

namespace App\Http\Controllers\Portail;

use App\Domaines\Registraires\RegistraireException;
use App\Http\Controllers\Concerns\PaieUneCommandeDomaine;
use App\Http\Controllers\Controller;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Models\TarifDomaine;
use App\Services\Domaines\CommandesDomaine;
use App\Services\TarifPasserelle;
use App\Support\Marque;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/** Le client gère ses domaines : DNS, serveurs, renouvellement, départ. */
class DomaineController extends Controller
{
    use PaieUneCommandeDomaine;

    public const TYPES_DNS = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    private const HOTE = '(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]';

    public function __construct(private CommandesDomaine $commandes, private TarifPasserelle $tarifs) {}

    public function index()
    {
        $clientId = auth('client')->user()->client_id;

        return view(Marque::courante()->vue('portail.domaines.index'), [
            'domaines' => Domaine::where('client_id', $clientId)->orderBy('expire_le')->paginate(25),
            'commandes' => CommandeDomaine::where('client_id', $clientId)
                ->whereNotIn('statut', ['livree', 'annulee'])->latest()->limit(50)->get(),
        ]);
    }

    public function show(Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);
        $dns = [];
        $panne = null;

        if ($domaine->pilotable()) {
            try {
                $dns = $domaine->registraire->api()->enregistrementsDns($domaine->nom);
            } catch (RegistraireException $e) {
                Log::warning('Lecture DNS impossible', ['domaine' => $domaine->nom, 'motif' => $e->getMessage()]);
                $panne = $this->mot('Les réglages DNS sont momentanément illisibles. Votre site n\'est pas affecté.');
            }
        }

        return view(Marque::courante()->vue('portail.domaines.show'), [
            'domaine' => $domaine,
            'dns' => $dns,
            'panne' => $panne,
            'types' => self::TYPES_DNS,
            'tarif' => $this->tarif($domaine),
        ]);
    }

    public function ajouterDns(Request $request, Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);
        $type = $request->input('type');

        $valide = $request->validate([
            'type' => ['required', Rule::in(self::TYPES_DNS)],
            'hote' => ['required', 'string', 'max:200', 'regex:/^(@|\*|(\*\.)?[a-z0-9_]([a-z0-9_-]{0,62})(\.[a-z0-9_]([a-z0-9_-]{0,62}))*)$/iD'],
            'valeur' => array_merge(['required', 'string', 'max:2000'], match ($type) {
                'A' => ['ipv4'],
                'AAAA' => ['ipv6'],
                'CNAME', 'MX' => ['regex:/^'.self::HOTE.'\.?$/iD'],
                default => ['not_regex:/[\x00-\x1F\x7F]/'],
            }),
            'ttl' => 'required|integer|min:300|max:86400',
            'priorite' => [Rule::requiredIf($type === 'MX'), 'nullable', 'integer', 'min:0', 'max:65535'],
        ], $this->traduire([
            'hote.regex' => 'Utilisez @ pour le domaine lui-même, ou un sous-domaine comme « www ».',
            'valeur.ipv4' => 'Un enregistrement A attend une adresse IPv4, par exemple 203.0.113.10.',
            'valeur.ipv6' => 'Un enregistrement AAAA attend une adresse IPv6.',
            'valeur.regex' => 'Indiquez un nom d\'hôte complet, par exemple mail.exemple.com.',
        ]));

        if ($type === 'CNAME' && $valide['hote'] === '@') {
            return back()->withInput()->withErrors(['hote' => $this->mot('Un CNAME ne peut pas porter sur le domaine lui-même. Utilisez un enregistrement A.')]);
        }

        $donnees = [
            'type' => $valide['type'],
            'hote' => strtolower($valide['hote']),
            'valeur' => $valide['valeur'],
            'ttl' => (int) $valide['ttl'],
            'priorite' => $type === 'MX' ? (int) $valide['priorite'] : null,
        ];

        return $this->agir($domaine, 'dns_ajoute', fn ($api) => $api->ajouterDns($domaine->nom, $donnees),
            $this->mot('Enregistrement ajouté. Il est visible partout en quelques minutes à quelques heures.'), $donnees);
    }

    public function supprimerDns(Domaine $domaine, int $id)
    {
        $this->verifierTitulaire($domaine);

        return $this->agir($domaine, 'dns_supprime', fn ($api) => $api->supprimerDns($domaine->nom, $id),
            $this->mot('Enregistrement supprimé.'), ['id' => $id]);
    }

    public function serveurs(Request $request, Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);

        $serveurs = collect(preg_split('/[\s,]+/', strtolower($this->texte($request, 'serveurs', 4000))))
            ->map(fn ($s) => rtrim($s, '.'))->filter()->unique()->values()->all();

        validator(['serveurs' => $serveurs], [
            'serveurs' => 'array|min:2|max:13',
            'serveurs.*' => ['regex:/^'.self::HOTE.'$/D'],
        ], $this->traduire([
            'serveurs.min' => 'Il faut au moins deux serveurs de noms.',
            'serveurs.max' => 'Treize serveurs de noms au maximum.',
            'serveurs.*.regex' => 'Un des serveurs de noms n\'est pas valide.',
        ]))->validate();

        return $this->agir($domaine, 'serveurs_changes', function ($api) use ($domaine, $serveurs) {
            $api->definirServeurs($domaine->nom, $serveurs);
            $domaine->update(['serveurs' => $serveurs]);
        }, $this->mot('Serveurs de noms modifiés.'), ['avant' => $domaine->serveurs, 'apres' => $serveurs]);
    }

    /**
     * Libère le domaine et donne son code de départ.
     *
     * Ce code suffit à emporter le domaine ailleurs : une session laissée
     * ouverte ne doit pas l'obtenir, d'où le mot de passe redemandé.
     */
    public function partir(Request $request, Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);
        $compte = auth('client')->user();
        $cle = 'domaine-depart:'.$compte->id;

        if (RateLimiter::tooManyAttempts($cle, 5)) {
            return back()->withErrors(['mot_de_passe' => $this->mot('Trop de tentatives. Réessayez dans quinze minutes.')]);
        }

        if (! is_string($request->input('mot_de_passe')) || ! Hash::check($request->input('mot_de_passe'), $compte->password)) {
            RateLimiter::hit($cle, 900);

            return back()->withErrors(['mot_de_passe' => $this->mot('Mot de passe incorrect.')]);
        }

        RateLimiter::clear($cle);
        $code = null;

        $reponse = $this->agir($domaine, 'code_depart_donne', function ($api) use ($domaine, &$code) {
            $etaitVerrouille = $domaine->verrouille;
            $api->deverrouiller($domaine->nom);
            $domaine->update(['verrouille' => false]);

            try {
                $code = $api->codeTransfert($domaine->nom);
            } catch (\Throwable $e) {
                // Sans code, le client ne part pas : son domaine ne doit pas
                // rester ouvert à un transfert. L'état local ne revient à
                // « verrouillé » que si le registraire a bien refermé.
                if ($etaitVerrouille) {
                    rescue(function () use ($api, $domaine) {
                        $api->verrouiller($domaine->nom);
                        $domaine->update(['verrouille' => true]);
                    });
                }

                throw $e;
            }
        }, $this->mot('Domaine déverrouillé. Donnez le code ci-dessous à votre nouveau registraire.'));

        return $code ? $reponse->with('code_depart', $code) : $reponse;
    }

    public function verrouiller(Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);

        return $this->agir($domaine, 'verrouille', function ($api) use ($domaine) {
            $api->verrouiller($domaine->nom);
            $domaine->update(['verrouille' => true]);
        }, $this->mot('Domaine verrouillé : personne ne peut le transférer.'));
    }

    public function formulaireRenouvellement(Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);

        if ($obstacle = $this->obstacleRenouvellement($domaine)) {
            return redirect()->to(Marque::courante()->lien('portail.domaines.show', $domaine))->withErrors(['renouvellement' => $obstacle]);
        }

        $tarif = $this->tarif($domaine);
        $montants = $tarif->montants('renouvellement');

        return view(Marque::courante()->vue('portail.domaines.renouveler'), [
            'domaine' => $domaine,
            'tarif' => $tarif,
            'montants' => $montants,
            'moyens' => $this->tarifs->passerellesPour($montants['ttc'], $tarif->devise),
        ]);
    }

    public function renouveler(Request $request, Domaine $domaine)
    {
        $this->verifierTitulaire($domaine);

        if ($obstacle = $this->obstacleRenouvellement($domaine)) {
            return redirect()->to(Marque::courante()->lien('portail.domaines.show', $domaine))->withErrors(['renouvellement' => $obstacle]);
        }

        $tarif = $this->tarif($domaine);
        $request->validate(
            $this->reglesPaiement($this->tarifs, $tarif->montants('renouvellement')['ttc'], $tarif->devise),
            $this->traduire($this->messagesPaiement()),
        );

        $compte = auth('client')->user();

        try {
            $this->commandes->remplacerRenouvellementAbandonne($domaine);
        } catch (\DomainException $e) {
            return redirect()->to(Marque::courante()->lien('portail.domaines.show', $domaine))->withErrors(['renouvellement' => $this->mot($e->getMessage())]);
        }

        return $this->passerEtPayer($request, $this->commandes, fn ($passerelle) => [
            'type' => 'renouvellement',
            'nom' => $domaine->nom,
            'tarif' => $tarif,
            'passerelle' => $passerelle,
            'acheteur' => [
                'nom_complet' => $compte->nom,
                'email' => $compte->email,
                'whatsapp' => $compte->telephone ?: (string) $compte->client->phone,
            ],
            'domaine' => $domaine,
            'clientId' => $compte->client_id,
        ], 'portail.domaines.index', $this->mot('Commande enregistrée. Le renouvellement part dès que le paiement est confirmé.'));
    }

    // ── Interne ──────────────────────────────────────────

    /** 404 et non 403 : confirmer qu'un domaine existe chez nous renseigne déjà un tiers. */
    private function verifierTitulaire(Domaine $domaine): void
    {
        abort_unless($domaine->client_id === auth('client')->user()->client_id, 404);
    }

    private function tarif(Domaine $domaine): ?TarifDomaine
    {
        // Même retirée de la vente, une extension continue de se renouveler.
        return TarifDomaine::with('registraire')->where('extension', $domaine->extension)
            ->where('registraire_id', $domaine->registraire_id)->whereNotNull('prix_renouvellement')->first();
    }

    private function obstacleRenouvellement(Domaine $domaine): ?string
    {
        return match (true) {
            ! $domaine->renouvelable() || ! $this->tarif($domaine) => $this->mot('Ce domaine ne se renouvelle pas en ligne. Contactez-nous.'),
            // Après l'échéance, le prix et la possibilité même dépendent du
            // registre : encaisser d'abord serait promettre ce qu'on ignore.
            $domaine->estExpire() => $this->mot('Ce domaine a expiré. Contactez-nous vite : il est peut-être encore récupérable.'),
            $domaine->joursRestants() > 9 * 365 => $this->mot('Ce domaine est déjà réservé pour le maximum autorisé.'),
            $domaine->commandes()->where('type', 'renouvellement')->reservantes()->exists() => $this->mot('Un renouvellement est déjà en cours pour ce domaine.'),
            default => null,
        };
    }

    private function agir(Domaine $domaine, string $evenement, callable $action, string $succes, array $donnees = []): RedirectResponse
    {
        $retour = redirect()->to(Marque::courante()->lien('portail.domaines.show', $domaine));

        if (! $domaine->pilotable()) {
            return $retour->withErrors(['action' => $this->mot('Ce domaine ne se gère pas en ligne. Contactez-nous.')]);
        }

        try {
            $action($domaine->registraire->api());
        } catch (RegistraireException $e) {
            Log::warning('Action domaine refusée', ['domaine' => $domaine->nom, 'action' => $evenement, 'motif' => $e->getMessage()]);

            return $retour->withInput(request()->except('mot_de_passe'))->withErrors(['action' => $e->nature === RegistraireException::REFUS
                ? $this->mot('Le registraire a refusé cette modification. Vérifiez les valeurs, ou contactez-nous.')
                : $this->mot('Le registraire ne répond pas. Réessayez dans quelques minutes.')]);
        }

        EvenementDomaine::noter($evenement, 'client', $domaine, donnees: $donnees);

        return $retour->with('succes', $succes);
    }
}
