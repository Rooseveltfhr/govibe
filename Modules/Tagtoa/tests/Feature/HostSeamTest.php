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

    public function test_the_hub_shows_the_platform_panel_link_only_to_the_super_admin(): void
    {
        // Même garde qu'avant S-0 : le lien « panneau plateforme » dépend de Host::isSuperAdmin().
        $src = file_get_contents(__DIR__.'/../../app/Http/Controllers/Hub/HubController.php');
        $this->assertStringContainsString('Host::isSuperAdmin()', $src);
        $this->assertStringNotContainsString("hasRole('super_admin')", $src);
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

    /* ---------- (2) le garde : plus aucune référence directe à l'hôte ailleurs ---------- */

    /** Fichiers autorisés à toucher l'hôte (la porte, son modèle de repli, et l'amorce des vues d'authentification de l'hôte). */
    private const ALLOWED = [
        'app/Support/Host.php',
        'app/Models/Host/HostVcard.php',
    ];

    public function test_no_file_outside_the_door_references_the_host_directly(): void
    {
        $racine = realpath(__DIR__.'/../..');
        $interdits = [
            'App\\Models\\Vcard'   => 'Utiliser Host::vcardClass() / Host::vcards().',
            'getLogInTenantId('    => 'Utiliser Host::accountId().',
            'getLogInUser('        => 'Utiliser Host::user().',
            "hasRole('super_admin" => 'Utiliser Host::isSuperAdmin().',
        ];
        $fautes = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine.'/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace($racine.'/', '', $f->getPathname());
            if (in_array($rel, self::ALLOWED, true)) {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            foreach ($interdits as $motif => $remede) {
                if (str_contains($src, $motif)) {
                    $fautes[] = "$rel contient « $motif » — $remede";
                }
            }
        }

        $this->assertSame([], $fautes, "Référence directe à l'hôte hors de Support\\Host :\n".implode("\n", $fautes));
    }

    public function test_the_guard_really_detects_a_violation(): void
    {
        // Preuve que le garde n'est pas aveugle : le motif interdit est bien présent dans la porte elle-même.
        $porte = file_get_contents(__DIR__.'/../../app/Support/Host.php');
        $this->assertStringContainsString('getLogInTenantId(', $porte);
        $this->assertStringContainsString('App\\Models\\Vcard', $porte);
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
