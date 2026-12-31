<?php

namespace App\Http\Middleware;

use App\Models\ComptePortail;
use App\Support\Marque;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthentifieClient
{
    /** Clé de session : quel mot de passe a ouvert cette session. */
    public const EMPREINTE = 'portail.empreinte';

    /**
     * Porte d'entrée du portail : un compte connecté, actif, dont l'adresse
     * est vérifiée.
     *
     * La vérification n'est pas un confort : sans elle, s'inscrire avec
     * l'adresse d'un tiers suffirait à voir ses factures et ses commandes.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $marque = Marque::courante();
        $compte = auth('client')->user();

        if (! $compte) {
            // guest() retient la page demandée : le lien d'un courriel mène
            // à son domaine après la connexion, pas au tableau de bord.
            return redirect()->guest($marque->lien('portail.connexion'));
        }

        if (! $compte->actif) {
            return $this->fermer($request, $marque->mot('Ce compte est désactivé. Contactez :marque.'));
        }

        // Une session ouverte avec un mot de passe remplacé depuis ne vaut
        // plus rien. Sans cela, quelqu'un inscrit avec l'adresse d'un tiers
        // garderait son accès après que ce tiers a repris le compte.
        // Une session sans empreinte est refusée aussi : rien ne dit quel mot
        // de passe l'a ouverte.
        $ouverte = $request->session()->has(auth('client')->getName());

        if ($ouverte && ! hash_equals(self::empreinte($compte), (string) $request->session()->get(self::EMPREINTE))) {
            return $this->fermer($request, $marque->mot('Votre mot de passe a changé. Connectez-vous de nouveau.'));
        }

        if (! $compte->peutVoirSesDonnees()) {
            return redirect()->to($marque->lien('portail.verification.attente'));
        }

        return $next($request);
    }

    public static function empreinte(ComptePortail $compte): string
    {
        return hash_hmac('sha256', $compte->password, config('app.key'));
    }

    private function fermer(Request $request, string $motif): Response
    {
        auth('client')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to(Marque::courante()->lien('portail.connexion'))
            ->withErrors(['email' => $motif]);
    }
}
