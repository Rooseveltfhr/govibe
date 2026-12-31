<?php

namespace Modules\Tagtoa\Tests\Feature;

/*
|--------------------------------------------------------------------------
| TAGTOA F-4 — durcissement des pages publiques
|--------------------------------------------------------------------------
| En-têtes de sécurité, pages d'erreur claires (404/429), limite de débit sur les pages publiques qui se devinent par référence, et
| plafond sur les tableaux des formulaires publics.
*/

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Tagtoa\App\Http\Middleware\SecurityHeaders;
use Modules\Tagtoa\App\Models\Event\Event;
use Modules\Tagtoa\App\Models\Menu\Menu;
use Modules\Tagtoa\App\Models\Store\Store;
use Modules\Tagtoa\Tests\TestCase;

class PublicHardeningTest extends TestCase
{
    use RefreshDatabase;

    /* ---------- en-têtes ---------- */

    public function test_every_module_page_carries_the_security_headers(): void
    {
        $r = $this->get('/');

        $r->assertOk();
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
        $r->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $r->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringContainsString('camera=(self)', $r->headers->get('Permissions-Policy'));
        $csp = $r->headers->get('Content-Security-Policy');
        foreach (["object-src 'none'", "base-uri 'self'", "frame-ancestors 'self'"] as $d) {
            $this->assertStringContainsString($d, $csp);
        }
        $this->assertStringNotContainsString('script-src', $csp, 'Pas de politique de scripts : elle casserait les scripts en ligne de toutes les pages.');
    }

