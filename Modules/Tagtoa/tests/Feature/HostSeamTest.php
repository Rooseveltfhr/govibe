<?php

namespace Modules\Tagtoa\Tests\Feature;

/*
|--------------------------------------------------------------------------
| TAGTOA S-0 — TOUT ce que TAGTOA emprunte à son hôte passe par Support\Host
|--------------------------------------------------------------------------
| Pour séparer TAGTOA de Biztap, il faut savoir EXACTEMENT où il en dépend. Ces tests (1) figent le comportement actuel de la porte
| (compte, utilisateur, super-admin, cartes de visite) et (2) interdisent toute nouvelle référence directe à l'hôte ailleurs.
*/

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Tagtoa\App\Models\Host\HostVcard;
use Modules\Tagtoa\App\Support\Host;
use Modules\Tagtoa\App\Support\Tenant;
use Modules\Tagtoa\Tests\Support\HostCoupling;
use Modules\Tagtoa\Tests\TestCase;

class HostSeamTest extends TestCase
{
    use RefreshDatabase;

    /* ---------- (1) comportement de la porte ---------- */

    public function test_the_account_is_the_authenticated_users_tenant_and_null_when_nobody_is_logged_in(): void
    {
        $this->assertNull(Host::accountId());

        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-42']));
        $this->assertSame('t-42', Host::accountId());
        $this->assertSame(Host::accountId(), Tenant::account(), 'Tenant::account() n\'est plus que la porte.');
    }

    public function test_the_user_is_the_authenticated_user(): void
    {
        $this->assertNull(Host::user());

        $u = new GenericUser(['id' => 7, 'tenant_id' => 't-1', 'name' => 'Rose']);
        $this->be($u);
        $this->assertSame(7, Host::user()->id);
        $this->assertSame(Host::user(), Tenant::user());
    }

    public function test_super_admin_requires_the_role_and_is_false_on_any_doubt(): void
    {
        $this->assertFalse(Host::isSuperAdmin(), 'Personne de connecté : jamais super-admin.');

        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-1']));
        $this->assertFalse(Host::isSuperAdmin(), 'Un utilisateur sans méthode hasRole n\'est pas super-admin.');

        $fondateur = new class { public function hasRole($r) { return $r === 'super_admin'; } };
        $marchand  = new class { public function hasRole($r) { return false; } };
        $casse     = new class { public function hasRole($r) { throw new \RuntimeException('rôles indisponibles'); } };

        $this->assertTrue(Host::isSuperAdmin($fondateur));
        $this->assertFalse(Host::isSuperAdmin($marchand));
        $this->assertFalse(Host::isSuperAdmin($casse), 'Rôles indisponibles : comportement sûr, pas de lien vers le panneau.');
    }

    public function test_the_vcard_class_falls_back_to_the_read_only_module_model_when_the_host_has_none(): void
    {
        $this->assertFalse(class_exists(\App\Models\Vcard::class), 'Hors Biztap, la classe de l\'hôte n\'existe pas.');
        $this->assertSame(HostVcard::class, Host::vcardClass());
    }

