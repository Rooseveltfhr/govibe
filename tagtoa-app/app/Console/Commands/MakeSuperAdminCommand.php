<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

/**
 * Crée (ou promeut) le fondateur de la plateforme — le SEUL moyen d'obtenir « super_admin ».
 *
 * Le mot de passe est demandé de façon cachée : jamais en argument, jamais dans
 * l'historique du terminal ni dans la liste des processus.
 */
class MakeSuperAdminCommand extends Command
{
    protected $signature = 'tagtoa:super-admin {email : Adresse e-mail du fondateur} {--name= : Nom affiché}';

    protected $description = 'Crée ou promeut le super-administrateur de la plateforme (mot de passe saisi de façon cachée).';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (Validator::make(['e' => $email], ['e' => 'required|email'])->fails()) {
            $this->error('Adresse e-mail invalide.');

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            $password = (string) $this->secret('Mot de passe (10 caractères minimum, lettres et chiffres)');
            $confirm = (string) $this->secret('Confirmez le mot de passe');

            $erreurs = Validator::make(
                ['password' => $password, 'password_confirmation' => $confirm],
                ['password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()]]
            )->errors();
            if ($erreurs->isNotEmpty()) {
                $this->error($erreurs->first());

                return self::FAILURE;
            }

            $user = User::create([
                'name'     => $this->option('name') ?: 'Fondateur',
                'email'    => $email,
                'password' => $password,
            ]);
            $this->info("Compte créé : {$email}");
        }

        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->info("« super_admin » attribué à {$email}.");

        return self::SUCCESS;
    }
}