    public function test_hsts_is_off_by_default_on_http_and_on_https(): void
    {
        $this->get('/')->assertHeaderMissing('Strict-Transport-Security');
        // Même en HTTPS, la valeur par défaut (0) ne pose RIEN : sinon un « max-age=0 » partirait chez tous les visiteurs.
        $this->get('https://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_is_set_on_https_only_when_enabled_and_never_with_subdomains(): void
    {
        config(['tagtoa.hsts_days' => 30]);

        $r = $this->get('https://localhost/');
        $this->assertSame('max-age='.(30 * 86400), $r->headers->get('Strict-Transport-Security'));
    }

    public function test_hsts_is_never_sent_over_plain_http_even_when_enabled(): void
    {
        config(['tagtoa.hsts_days' => 30]);

        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_the_customer_pages_a_merchant_can_embed_stay_embeddable_everything_else_is_not(): void
    {
        // Le menu offre au commerçant un code <iframe> pour son site : la page, le suivi et le paiement atteints depuis le cadre restent affichables.
        $menu = Menu::create(['tenant_id' => null, 'name' => 'Resto', 'alias' => 'resto-iframe', 'currency' => 'HTG', 'is_active' => true, 'ordering_enabled' => true]);

        $r = $this->get('/menu/resto-iframe');
        $r->assertOk();
        $r->assertHeaderMissing('X-Frame-Options');
        $this->assertStringNotContainsString('frame-ancestors', $r->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("object-src 'none'", $r->headers->get('Content-Security-Policy'), 'Le reste de la politique s\'applique quand même.');

        // Le parcours complet dans le cadre : le menu, puis le suivi et le paiement vers lesquels ses boutons mènent. Retirer l'un d'eux casse
        // l'iframe du commerçant au moment de payer ou de suivre — ajouter une page à cette liste est une décision de sécurité, pas un détail.
        $this->assertSame(
            ['tagtoa.menu.show', 'tagtoa.menu.track', 'tagtoa.pay.order', 'tagtoa.pay.show', 'tagtoa.pay.checkout', 'tagtoa.pay.result'],
            \Modules\Tagtoa\App\Http\Middleware\SecurityHeaders::EMBEDDABLE
        );
        foreach (\Modules\Tagtoa\App\Http\Middleware\SecurityHeaders::EMBEDDABLE as $name) {
            $this->assertNotNull(Route::getRoutes()->getByName($name), "« $name » n'est plus une route : la liste est périmée.");
        }

        // Une page qui n'est pas dans la liste (ici l'accueil) reste interdite de cadre.
        $this->get('/')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertNotNull($menu->fresh());
    }

    public function test_the_merchant_back_office_can_never_be_framed(): void
    {
        $embed = \Modules\Tagtoa\App\Http\Middleware\SecurityHeaders::EMBEDDABLE;
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (in_array($name, $embed, true)) {
                $mw = $route->gatherMiddleware();
                $this->assertEmpty(array_filter($mw, fn ($m) => is_string($m) && (str_starts_with($m, 'auth') || str_contains($m, 'role:'))), "« $name » est intégrable ET protégée par connexion : incohérent.");
                $this->assertFalse(str_contains($route->uri(), 'dashboard') || str_contains($route->uri(), 'admin'), "« $name » : une page d'administration ne doit jamais être intégrable.");
            }
        }
    }

    public function test_a_header_set_higher_up_is_never_overwritten(): void
    {
        Route::middleware(['web', SecurityHeaders::class])->get('/__hdr-test', fn () => response('ok')->header('X-Frame-Options', 'DENY'));

        $this->get('/__hdr-test')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /* ---------- pages d'erreur ---------- */

    public function test_an_unknown_public_page_shows_a_clear_404_and_never_a_stack_trace(): void
    {
        $r = $this->get('/menu/does-not-exist');

        $r->assertStatus(404)->assertSee('Page introuvable')->assertSee('Retour à l');
        $this->assertStringNotContainsString('Exception', $r->getContent());
        $this->assertStringNotContainsString('vendor/', $r->getContent());
        $r->assertHeader('X-Content-Type-Options', 'nosniff');   // la page d'erreur porte aussi les en-têtes
    }

    public function test_only_404_and_429_are_replaced_other_statuses_keep_their_own_body(): void
    {
        Route::middleware(array_merge(['web'], \Modules\Tagtoa\App\Providers\RouteServiceProvider::MODULE_MIDDLEWARE))->group(function () {
            Route::get('/__forbidden-test', fn () => response('<p>Réservé</p>', 403));
            Route::get('/__fine-test', fn () => response('<p>Bonjour</p>', 200));
        });

        $this->get('/__forbidden-test')->assertStatus(403)->assertSee('Réservé')->assertDontSee('Page introuvable');
        $this->get('/__fine-test')->assertOk()->assertSee('Bonjour');
    }

    public function test_a_json_request_keeps_its_json_404(): void
    {
        $r = $this->getJson('/menu/does-not-exist');

        $r->assertStatus(404);
        $this->assertStringNotContainsString('Page introuvable', $r->getContent());
    }

    public function test_the_404_is_the_same_for_a_missing_and_a_guessed_reference(): void
    {
        $a = $this->get('/event/ticket/AAAAAAAA');
        $b = $this->get('/menu/order/ZZZZZZZZ');

        $a->assertStatus(404);
        $b->assertStatus(404);
        $this->assertSame($this->visible($a->getContent()), $this->visible($b->getContent()), 'Rien ne distingue « n\'existe pas » d\'un autre 404.');
    }

    public function test_too_many_requests_show_a_clear_429_with_retry_after(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/loyalty/card/'.str_repeat('a', 12));
        }
        $r = $this->get('/loyalty/card/'.str_repeat('a', 12));

        $r->assertStatus(429)->assertSee('Trop de demandes');
        $this->assertNotEmpty($r->headers->get('Retry-After'));
    }

    /* ---------- limite de débit ---------- */

    #[\PHPUnit\Framework\Attributes\DataProvider('guessableRoutes')]
    public function test_every_page_guessable_by_reference_is_rate_limited_with_its_own_counter(string $name): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, $name);

        $throttle = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));
        $this->assertNotNull($throttle, "« $name » n'a aucune limite de débit.");
        $this->assertCount(3, explode(',', substr($throttle, 9)), "« $name » partage son compteur avec d'autres routes (pas de nom de compteur).");
    }

    public static function guessableRoutes(): array
    {
        return array_map(fn ($n) => [$n], [
            'tagtoa.menu.track', 'tagtoa.menu.track.status', 'tagtoa.event.order', 'tagtoa.event.ticket', 'tagtoa.event.wallet.receipt',
            'tagtoa.loyalty.card', 'tagtoa.links.show', 'tagtoa.pay.checkout', 'tagtoa.pay.order', 'tagtoa.pay.order.claim',
            'tagtoa.pay.card.charge', 'tagtoa.pay.online.start', 'tagtoa.pay.online.webhook', 'tagtoa.links.go', 'tagtoa.event.order.card',
        ]);
    }

    public function test_no_two_guessable_routes_share_a_counter(): void
    {
        $noms = [];
        foreach (self::guessableRoutes() as [$name]) {
            $route = Route::getRoutes()->getByName($name);
            $throttle = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));
            $noms[$name] = explode(',', substr($throttle, 9))[2] ?? null;
        }

        $this->assertSame(count($noms), count(array_unique($noms)), 'Deux routes partagent un compteur : '.json_encode($noms));
    }

    public function test_a_rate_limited_json_client_gets_json_not_the_html_page(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/loyalty/card/'.str_repeat('b', 12));
        }
        $r = $this->getJson('/loyalty/card/'.str_repeat('b', 12));

        $r->assertStatus(429);
        $this->assertStringNotContainsString('Trop de demandes', $r->getContent());
    }

    public function test_a_404_page_chosen_by_a_controller_is_never_replaced(): void
    {
        Route::middleware(array_merge(['web'], \Modules\Tagtoa\App\Providers\RouteServiceProvider::MODULE_MIDDLEWARE))
            ->get('/__neutral-404', fn () => response('<p>Page neutre</p>', 404, ['X-Robots-Tag' => 'noindex, nofollow']));

        $r = $this->get('/__neutral-404');

        $r->assertStatus(404)->assertSee('Page neutre')->assertDontSee('Page introuvable');
        $this->assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'));
    }

    public function test_a_non_html_404_keeps_its_own_body_and_content_type(): void
    {
        Route::middleware(array_merge(['web'], \Modules\Tagtoa\App\Providers\RouteServiceProvider::MODULE_MIDDLEWARE))
            ->get('/__xml-404', fn () => response('<e/>', 404, ['Content-Type' => 'application/xml']));

        $r = $this->get('/__xml-404');

        $r->assertStatus(404);
        $this->assertStringContainsString('application/xml', $r->headers->get('Content-Type'));
        $this->assertSame('<e/>', $r->getContent());
    }

    public function test_the_status_poll_of_a_waiting_customer_is_never_blocked(): void
    {
        // La page de suivi interroge le statut toutes les 6 s (10 / min). Quinze clients derrière le même Wi-Fi restent sous la limite.
        $route = Route::getRoutes()->getByName('tagtoa.menu.track.status');
        $throttle = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'));

        $this->assertGreaterThanOrEqual(60 * 10, (int) explode(',', substr($throttle, 9))[0], 'Soixante clients derrière le même Wi-Fi.');
    }

    /* ---------- plafonds des formulaires publics ---------- */

    public function test_a_menu_order_with_a_huge_cart_is_refused(): void
    {
        $menu = Menu::create(['tenant_id' => null, 'name' => 'Resto', 'alias' => 'resto-cap', 'currency' => 'HTG', 'is_active' => true, 'ordering_enabled' => true]);
        $items = array_map(fn ($i) => ['id' => $i + 1, 'qty' => 1], range(0, 100));   // 101 lignes

        $this->postJson('/menu/resto-cap/order', ['items' => $items])->assertStatus(422)->assertJsonValidationErrors('items');

        $options = range(1, 31);
        $this->postJson('/menu/resto-cap/order', ['items' => [['id' => 1, 'qty' => 1, 'options' => $options]]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.options');
        $this->assertNotNull($menu->fresh());
    }

    public function test_a_store_order_with_a_huge_cart_is_refused(): void
    {
        Store::create(['tenant_id' => null, 'name' => 'Boutik', 'alias' => 'boutik-cap', 'currency' => 'HTG', 'is_published' => true]);
        $items = array_map(fn ($i) => ['id' => $i + 1, 'qty' => 1], range(0, 100));

        $this->postJson('/store/boutik-cap/order', ['items' => $items, 'customer_name' => 'A', 'customer_phone' => '1'])
            ->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_an_event_purchase_with_hundreds_of_ticket_types_is_refused(): void
    {
        Event::create(['tenant_id' => 't-1', 'title' => 'Gala', 'alias' => 'gala-cap', 'currency' => 'HTG', 'is_published' => true]);
        $qty = array_fill_keys(range(1, 51), 1);

        $this->postJson('/event/gala-cap/buy', ['buyer_name' => 'A', 'qty' => $qty])->assertStatus(422)->assertJsonValidationErrors('qty');
    }

    private function visible(string $html): string
    {
        return preg_replace('/\s+/', ' ', trim(strip_tags(preg_replace('#<style.*?</style>#s', '', $html))));
    }
}
