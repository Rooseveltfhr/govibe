<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\SafeRedirect;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class RegisterController extends Controller
{
    use SafeRedirect;

    public function show()
    {
        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'first_name'        => ['required', 'string', 'max:80'],
            'last_name'         => ['required', 'string', 'max:80'],
            'email'             => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'contact'           => ['required', 'string', 'max:40'],
            'password'          => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'term_policy_check' => ['accepted'],
        ]);

        $user = User::create([
            'name'     => trim($data['first_name'].' '.$data['last_name']),
            'email'    => $data['email'],
            'phone'    => $data['contact'],
            'password' => $data['password'],
        ]);

        // Tout nouveau compte est propriétaire de son commerce : rôle « admin ».
        // « super_admin » (le fondateur) n'est JAMAIS attribuable ici : seule la
        // commande `tagtoa:super-admin`, en console, le fait.
        $user->assignRole(Role::findOrCreate('admin', 'web'));

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->to($this->safeRedirect($request));
    }
}