    public function test_the_vcard_fallback_is_read_only(): void
    {
        $this->createVcardsTable();
        $carte = new HostVcard();
        $this->assertFalse($carte->forceFill(['name' => 'X', 'tenant_id' => 't-1'])->save(), 'TAGTOA ne crée jamais une carte de l\'hôte.');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('vcards')->count());
    }

    public function test_vcards_are_empty_without_the_table_and_scoped_to_the_current_business_with_it(): void
    {
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-1']));
        $this->assertCount(0, Host::vcards(), 'Table absente : liste vide, jamais d\'exception.');

        $this->createVcardsTable();
        \Illuminate\Support\Facades\DB::table('vcards')->insert([
            ['name' => 'Zeta', 'tenant_id' => 't-1'], ['name' => 'Alpha', 'tenant_id' => 't-1'], ['name' => 'Autre', 'tenant_id' => 't-2'],
        ]);
        Tenant::flush();

        $noms = Host::vcards()->pluck('name')->all();
        $this->assertSame(['Alpha', 'Zeta'], $noms, 'Triées par nom, et JAMAIS celles d\'un autre commerce.');
        $this->assertSame(['id', 'name'], array_keys(Host::vcards()->first()->getAttributes()));
    }

    public function test_every_vcard_relation_goes_through_the_door(): void
    {
        foreach ([\Modules\Tagtoa\App\Models\Menu\Menu::class, \Modules\Tagtoa\App\Models\Pay\PaymentPage::class, \Modules\Tagtoa\App\Models\Site\Site::class,
            \Modules\Tagtoa\App\Models\Loyalty\Program::class, \Modules\Tagtoa\App\Models\Store\Store::class, \Modules\Tagtoa\App\Models\Links\LinkPage::class,
            \Modules\Tagtoa\App\Models\Booking\BookingPage::class, \Modules\Tagtoa\App\Models\Pos\Terminal::class] as $modele) {
            $relation = (new $modele())->vcard();
            $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\BelongsTo::class, $relation, $modele);
            $this->assertInstanceOf(Host::vcardClass(), $relation->getRelated(), $modele);
        }
    }

    /* ---------- (2) le garde : plus aucune NOUVELLE référence à l'hôte ---------- */

    private function racine(): string
    {
        return realpath(__DIR__.'/../..');
    }

    public function test_the_strict_host_references_exist_only_inside_the_door(): void
    {
        $trouve = HostCoupling::scan($this->racine());

        foreach (HostCoupling::STRICT as $cle) {
            $this->assertSame([], $trouve[$cle] ?? [], "« $cle » : référence directe à l'hôte hors de Support\\Host — passer par la porte.");
        }
    }

    public function test_the_known_coupling_to_the_host_can_shrink_but_never_grow(): void
    {
        $connu = json_decode((string) file_get_contents(__DIR__.'/../fixtures/host-coupling.json'), true);
        $actuel = HostCoupling::scan($this->racine());

        $diff = [];
        foreach (array_unique(array_merge(array_keys($connu), array_keys($actuel))) as $cle) {
            foreach (array_unique(array_merge(array_keys($connu[$cle] ?? []), array_keys($actuel[$cle] ?? []))) as $fichier) {
                $avant = $connu[$cle][$fichier] ?? 0;
                $apres = $actuel[$cle][$fichier] ?? 0;
                if ($apres > $avant) {
                    $diff[] = "NOUVELLE dépendance « $cle » dans $fichier ($avant → $apres) : passer par Support\\Host.";
                } elseif ($apres < $avant) {
                    $diff[] = "Dépendance « $cle » réduite dans $fichier ($avant → $apres) : bravo — mettre à jour tests/fixtures/host-coupling.json.";
                }
            }
        }

        $this->assertSame([], $diff, "Le couplage à l'hôte a changé :\n".implode("\n", $diff));
    }

    public function test_the_scanner_catches_every_form_of_direct_reference(): void
    {
        $dir = sys_get_temp_dir().'/tagtoa-host-'.bin2hex(random_bytes(4));
        mkdir($dir.'/app', 0777, true);
        mkdir($dir.'/resources/views', 0777, true);
        mkdir($dir.'/routes', 0777, true);
        file_put_contents($dir.'/app/A.php', "<?php\nuse App\\Models\\Vcard as V;\n\$x = \\App\\Models\\Vcard::class; \$y = 'App\\\\Models\\\\Vcard'; getLogInUser(); \$u->hasRole(\"admin\"); \$u->hasRole('super_admin');\n");
        file_put_contents($dir.'/resources/views/b.blade.php', "@role('admin') x @endrole {{ route('login') }} {{ route(\"logout\") }} @include('layouts.menu')");
        file_put_contents($dir.'/routes/web.php', "<?php Route::middleware(['auth', 'valid.user', 'role:super_admin', 'multi_tenant'])->group(fn() => 1);");
        file_put_contents($dir.'/app/Clean.php', "<?php // rien d'interdit ici\n\$a = Host::vcards();");

        try {
            $r = HostCoupling::scan($dir);
        } finally {
            (new \Symfony\Component\Process\Process(['rm', '-rf', $dir]))->run();
        }

        $this->assertSame(['app/A.php' => 3], $r['vcard'], 'alias, \\App\\…, chaîne à double antislash : trois formes');
        $this->assertSame(['app/A.php' => 1], $r['host-login-helper']);
        $this->assertSame(2, $r['role-check']['app/A.php'], 'hasRole avec N\'IMPORTE quel rôle et n\'importe quels guillemets');
        $this->assertSame(1, $r['role-check']['resources/views/b.blade.php'], '@role');
        $this->assertSame(['resources/views/b.blade.php' => 2], $r['host-auth-routes'], 'guillemets simples ET doubles');
        $this->assertSame(['routes/web.php' => 3], $r['host-middleware']);
        $this->assertSame(['resources/views/b.blade.php' => 1], $r['host-layout']);
        $this->assertArrayNotHasKey('app/Clean.php', array_merge(...array_values($r)), 'Un fichier propre n\'est pas signalé.');
    }

    public function test_the_door_itself_is_exempt_from_the_scan(): void
    {
        $avecPorte = HostCoupling::scan($this->racine(), ['app'], []);   // sans exemption : la porte DOIT apparaître
        $this->assertArrayHasKey('app/Support/Host.php', $avecPorte['vcard'] ?? [], 'La porte contient bien les références qu\'elle centralise.');
        $this->assertArrayHasKey('app/Support/Host.php', $avecPorte['host-login-helper'] ?? []);
    }

    /* ---------- (3) le repli HostVcard : lecture seule ET cloisonné ---------- */

    public function test_the_fallback_returns_nothing_without_a_business_and_only_its_own_cards_with_one(): void
    {
        $this->createVcardsTable();
        \Illuminate\Support\Facades\DB::table('vcards')->insert([
            ['name' => 'Rose', 'tenant_id' => 't-1'], ['name' => 'Paul', 'tenant_id' => 't-2'], ['name' => 'Orpheline', 'tenant_id' => null],
        ]);

        Tenant::flush();
        $this->assertSame(0, HostVcard::query()->count(), 'Aucun commerce courant : RIEN (jamais « toutes les cartes », ni les cartes sans commerce).');
        $this->assertSame(0, HostVcard::all()->count());

        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-1']));
        Tenant::flush();
        $this->assertSame(['Rose'], HostVcard::all()->pluck('name')->all(), 'HostVcard::all() lui-même ne montre que le commerce courant.');
    }

    public function test_the_fallback_refuses_mass_update_and_delete_too(): void
    {
        $this->createVcardsTable();
        \Illuminate\Support\Facades\DB::table('vcards')->insert(['name' => 'Rose', 'tenant_id' => 't-1']);
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-1']));
        Tenant::flush();

        // En masse : on REFUSE bruyamment (une exception), on ne « réussit » pas sur zéro ligne.
        foreach ([
            'update'      => fn () => HostVcard::query()->update(['name' => 'X']),
            'delete'      => fn () => HostVcard::query()->delete(),
            'forceDelete' => fn () => HostVcard::query()->forceDelete(),
            'increment'   => fn () => HostVcard::query()->increment('id'),
        ] as $nom => $ecriture) {
            try {
                $ecriture();
                $this->fail("$nom en masse aurait dû être refusé.");
            } catch (\LogicException $e) {
                $this->assertStringContainsString('lecture seule', $e->getMessage(), $nom);
            }
        }

        // Par instance : refus silencieux (save() = false) ou assignation interdite.
        $this->assertFalse(HostVcard::query()->first()->delete());
        try {
            HostVcard::query()->first()->update(['name' => 'X']);
            $this->fail('update par instance aurait dû être refusé.');
        } catch (\Illuminate\Database\Eloquent\MassAssignmentException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('Rose', \Illuminate\Support\Facades\DB::table('vcards')->value('name'), 'La carte de l\'hôte est intacte.');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('vcards')->count());
    }

    private function createVcardsTable(): void
    {
        if (! Schema::hasTable('vcards')) {
            Schema::create('vcards', function ($t) {
                $t->id();
                $t->string('name')->nullable();
                $t->string('tenant_id')->nullable();
            });
        }
    }
}
