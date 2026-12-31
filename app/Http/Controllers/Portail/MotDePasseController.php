<?php

namespace App\Http\Controllers\Portail;

use App\Http\Controllers\Concerns\TraduitLesMessages;
use App\Http\Controllers\Controller;
use App\Models\ComptePortail;
use App\Services\CourrielPortail;
use App\Services\RattachementServicesClient;
use App\Support\Marque;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** « Mot de passe oublié » de l'espace client. */
class MotDePasseController extends Controller
{
    use TraduitLesMessages;

    public function demande()
    {
        return view(Marque::courante()->vue('portail.auth.oubli'));
    }

    public function envoyer(Request $request, CourrielPortail $courriels)
    {
        $valide = $request->validate(['email' => 'required|string|email|max:190'], $this->traduire([]));

        Password::broker('comptes_portail')->sendResetLink(
            ['email' => $valide['email'], 'actif' => true],
            fn (ComptePortail $compte, string $jeton) => $courriels->motDePasse($compte, $jeton),
        );

        // Même réponse dans tous les cas : elle ne dit pas si un compte existe.
        return back()->with('succes', $this->mot('Si un compte existe pour cette adresse, un lien vient de partir. Vérifiez aussi vos courriers indésirables.'));
    }

    public function formulaire(Request $request, string $jeton)
    {
        return view(Marque::courante()->vue('portail.auth.nouveau'), [
            'jeton' => $jeton,
            'email' => is_string($request->query('email')) ? $request->query('email') : '',
        ]);
    }

    public function changer(Request $request, RattachementServicesClient $rattachement)
    {
        $valide = $request->validate([
            'jeton' => 'required|string|max:255',
            'email' => 'required|string|email|max:190',
            'password' => $this->regleMotDePasse(),
        ], $this->traduire($this->messagesMotDePasse()));

        $statut = Password::broker('comptes_portail')->reset([
            'email' => $valide['email'],
            'password' => $valide['password'],
            'token' => $valide['jeton'],
            'actif' => true,
        ], function (ComptePortail $compte, string $motDePasse) use ($rattachement) {
            // Le lien est arrivé à cette adresse : elle est donc prouvée. Les
            // sessions ouvertes avec l'ancien mot de passe se ferment, le
            // garde de l'espace client comparant leur empreinte.
            $compte->forceFill([
                'password' => $motDePasse,
                'remember_token' => Str::random(60),
                'email_verifie_le' => $compte->email_verifie_le ?? now(),
                'jeton_verification' => null,
            ])->save();

            $rattachement->rattacher($compte);
        });

        if ($statut !== Password::PASSWORD_RESET) {
            return redirect()->to(Marque::courante()->lien('portail.oubli'))
                ->withErrors(['email' => $this->mot('Ce lien n\'est plus valable. Demandez-en un nouveau.')]);
        }

        auth('client')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to(Marque::courante()->lien('portail.connexion'))
            ->with('succes', $this->mot('Mot de passe changé. Connectez-vous.'));
    }
}
