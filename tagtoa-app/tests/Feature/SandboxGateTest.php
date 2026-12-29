<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Le sandbox est public sur Internet mais fermé : mot de passe, noindex, fermé par défaut. Production : aucun effet.
 */
class SandboxGateTest extends TestCase
{
    use RefreshDatabase;

    private function sandbox(?string $user = 'equipe', ?string $mdp = 'secret-de-test'): void
    {
        config(['app.env' => 'staging', 'sandbox.user' => $user ?? '', 'sandbox.password_hash' => $mdp === null ? '' : password_hash($mdp, PASSWORD_BCRYPT, ['cost' => 4])]);
    }

    private function auth(string $u, string $p): array
    {
        return ['Authorization' => 'Basic '.base64_encode("$u:$p")];
    }

    public function test_production_is_untouched(): void
    {
        config(['app.env' => 'production', 'sandbox.user' => 'equipe', 'sandbox.password_hash' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])]);

        $r = $this->get('/login')->assertOk();
        $this->assertNull($r->headers->get('X-Robots-Tag'), 'La production reste indexable.');
    }

    public function test_the_sandbox_demands_a_password(): void
    {
        $this->sandbox();

        $r = $this->get('/login')->assertStatus(401);
        $this->assertStringContainsString('Basic', (string) $r->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'), 'Même le refus n\'est pas indexé.');
    }

    public function test_the_right_credentials_pass_and_pages_are_noindex(): void
    {
        $this->sandbox();

        $r = $this->get('/login', $this->auth('equipe', 'secret-de-test'))->assertOk();
        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
    }

    public function test_wrong_credentials_are_refused(): void
    {
        $this->sandbox();

        $this->get('/login', $this->auth('equipe', 'mauvais'))->assertStatus(401);
        $this->get('/login', $this->auth('autre', 'secret-de-test'))->assertStatus(401);
        $this->get('/login', $this->auth('equipe', ''))->assertStatus(401);
        $this->get('/login', ['Authorization' => 'Basic '.base64_encode('equipe')])->assertStatus(401);
    }

    public function test_it_is_closed_by_default_when_not_configured(): void
    {
        $this->sandbox('', null);
        $this->get('/login')->assertStatus(503);

        $this->sandbox('equipe', null);
        $this->get('/login', $this->auth('equipe', ''))->assertStatus(503);

        $this->sandbox('', 'secret-de-test');
        $this->get('/login', $this->auth('', 'secret-de-test'))->assertStatus(503);
    }

    public function test_health_and_gateway_webhooks_stay_reachable_without_a_password(): void
    {
        $this->sandbox();

        $this->get('/up')->assertOk();
        $this->assertNotSame(401, $this->post('/pay/moncash/webhook')->getStatusCode(), 'Une passerelle ne peut pas saisir de mot de passe (sa signature la protège).');
    }

    public function test_the_back_office_is_behind_the_password_too(): void
    {
        $this->sandbox();

        $this->get('/tagtoa/home')->assertStatus(401);
        $this->get('/tagtoa/home', $this->auth('equipe', 'secret-de-test'))->assertRedirect();
    }
}
