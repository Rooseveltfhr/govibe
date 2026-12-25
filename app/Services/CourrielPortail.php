<?php

namespace App\Services;

use App\Models\ComptePortail;
use App\Support\Marque;

/**
 * Courriels de compte, dans la marque et la langue de la page qui les demande.
 *
 * Le lien n'est écrit que sous le bouton : le journal des messages garde le
 * texte sans les balises, et un employé n'y trouve donc pas de quoi entrer
 * dans le compte d'un client.
 */
class CourrielPortail
{
    public function __construct(private NotificationService $notifications) {}

    public function verification(ComptePortail $compte): void
    {
        $m = Marque::courante();

        $this->envoyer($compte, $m, $m->mot('Confirmez votre adresse e-mail'), [
            $m->mot('Votre compte :marque est créé. Confirmez cette adresse pour ouvrir votre espace client.'),
            $m->mot('Vous n\'avez pas créé ce compte ? Ignorez ce message : personne n\'y verra vos services sans cette confirmation.'),
        ], [$m->mot('Confirmer mon adresse'), $this->lien($m, 'portail.verification', $compte->jeton_verification)]);
    }

    public function motDePasse(ComptePortail $compte, string $jeton): void
    {
        $m = Marque::courante();

        $this->envoyer($compte, $m, $m->mot('Choisissez un nouveau mot de passe'), [
            $m->mot('Une demande de nouveau mot de passe a été faite pour votre compte :marque. Le lien ci-dessous fonctionne pendant 60 minutes.'),
            $m->mot('Vous n\'avez rien demandé ? Ignorez ce message : votre mot de passe ne change pas.'),
        ], [$m->mot('Choisir un nouveau mot de passe'), $this->lien($m, 'portail.nouveau', ['jeton' => $jeton, 'email' => $compte->email])]);
    }

    /**
     * L'hôte vient de la configuration, jamais de la requête : avec un en-tête
     * Host inventé, un tiers ferait partir chez lui le jeton d'un client. Les
     * adresses VOADIX ont déjà leur domaine fixé dans les routes.
     */
    private function lien(Marque $m, string $route, mixed $parametres): string
    {
        return $m->estVoadix()
            ? $m->lien($route, $parametres)
            : rtrim(config('app.url'), '/').route($route, $parametres, false);
    }

    /**
     * @param  array<int, string>  $lignes
     * @param  array{0: string, 1: string}  $bouton
     */
    private function envoyer(ComptePortail $compte, Marque $m, string $sujet, array $lignes, array $bouton): void
    {
        // Le lien et la langue sont fixés maintenant ; l'envoi part après la
        // réponse. Attendre le serveur de courriel ferait durer la page, et
        // cette durée trahirait qu'un compte existe pour l'adresse saisie.
        //
        // Tant que l'adresse n'est pas prouvée, le nom a pu être saisi par
        // n'importe qui : il ferait partir un texte étranger sous notre marque.
        $nom = $compte->estVerifie() ? $compte->nom : '';
        $html = view('emails.domaine', ['sujet' => $sujet, 'nom' => $nom, 'lignes' => $lignes,
            'marque' => $m, 'bouton' => $bouton])->render();

        defer(fn () => rescue(fn () => $this->notifications->email($compte->email, $nom, $sujet, $html,
            'compte_portail', $compte->id, $m->estVoadix() ? $m->nom() : null)))->always();
    }
}
