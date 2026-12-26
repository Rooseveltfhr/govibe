<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Auth\Notifications\ResetPassword;
use Modules\Tagtoa\App\Support\Host;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * L'hôte autonome : le vrai module, démarré par le vrai fournisseur de services,
 * avec la vraie authentification — pas un faux hôte. C'est CE test qui prouve que
 * TAGTOA tient debout sans Biztap.
 */
class HostAuthTest extends TestCase
{
    use RefreshDatabase;

    private const MOT_DE_PASSE = 'Motdepasse2026';

    private function inscrire(array $surcharge = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/register', array_merge([
            'first_name' => 'Marie', 'last_name' => 'Jean', 'email' => 'marie@example.com',
            'contact' => '+50937000000', 'password' => self::MOT_DE_PASSE,
            'password_confirmation' => self::MOT_DE_PASSE, 'term_policy_check' => 'on',
        ], $surcharge));
    }

    /** Un commerçant déjà inscrit, connecté — les tests HTTP de Laravel ne gardent pas les cookies d'une requête à l'autre. */
    private function commercant(): User
    {
        $user = User::create(['name' => 'Marie Jean', 'email' => 'marie@example.com', 'password' => self::MOT_DE_PASSE]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    public function test_the_module_boots_with_its_routes_and_migrations(): void
    {
        $this->assertGreaterThan(300, count(\Route::getRoutes()->getRoutes()));
        $this->assertTrue(Schema::hasTable('tagtoa_payment_pages'), 'Les migrations du module doivent être chargées.');
        $this->get('/')->assertOk();
    }

    public function test_the_login_and_register_pages_are_the_tagtoa_ones(): void
    {
        $this->get('/login')->assertOk()->assertSee('TAGTOA');
        $this->get('/register')->assertOk()->assertSee('first_name', false);
        $this->get('/forgot-password')->assertOk();
        $this->get('/terms-and-conditions')->assertOk();
        $this->get('/privacy-policy')->assertOk();
    }

    public function test_registering_creates_an_admin_account_with_its_own_tenant(): void
    {
        $this->inscrire()->assertRedirect('/tagtoa/home');

        $user = User::firstWhere('email', 'marie@example.com');
        $this->assertNotNull($user);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $user->tenant_id);
        $this->assertTrue($user->hasRole('admin'));
        $this->assertFalse($user->hasRole('super_admin'));
        $this->assertAuthenticatedAs($user);
        // Le module lit le compte par la porte unique — et trouve le bon.
        $this->assertSame($user->tenant_id, Host::accountId());
    }

    public function test_two_accounts_never_share_a_tenant(): void
    {
        $this->inscrire();
        auth()->logout();
        $this->inscrire(['email' => 'paul@example.com']);

        $this->assertCount(2, User::pluck('tenant_id')->unique());
    }

    public function test_nobody_can_grant_themselves_a_role_or_tenant_at_registration(): void
    {
        $this->inscrire(['role' => 'super_admin', 'roles' => ['super_admin'], 'tenant_id' => 'vole', 'is_active' => 0]);

        $user = User::firstWhere('email', 'marie@example.com');
        $this->assertFalse($user->hasRole('super_admin'));
        $this->assertNotSame('vole', $user->tenant_id);
        $this->assertTrue($user->is_active);
    }

    #[DataProvider('mauvaisMotsDePasse')]
    public function test_weak_passwords_are_refused(string $motDePasse): void
    {
        $this->inscrire(['password' => $motDePasse, 'password_confirmation' => $motDePasse])
            ->assertSessionHasErrors('password');
        $this->assertSame(0, User::count());
    }

    public static function mauvaisMotsDePasse(): array
    {
        return ['court' => ['Ab1'], 'sans chiffre' => ['abcdefghijkl'], 'sans lettre' => ['1234567890123']];
    }

    public function test_the_terms_must_be_accepted(): void
    {
        $this->inscrire(['term_policy_check' => null])->assertSessionHasErrors('term_policy_check');
    }

    public function test_an_email_can_only_register_once(): void
    {
        $this->inscrire();
        auth()->logout();
        $this->inscrire()->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
    }

    public function test_login_works_and_wrong_credentials_do_not(): void
    {
        $this->inscrire();
        auth()->logout();

        $this->post('/login', ['email' => 'marie@example.com', 'password' => 'faux'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => 'marie@example.com', 'password' => self::MOT_DE_PASSE])->assertRedirect('/tagtoa/home');
        $this->assertAuthenticated();
    }

    public function test_a_deactivated_account_cannot_log_in_and_looks_like_a_wrong_password(): void
    {
        $this->inscrire();
        auth()->logout();
        User::query()->update(['is_active' => false]);

        $this->post('/login', ['email' => 'marie@example.com', 'password' => self::MOT_DE_PASSE])
            ->assertSessionHasErrors(['email' => 'Identifiants incorrects.']);
        $this->assertGuest();
    }

    public function test_deactivating_an_account_closes_its_open_session(): void
    {
        $user = $this->commercant();
        $this->get('/tagtoa/home')->assertSuccessful(); // avant : il entre

        User::query()->update(['is_active' => false]);
        // Une requête suivante recharge l'utilisateur depuis la base ; on le simule.
        $this->actingAs($user->fresh());

        $this->get('/tagtoa/home')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_login_is_throttled_per_email_and_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'x@example.com', 'password' => 'faux'])->assertSessionHasErrors();
        }
        $this->post('/login', ['email' => 'x@example.com', 'password' => 'faux'])->assertStatus(429);
        // Un AUTRE e-mail, même IP : pas verrouillé (sinon un seul voisin bloque tout le réseau).
        $this->post('/login', ['email' => 'y@example.com', 'password' => 'faux'])->assertSessionHasErrors();
    }

    #[DataProvider('redirectionsDangereuses')]
    public function test_login_never_redirects_outside_this_site(string $cible): void
    {
        $this->inscrire();
        auth()->logout();

        $this->post('/login', ['email' => 'marie@example.com', 'password' => self::MOT_DE_PASSE, 'redirect' => $cible])
            ->assertRedirect('/tagtoa/home');
    }

    public static function redirectionsDangereuses(): array
    {
        return [
            'autre domaine'        => ['https://pirate.example/login'],
            'sans schéma'          => ['//pirate.example'],
            'antislash'            => ['/\\pirate.example'],
            'javascript'           => ['javascript:alert(1)'],
            'autre protocole, même hôte' => ['ftp://localhost/fichier'],
            'même nom, autre port' => ['https://pirate.example@localhost/'],
            'caractère de contrôle' => ["/ok\r\nLocation: https://pirate.example"],
        ];
    }

    public function test_login_follows_a_redirect_that_stays_on_this_site(): void
    {
        $this->inscrire();
        auth()->logout();

        $this->post('/login', ['email' => 'marie@example.com', 'password' => self::MOT_DE_PASSE, 'redirect' => '/tagtoa/pay'])
            ->assertRedirect('/tagtoa/pay');
    }

    public function test_guests_are_sent_to_login_and_back(): void
    {
        $this->get('/tagtoa/home')->assertRedirect();
        $this->assertStringContainsString('/login?redirect=', $this->get('/tagtoa/home')->headers->get('Location'));
    }

    public function test_logout_requires_post_and_ends_the_session(): void
    {
        $this->commercant();
        $this->get('/logout')->assertStatus(405);
        $this->assertAuthenticated();

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_merchant_reaches_the_dashboard_but_not_the_founder_console(): void
    {
        $this->commercant();

        $this->get('/tagtoa/home')->assertSuccessful();
        $this->get('/tagtoa/admin')->assertForbidden();
    }

    public function test_an_account_without_a_tenant_never_enters_the_back_office(): void
    {
        $user = $this->commercant();
        User::query()->update(['tenant_id' => null]);
        $this->actingAs($user->fresh());

        $this->get('/tagtoa/home')->assertForbidden();
    }

    public function test_the_multi_tenant_middleware_itself_refuses_an_account_without_tenant(): void
    {
        $requete = \Illuminate\Http\Request::create('/tagtoa/home');
        $requete->setUserResolver(fn () => new User(['name' => 'x']) /* sans tenant_id : jamais sauvé, donc jamais doté d'un identifiant */);
        $mw = new \App\Http\Middleware\MultiTenant();

        try {
            $mw->handle($requete, fn () => response('passé'));
            $this->fail('Un compte sans tenant_id ne doit pas passer.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_tenant_and_activity_cannot_be_mass_assigned(): void
    {
        $user = User::create(['name' => 'x', 'email' => 'x@example.com', 'password' => self::MOT_DE_PASSE, 'tenant_id' => 'vole', 'is_active' => false]);

        $this->assertNotSame('vole', $user->tenant_id);
        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_login_starts_a_new_session_id(): void
    {
        // Appel direct du contrôleur : le client de test de Laravel n'envoie pas de cookie de
        // session, il serait donc incapable de voir si l'identifiant a changé (fixation de session).
        $this->commercant();
        auth()->logout();

        $session = app('session.store');
        $session->setId($avant = str_repeat('a', 40));
        $session->start();

        $requete = \Illuminate\Http\Request::create('/login', 'POST', ['email' => 'marie@example.com', 'password' => self::MOT_DE_PASSE]);
        $requete->setLaravelSession($session);
        app()->instance('request', $requete);

        app(\App\Http\Controllers\Auth\LoginController::class)->store($requete);

        $this->assertNotSame($avant, $session->getId(), "L'identifiant de session doit changer à la connexion.");
    }

    public function test_the_founder_console_is_reached_only_by_a_super_admin(): void
    {
        $this->commercant()->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->get('/tagtoa/admin')->assertSuccessful();
        $this->assertTrue(Host::isSuperAdmin());
    }

    public function test_the_super_admin_command_creates_the_founder_with_a_hidden_password(): void
    {
        $this->artisan('tagtoa:super-admin', ['email' => 'fondateur@example.com'])
            ->expectsQuestion('Mot de passe (10 caractères minimum, lettres et chiffres)', self::MOT_DE_PASSE)
            ->expectsQuestion('Confirmez le mot de passe', self::MOT_DE_PASSE)
            ->assertSuccessful();

        $this->assertTrue(User::firstWhere('email', 'fondateur@example.com')->hasRole('super_admin'));
    }

    public function test_the_super_admin_command_refuses_a_weak_password(): void
    {
        $this->artisan('tagtoa:super-admin', ['email' => 'fondateur@example.com'])
            ->expectsQuestion('Mot de passe (10 caractères minimum, lettres et chiffres)', 'court')
            ->expectsQuestion('Confirmez le mot de passe', 'court')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_password_reset_does_not_reveal_whether_an_account_exists(): void
    {
        Notification::fake();
        $this->inscrire();
        auth()->logout();

        $existant = $this->post('/forgot-password', ['email' => 'marie@example.com']);
        $inconnu  = $this->post('/forgot-password', ['email' => 'personne@example.com']);

        $this->assertSame(session('success'), $existant->getSession()->get('success'));
        $existant->assertSessionHas('success');
        $inconnu->assertSessionHas('success');
        Notification::assertSentToTimes(User::firstWhere('email', 'marie@example.com'), ResetPassword::class, 1);
        Notification::assertCount(1);
    }

    public function test_a_reset_link_changes_the_password_once(): void
    {
        Notification::fake();
        $this->inscrire();
        auth()->logout();
        $user = User::firstWhere('email', 'marie@example.com');
        $this->post('/forgot-password', ['email' => 'marie@example.com']);

        $jeton = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($n) use (&$jeton) { $jeton = $n->token; return true; });

        $donnees = ['token' => $jeton, 'email' => 'marie@example.com', 'password' => 'NouveauMdp2026', 'password_confirmation' => 'NouveauMdp2026'];
        $this->post('/reset-password', $donnees)->assertRedirect(route('login'));
        $this->post('/login', ['email' => 'marie@example.com', 'password' => 'NouveauMdp2026'])->assertRedirect();

        auth()->logout();
        $this->post('/reset-password', $donnees)->assertSessionHasErrors('email'); // jeton déjà consommé
    }
}
