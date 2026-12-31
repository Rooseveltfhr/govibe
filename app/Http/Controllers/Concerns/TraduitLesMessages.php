<?php

namespace App\Http\Controllers\Concerns;

use App\Support\Marque;
use Illuminate\Validation\Rules\Password;

/** Les réponses d'un contrôleur commun, dans la langue du site qui l'appelle. */
trait TraduitLesMessages
{
    /** @param array<string, string|int> $valeurs */
    private function mot(string $francais, array $valeurs = []): string
    {
        return Marque::courante()->mot($francais, $valeurs);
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
                'integer' => 'Cette valeur n\'est pas valide.',
                'min' => 'Cette valeur n\'est pas valide.',
                'not_regex' => 'Cette valeur n\'est pas valide.',
                'string' => 'Cette valeur n\'est pas valide.',
                'file' => 'Le fichier n\'a pas pu être lu. Envoyez-le de nouveau.',
                'uploaded' => 'Le fichier n\'a pas pu être lu. Envoyez-le de nouveau.',
            ];
        }

        return array_map(fn ($m) => $marque->mot($m), $messages);
    }

    /** @return array<int, mixed> */
    private function regleMotDePasse(): array
    {
        return ['required', 'string', 'confirmed', 'max:255', Password::min(8)->letters()->numbers()];
    }

    /** @return array<string, string> */
    private function messagesMotDePasse(): array
    {
        $regle = 'Choisissez au moins 8 caractères, avec une lettre et un chiffre.';

        return [
            'password.confirmed' => 'Les deux mots de passe ne sont pas identiques.',
            'password.min' => $regle,
            'password.letters' => $regle,
            'password.numbers' => $regle,
        ];
    }
}
