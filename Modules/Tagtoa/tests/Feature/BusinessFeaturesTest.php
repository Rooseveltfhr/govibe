<?php

namespace Modules\Tagtoa\Tests\Feature;

/*
|--------------------------------------------------------------------------
| TAGTOA — le métier du commerce décide de ce qu'il reçoit (E-2, partie 1)
|--------------------------------------------------------------------------
| Une quincaillerie n'a ni plan de salle ni écran cuisine ; un restaurant n'a
| pas de chambres. La règle vit dans BusinessFeatures (une source) et est lue
| par la barre latérale ET refusée côté serveur par RequireFeature.
*/

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Tagtoa\App\Models\Business\Business;
use Modules\Tagtoa\App\Models\Menu\Menu;
use Modules\Tagtoa\App\Support\BusinessFeatures;
use Modules\Tagtoa\App\Support\DashboardModules;
use Modules\Tagtoa\App\Support\Tenant;
use Modules\Tagtoa\Tests\TestCase;

class BusinessFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function commerce(string $type, string $id = 't-1'): Business
    {
        $b = Business::create([
            'id' => $id, 'account_id' => $id, 'name' => 'Commerce '.$type,
            'type' => $type, 'currency' => 'HTG', 'is_active' => true,
        ]);
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => $id, 'name' => 'Patron']));
        Tenant::flush();

        return $b;
    }

    private function labels(): array
    {
        $out = [];
        foreach (DashboardModules::enabled() as $m) {
            foreach ($m['children'] as $c) {
                $out[] = $c['url'];
            }
        }

        return $out;
    }

    /* ---------- la table elle-même ---------- */

    public function test_every_business_type_offered_to_merchants_has_a_row(): void
    {
        // Un métier ajouté à Menu::TYPES sans ligne ici ne recevrait rien, en silence.
        foreach (array_keys(Menu::TYPES) as $type) {
            $this->assertArrayHasKey($type, BusinessFeatures::MAP, "Le métier « $type » n'a pas de ligne.");
        }
        foreach (array_keys(BusinessFeatures::MAP) as $type) {
            $this->assertArrayHasKey($type, Menu::TYPES, "« $type » n'est pas un métier proposé.");
        }
    }

    public function test_the_map_only_names_known_features(): void
    {
        foreach (BusinessFeatures::MAP as $type => $features) {
            foreach ($features as $f) {
                $this->assertArrayHasKey($f, BusinessFeatures::FEATURES, "« $f » (métier $type) est inconnue.");
            }
        }
    }

    public function test_only_a_hotel_gets_the_hotel_features(): void
    {
        foreach (array_keys(Menu::TYPES) as $type) {
            $this->assertSame($type === 'hotel', BusinessFeatures::allows($type, 'hotel'), $type);
        }
        // Même un métier inconnu ou absent n'ouvre pas l'hôtel.
        $this->assertFalse(BusinessFeatures::allows(null, 'hotel'));
        $this->assertFalse(BusinessFeatures::allows('inventé', 'hotel'));
    }

    public function test_an_unknown_type_keeps_everything_except_the_hotel(): void
    {
        foreach (['tables', 'kitchen', 'delivery', 'lots', 'barcodes'] as $f) {
            $this->assertTrue(BusinessFeatures::allows(null, $f), $f);
            $this->assertTrue(BusinessFeatures::allows('inventé', $f), $f);
        }
    }

    public function test_an_unknown_feature_is_refused_not_opened(): void
    {
        $this->assertFalse(BusinessFeatures::allows('restaurant', 'tabless'));
        $this->assertFalse(BusinessFeatures::allows(null, 'nimporte'));
    }

    public function test_a_hardware_store_has_no_dining_room_but_a_restaurant_does(): void
    {
        foreach (['tables', 'kitchen'] as $f) {
            $this->assertFalse(BusinessFeatures::allows('quincaillerie', $f), $f);
            $this->assertTrue(BusinessFeatures::allows('restaurant', $f), $f);
            $this->assertTrue(BusinessFeatures::allows('hotel', $f), "$f : l'hôtel a restaurant et bar");
        }
        $this->assertTrue(BusinessFeatures::allows('quincaillerie', 'barcodes'));
        $this->assertTrue(BusinessFeatures::allows('quincaillerie', 'delivery'));
    }

    /* ---------- la barre latérale ---------- */

    public function test_the_sidebar_of_a_hardware_store_hides_the_dining_screens(): void
    {
        $this->commerce('quincaillerie');
        $urls = $this->labels();

        $this->assertNotContains('/tagtoa/menu/tables', $urls);
        $this->assertNotContains('/tagtoa/menu/kitchen', $urls);
        $this->assertNotContains('/tagtoa/pos/lots', $urls);
        $this->assertContains('/tagtoa/menu/delivery', $urls);
        $this->assertContains('/tagtoa/catalog/codes', $urls);
        $this->assertContains('/tagtoa/pos/sell', $urls, 'La caisse reste là pour tout le monde.');
    }

    public function test_the_sidebar_of_a_restaurant_shows_the_dining_screens(): void
    {
        $this->commerce('restaurant');
        $urls = $this->labels();

        foreach (['/tagtoa/menu/tables', '/tagtoa/menu/kitchen', '/tagtoa/menu/delivery', '/tagtoa/pos/lots'] as $u) {
            $this->assertContains($u, $urls, $u);
        }
        $this->assertNotContains('/tagtoa/catalog/codes', $urls);
        $this->assertNotContains('/tagtoa/hotel/rooms', $urls, 'Un restaurant n\'a pas de chambres.');
    }

    public function test_the_sidebar_of_a_hotel_shows_rooms_and_the_service_screens(): void
    {
        $this->commerce('hotel');
        $urls = $this->labels();

        $this->assertContains('/tagtoa/hotel/rooms', $urls);
        $this->assertContains('/tagtoa/menu/kitchen', $urls);
    }

    public function test_a_salon_sees_neither_dining_nor_stock_specialities(): void
    {
        $this->commerce('salon');
        $urls = $this->labels();

        foreach (['/tagtoa/menu/tables', '/tagtoa/menu/kitchen', '/tagtoa/menu/delivery', '/tagtoa/pos/lots', '/tagtoa/catalog/codes'] as $u) {
            $this->assertNotContains($u, $urls, $u);
        }
    }

    /* ---------- le serveur refuse, pas seulement la barre latérale ---------- */

    public function test_a_hardware_store_typing_the_kitchen_url_is_refused(): void
    {
        $this->commerce('quincaillerie');
        Menu::create(['tenant_id' => 't-1', 'name' => 'Q', 'alias' => 'q-'.uniqid(), 'currency' => 'HTG']);

        $this->get('/tagtoa/menu/kitchen')->assertRedirect(route('tagtoa.hub'));
        $this->get('/tagtoa/menu/tables')->assertRedirect(route('tagtoa.hub'));
        $this->getJson('/tagtoa/menu/kitchen')->assertStatus(403);
    }

    public function test_the_numbered_kitchen_and_tables_routes_are_refused_too(): void
    {
        $this->commerce('quincaillerie');
        $menu = Menu::create(['tenant_id' => 't-1', 'name' => 'Q', 'alias' => 'q-'.uniqid(), 'currency' => 'HTG']);

        foreach (["/tagtoa/menu/{$menu->id}/kitchen", "/tagtoa/menu/{$menu->id}/kitchen/feed",
                  "/tagtoa/menu/{$menu->id}/counter", "/tagtoa/menu/{$menu->id}/tables",
                  "/tagtoa/menu/{$menu->id}/tables/1/poster"] as $url) {
            $this->get($url)->assertRedirect(route('tagtoa.hub'));
        }
        // Un POST ne contourne rien : même refus.
        $this->post("/tagtoa/menu/{$menu->id}/tables", ['label' => 'T1'])->assertRedirect(route('tagtoa.hub'));
        $this->post("/tagtoa/menu/{$menu->id}/kitchen/orders/1/advance")->assertRedirect(route('tagtoa.hub'));
    }

    public function test_a_restaurant_keeps_its_kitchen_and_tables(): void
    {
        $this->commerce('restaurant');
        Menu::create(['tenant_id' => 't-1', 'name' => 'R', 'alias' => 'r-'.uniqid(), 'currency' => 'HTG']);

        $this->get('/tagtoa/menu/kitchen')->assertOk();
        $this->get('/tagtoa/menu/tables')->assertOk();
        $this->get('/tagtoa/menu/delivery')->assertOk();
    }

    public function test_the_type_comes_from_the_business_never_from_the_request(): void
    {
        $this->commerce('quincaillerie');
        Menu::create(['tenant_id' => 't-1', 'name' => 'Q', 'alias' => 'q-'.uniqid(), 'currency' => 'HTG']);

        // Un client qui ENVOIE « type=restaurant » (query, en-tête) n'ouvre rien.
        $this->get('/tagtoa/menu/kitchen?type=restaurant&business_type=restaurant', ['X-Business-Type' => 'restaurant'])
            ->assertRedirect(route('tagtoa.hub'));
    }

    public function test_one_business_type_never_leaks_into_another_tenant(): void
    {
        // t-1 = restaurant (a le droit), t-2 = quincaillerie (n'a pas le droit) : chacun voit SON métier.
        Business::create(['id' => 't-1', 'account_id' => 't-1', 'name' => 'R', 'type' => 'restaurant', 'currency' => 'HTG', 'is_active' => true]);
        Business::create(['id' => 't-2', 'account_id' => 't-2', 'name' => 'Q', 'type' => 'quincaillerie', 'currency' => 'HTG', 'is_active' => true]);
        Menu::create(['tenant_id' => 't-1', 'name' => 'R', 'alias' => 'r-'.uniqid(), 'currency' => 'HTG']);
        Menu::create(['tenant_id' => 't-2', 'name' => 'Q', 'alias' => 'q-'.uniqid(), 'currency' => 'HTG']);

        $this->be(new GenericUser(['id' => 2, 'tenant_id' => 't-2', 'name' => 'Q']));
        Tenant::flush();
        $this->get('/tagtoa/menu/kitchen')->assertRedirect(route('tagtoa.hub'));
        // Désigner le commerce d'un AUTRE dans la requête ne prête pas son métier.
        $this->get('/tagtoa/menu/kitchen?business=t-1&tenant_id=t-1&business_id=t-1')->assertRedirect(route('tagtoa.hub'));

        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-1', 'name' => 'R']));
        Tenant::flush();
        $this->get('/tagtoa/menu/kitchen')->assertOk();
    }

    public function test_a_business_without_a_readable_type_keeps_its_tools(): void
    {
        // Pas de ligne commerce : le compte garde ses outils (jamais retirer sur une ligne manquante).
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 't-9', 'name' => 'P']));
        Tenant::flush();
        Menu::create(['tenant_id' => 't-9', 'name' => 'M', 'alias' => 'm-'.uniqid(), 'currency' => 'HTG']);

        $this->get('/tagtoa/menu/kitchen')->assertOk();
    }

    public function test_every_dining_route_declares_its_feature(): void
    {
        // Filet contre l'oubli : une route cuisine/caisse/livraison/tables ajoutée plus tard sans la
        // garde resterait ouverte à un métier qui ne la connaît pas.
        $attendu = ['kitchen' => 'kitchen', 'counter' => 'kitchen', 'delivery' => 'delivery', 'tables' => 'tables'];
        $vues = 0;

        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^tagtoa/menu/(?:\{id\}/)?(kitchen|counter|delivery|tables)(/|$)#', $uri, $m)) {
                continue;
            }
            $vues++;
            $this->assertContains(
                \Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':'.$attendu[$m[1]],
                $route->gatherMiddleware(),
                "La route « $uri » n'est pas gardée par sa fonction."
            );
        }

        $this->assertGreaterThanOrEqual(17, $vues, 'Le filet ne voit presque rien : le motif est faux.');
    }
}
