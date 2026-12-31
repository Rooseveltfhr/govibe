<?php

namespace App\Http\Controllers\Portail;

use App\Http\Controllers\Concerns\TraduitLesMessages;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ComptePortail;
use App\Models\ConnexionPortail;
use App\Services\CourrielPortail;
use App\Services\RattachementServicesClient;
use App\Support\Marque;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    use TraduitLesMessages;

    /** Clé de session : le lien de vérification suivi avant la connexion. */
    private const JETON = 'portail.jeton_verification';

    public function __construct(
        private RattachementServicesClient $rattachement,
        private CourrielPortail $courriels,
    ) {}

    // ── Connexion ────────────────────────────────────────

    public function formulaireConnexion()
    {
        return view(Marque::courante()->vue('portail.auth.connexion'));
    }

    public function connexion(Request $request)
    {
        $valide = $request->validate([
            'email' => 'required|string|email|max:190',
            'password' => 'required|string',
        ], $this->traduire([]));

        $cle = $this->cleLimitation($request, $valide['email']);
        $max = (int) config('govibe.portail.tentatives_connexion', 5);

        // Sans limitation, un mot de passe court tombe en quelques heures.
        if (RateLimiter::tooManyAttempts($cle, $max)) {
            $this->journaliser($request, $valide['email'], false, 'trop_essais');

            throw ValidationException::withMessages([
                'email' => $this->mot('Trop de tentatives. Réessayez dans :minutes minute(s).',
                    ['minutes' => (int) ceil(RateLimiter::availableIn($cle) / 60)]),
            ]);
        }

        $compte = ComptePortail::where('email', $valide['email'])->first();

        if (! $compte || ! Hash::check($valide['password'], $compte->password)) {
            RateLimiter::hit($cle, 60);
            $this->journaliser($request, $valide['email'], false, $compte ? 'mot_de_passe' : 'inconnu');

            // Même message dans les deux cas : distinguer « compte inconnu » de
            // « mot de passe faux » révélerait quels emails ont un compte.
            throw ValidationException::withMessages([
                'email' => $this->mot('Identifiants incorrects.'),
            ]);
        }

        if (! $compte->actif) {
            $this->journaliser($request, $valide['email'], false, 'desactive', $compte);

            throw ValidationException::withMessages([
                'email' => $this->mot('Ce compte est désactivé. Contactez :marque.'),
            ]);
        }

        RateLimiter::clear($cle);

        // Arrivé par le lien de vérification : le courriel et le mot de passe
        // sont maintenant prouvés tous les deux.
        $jeton = $request->session()->pull(self::JETON);
        $this->ouvrirSession($request, $compte, $request->boolean('memoire'));

        $compte->forceFill([
            'dernier_login_le' => now(),
            'dernier_login_ip' => $request->ip(),
        ])->save();

        $this->journaliser($request, $compte->email, true, null, $compte);

        if ($jeton && $compte->jeton_verification && hash_equals($compte->jeton_verification, $jeton)) {
            return $this->confirmer($compte);
        }

        // Ce qui a été commandé sans se connecter depuis la dernière visite.
        if ($compte->estVerifie()) {
            // Un échec ici ne doit pas fermer la porte à quelqu'un dont le mot
            // de passe est juste.
            rescue(fn () => $this->rattachement->rattacher($compte));
        }

        return redirect()->intended(Marque::courante()->lien('portail.tableau-bord'));
    }

    public function deconnexion(Request $request)
    {
        auth('client')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to(Marque::courante()->lien('portail.connexion'));
    }

    // ── Création de compte ───────────────────────────────

    public function formulaireInscription()
    {
        return view(Marque::courante()->vue('portail.auth.inscription'));
    }

    public function inscription(Request $request)
    {
        $valide = $request->validate([
            'nom' => 'required|string|max:150',
            'entreprise' => 'nullable|string|max:200',
            'email' => 'required|string|email|max:190|unique:comptes_portail,email',
            'telephone' => 'nullable|string|max:40',
            'password' => $this->regleMotDePasse(),
        ], $this->traduire($this->messagesMotDePasse() + [
            'email.unique' => 'Un compte existe déjà pour cette adresse. Connectez-vous.',
        ]));

        $compte = DB::transaction(function () use ($valide) {
            // Un client CRM existant est réutilisé : le portail ne doit pas
            // créer un doublon de quelqu'un que l'équipe suit déjà.
            $client = Client::where('email', $valide['email'])->first();

            if (! $client) {
                $client = Client::create([
                    'reference_number' => 'CL-'.now()->format('Ymd').'-'.strtoupper(Str::random(4)),
                    'name' => ($valide['entreprise'] ?? null) ?: $valide['nom'],
                    // Valeurs imposées par la colonne : renseigner une raison
                    // sociale fait une société, sinon un particulier.
                    'type' => filled($valide['entreprise'] ?? null) ? 'company' : 'individual',
                    'email' => $valide['email'],
                    'phone' => $valide['telephone'] ?? null,
                ]);
            }

            return ComptePortail::create([
                'client_id' => $client->id,
                'nom' => $valide['nom'],
                'email' => $valide['email'],
                'telephone' => $valide['telephone'] ?? null,
                'password' => $valide['password'],
                'jeton_verification' => ComptePortail::genererJeton(),
                'actif' => true,
            ]);
        });

        $this->ouvrirSession($request, $compte);
        $this->courriels->verification($compte);

        return redirect()->to(Marque::courante()->lien('portail.verification.attente'));
    }

    // ── Vérification de l'adresse ────────────────────────

    public function attenteVerification()
    {
        $compte = auth('client')->user();

        if (! $compte) {
            return redirect()->to(Marque::courante()->lien('portail.connexion'));
        }

        if ($compte->peutVoirSesDonnees()) {
            return redirect()->to(Marque::courante()->lien('portail.tableau-bord'));
        }

        return view(Marque::courante()->vue('portail.auth.verification'), compact('compte'));
    }

    public function renvoyerVerification()
    {
        $compte = auth('client')->user();

        if (! $compte) {
            return redirect()->to(Marque::courante()->lien('portail.connexion'));
        }

        if (! $compte->estVerifie()) {
            $compte->forceFill(['jeton_verification' => $compte->jeton_verification ?? ComptePortail::genererJeton()])->save();
            $this->courriels->verification($compte);
        }

        return redirect()->to(Marque::courante()->lien('portail.verification.attente'))
            ->with('succes', $this->mot('Message renvoyé. Vérifiez aussi vos courriers indésirables.'));
    }

    /**
     * Le lien reçu par courriel.
     *
     * Il ne suffit pas à lui seul : quelqu'un a pu s'inscrire avec l'adresse
     * d'un tiers, et le clic de ce tiers ouvrirait alors ses factures au
     * premier, qui connaît le mot de passe. Il faut donc être connecté, ou se
     * connecter. Le vrai propriétaire qui ignore ce mot de passe le remplace.
     */
    public function verifier(Request $request, string $jeton)
    {
        $compte = ComptePortail::where('jeton_verification', $jeton)->first();
        $connecte = auth('client')->user();

        if (! $compte) {
            return $connecte
                ? redirect()->to(Marque::courante()->lien('portail.tableau-bord'))
                : redirect()->to(Marque::courante()->lien('portail.connexion'))
                    ->withErrors(['email' => $this->mot('Ce lien de vérification est invalide ou déjà utilisé.')]);
        }

        if ($connecte?->is($compte)) {
            return $this->confirmer($connecte);
        }

        if ($connecte) {
            auth('client')->logout();
            $request->session()->invalidate();
        }

        $request->session()->put(self::JETON, $jeton);

        return redirect()->to(Marque::courante()->lien('portail.connexion'))
            ->with('succes', $this->mot('Connectez-vous pour confirmer votre adresse. Si vous ne connaissez pas le mot de passe, choisissez-en un nouveau.'));
    }

    private function confirmer(ComptePortail $compte)
    {
        $compte->forceFill([
            'email_verifie_le' => now(),
            'jeton_verification' => null,
        ])->save();

        // L'historique n'est rattaché qu'ici : avant la vérification, rien ne
        // prouve que la personne possède réellement cette adresse.
        $rattaches = $this->rattachement->rattacher($compte);

        return redirect()->to(Marque::courante()->lien('portail.tableau-bord'))->with(
            'succes',
            $rattaches > 0
                ? $this->mot('Adresse vérifiée. :n élément(s) de votre historique ont été rattachés à votre compte.', ['n' => $rattaches])
                : $this->mot('Adresse vérifiée. Bienvenue sur votre espace :marque.')
        );
    }

    private function ouvrirSession(Request $request, ComptePortail $compte, bool $memoire = false): void
    {
        auth('client')->login($compte, $memoire);
        // Contre la fixation de session : l'identifiant change à la connexion.
        $request->session()->regenerate();
    }

    // ── Journal ──────────────────────────────────────────

    private function cleLimitation(Request $request, string $email): string
    {
        return 'portail:'.Str::lower($email).'|'.$request->ip();
    }

    private function journaliser(
        Request $request,
        string $email,
        bool $reussie,
        ?string $motif = null,
        ?ComptePortail $compte = null
    ): void {
        ConnexionPortail::create([
            'compte_portail_id' => $compte?->id,
            'email' => $email,
            'reussie' => $reussie,
            'motif' => $motif,
            'ip' => $request->ip(),
            'agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);
    }
}
