<?php

namespace Modules\Tagtoa\Tests\Feature;

/*
|--------------------------------------------------------------------------
| TAGTOA HÔTEL (HC-2) — le numéro WhatsApp de la réception, en option
|--------------------------------------------------------------------------
| Un simple lien `wa.me` ouvert dans l'application de l'invité : aucun appel à WhatsApp, aucune clé. Ce que ces tests
| tiennent : le numéro est refusé s'il n'a pas d'indicatif (il ouvrirait la conversation d'un autre pays), il est stocké en
| chiffres seuls, le lien n'est jamais construit depuis une saisie brute, et rien ne s'affiche si l'hôtel n'en a pas déclaré.
*/

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Modules\Tagtoa\App\Models\Business\Business;
use Modules\Tagtoa\App\Models\Hotel\HotelProfile;
use Modules\Tagtoa\App\Models\Hotel\HotelRoom;
use Modules\Tagtoa\App\Models\Stand\Stand;
use Modules\Tagtoa\App\Services\Business\BusinessService;
use Modules\Tagtoa\App\Services\Hotel\HotelChatService;
use Modules\Tagtoa\App\Services\Hotel\HotelRoomSupportService;
use Modules\Tagtoa\App\Services\Stand\StandMinter;
use Modules\Tagtoa\App\Support\Hotel\HotelCatalog;
use Modules\Tagtoa\App\Support\Stand\StandScratch;
use Modules\Tagtoa\App\Support\Tenant;
use Modules\Tagtoa\Tests\TestCase;

class HotelWhatsappTest extends TestCase
{
    use RefreshDatabase;

    /** Un hôtel équipé ; `$whatsapp` null = l'hôtel n'en a pas déclaré. @return array{0:Business,1:Stand} */
    private function hotel(?string $whatsapp): array
    {
        $secrets = app(StandMinter::class)->mint('TAGTOA-2026-001', 2)['secrets'];
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 'c-a', 'name' => 'Rose']));
        Tenant::flush();
        $b = app(BusinessService::class)->create(Tenant::account(), ['name' => 'Hôtel Alpha', 'type' => 'hotel', 'currency' => 'HTG']);
        $room = HotelRoom::allTenants()->create(['tenant_id' => $b->id, 'number' => '101', 'is_active' => true]);
        $stand = Stand::orderBy('serial')->first();
        app(HotelRoomSupportService::class)->attach($b->id, $room->id, StandScratch::payload($stand->public_id, $secrets[$stand->public_id]));
        HotelProfile::allTenants()->create(['tenant_id' => $b->id, 'reception_whatsapp' => $whatsapp]);
        $this->app['auth']->forgetGuards();
        Tenant::flush();

        return [$b, $stand->fresh()];
    }

    /* ---------- le numéro ---------- */

    #[\PHPUnit\Framework\Attributes\DataProvider('validNumbers')]
    public function test_a_number_with_a_country_code_becomes_plain_digits(string $saisi, string $attendu): void
    {
        $this->assertSame($attendu, HotelCatalog::whatsappDigits($saisi));
    }

    public static function validNumbers(): array
    {
        return [
            'plus et espaces'        => ['+509 37 12 34 56', '50937123456'],
            'tirets'                 => ['+509 3712-3456', '50937123456'],
            'double zéro'            => ['00509 3712 3456', '50937123456'],
            'parenthèses'            => ['+1 (305) 555-0100', '13055550100'],
            'espaces aux bords'      => ["  +33 6 12 34 56 78 \n", '33612345678'],
            'limite basse (8)'       => ['+12345678', '12345678'],
            'limite haute (15)'      => ['+123456789012345', '123456789012345'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableNumbers')]
    public function test_a_number_that_would_open_the_wrong_conversation_is_refused(mixed $saisi): void
    {
        $this->assertNull(HotelCatalog::whatsappDigits($saisi), var_export($saisi, true));
    }

    public static function unusableNumbers(): array
    {
        return [
            'sans indicatif'           => ['3712 3456'],
            'local avec zéro'          => ['0 3712 3456'],
            'plus puis zéro'           => ['+0509 3712 3456'],
            'trop court'               => ['+509 12'],
            'trop long (16)'           => ['+1234567890123456'],
            'lettres'                  => ['+509 abcd efgh'],
            'injection'                => ['+50937123456/../evil'],
            'balise'                   => ['+509<script>1234567'],
            'point-virgule'            => ['+50937123456;rm'],
            'vide'                     => [''],
            'null'                     => [null],
            'tableau'                  => [['+50937123456']],
            'nombre'                   => [50937123456],
            'plus au milieu'           => ['509+37123456'],
        ];
    }

    public function test_the_link_is_built_only_from_validated_digits_and_an_encoded_message(): void
    {
        $this->assertSame('https://wa.me/50937123456', HotelCatalog::whatsappUrl('50937123456'));
        $this->assertSame('https://wa.me/50937123456?text=Chambre%20101%20%26%20%23%3F', HotelCatalog::whatsappUrl('50937123456', 'Chambre 101 & #?'));
        $this->assertSame('https://wa.me/50937123456', HotelCatalog::whatsappUrl('50937123456', "  \n "));
        $long = (string) HotelCatalog::whatsappUrl('50937123456', str_repeat('a', 900));
        $this->assertLessThanOrEqual(strlen('https://wa.me/50937123456?text=') + 300, strlen($long), 'Le message est borné.');

        foreach ([null, '', '+50937123456', '50937123456/../x', '050937123456', '5093712', '1234567890123456', "50937123456\n"] as $mauvais) {
            $this->assertNull(HotelCatalog::whatsappUrl($mauvais), var_export($mauvais, true));
        }
    }

    public function test_the_form_rule_refuses_a_number_without_country_code_and_accepts_an_empty_one(): void
    {
        $rules = ['hotel.reception_whatsapp' => HotelCatalog::rules()['hotel.reception_whatsapp']];

        $this->assertTrue(Validator::make(['hotel' => ['reception_whatsapp' => '+509 37 12 34 56']], $rules)->passes());
        $this->assertTrue(Validator::make(['hotel' => ['reception_whatsapp' => '']], $rules)->passes());
        $this->assertTrue(Validator::make(['hotel' => []], $rules)->passes());
        $this->assertTrue(Validator::make(['hotel' => ['reception_whatsapp' => '3712 3456']], $rules)->fails());
        $this->assertTrue(Validator::make(['hotel' => ['reception_whatsapp' => '<b>+509</b>']], $rules)->fails());
        $this->assertTrue(Validator::make(['hotel' => ['reception_whatsapp' => str_repeat('1', 31)]], $rules)->fails());
    }

    public function test_the_profile_stores_plain_digits_and_the_edit_form_shows_them_with_a_plus(): void
    {
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => 'c-a']));
        Tenant::flush();
        $base = ['name' => 'Hôtel Belle Vue', 'type' => 'hotel', 'currency' => 'HTG', 'sells_products' => '1', 'sells_services' => '1'];

        $this->post(route('tagtoa.business.store'), $base + ['hotel' => ['reception_whatsapp' => '+509 37 12 34 56']])->assertSessionHasNoErrors();
        $b = Business::first();
        $this->assertSame('50937123456', HotelProfile::allTenants()->where('tenant_id', $b->id)->value('reception_whatsapp'));

        $html = $this->get(route('tagtoa.business.edit', $b->id))->assertOk()->getContent();
        $this->assertStringContainsString('name="hotel[reception_whatsapp]"', $html);
        $this->assertStringContainsString('value="+50937123456"', $html);

        $this->put(route('tagtoa.business.update', $b->id), $base + ['hotel' => ['reception_whatsapp' => '3712 3456']])->assertSessionHasErrors('hotel.reception_whatsapp');
        $this->assertSame('50937123456', HotelProfile::allTenants()->where('tenant_id', $b->id)->value('reception_whatsapp'), 'Un numéro refusé ne remplace pas l\'ancien.');

        $this->put(route('tagtoa.business.update', $b->id), $base + ['hotel' => ['reception_whatsapp' => '']])->assertSessionHasNoErrors();
        $this->assertNull(HotelProfile::allTenants()->where('tenant_id', $b->id)->value('reception_whatsapp'), 'Vider le champ retire l\'option.');
    }

    /* ---------- côté invité ---------- */

    public function test_the_room_page_offers_whatsapp_only_when_the_hotel_declared_a_number(): void
    {
        [, $avec] = $this->hotel('50937123456');
        $html = $this->get('/h/'.$avec->public_id)->assertOk()->getContent();

        $this->assertStringContainsString('href="https://wa.me/50937123456?text=', $html);
        $this->assertStringContainsString('chambre%20101', strtolower($html), 'Le message déjà écrit porte la chambre.');
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('la réception verra votre numéro', mb_strtolower($html));
    }

    public function test_a_hotel_without_a_number_shows_no_whatsapp_anywhere(): void
    {
        [$b, $stand] = $this->hotel(null);
        $r = app(HotelChatService::class)->start($b->id, HotelRoom::allTenants()->where('tenant_id', $b->id)->value('id'), 'Bonjour', (string) \Illuminate\Support\Str::uuid());

        $this->assertStringNotContainsString('wa.me', $this->get('/h/'.$stand->public_id)->assertOk()->getContent());
        $this->assertStringNotContainsString('wa.me', $this->get(route('tagtoa.hotel.chat', [$r['thread']->reference, $r['secret']]))->assertOk()->getContent());
    }

    public function test_the_conversation_page_offers_whatsapp_too_and_a_corrupted_value_never_makes_a_link(): void
    {
        [$b] = $this->hotel('50937123456');
        $room = HotelRoom::allTenants()->where('tenant_id', $b->id)->first();
        $r = app(HotelChatService::class)->start($b->id, $room->id, 'Bonjour', (string) \Illuminate\Support\Str::uuid());
        $url = route('tagtoa.hotel.chat', [$r['thread']->reference, $r['secret']]);

        $this->assertStringContainsString('https://wa.me/50937123456?text=', $this->get($url)->assertOk()->getContent());

        // Une valeur qui ne serait pas des chiffres (base modifiée à la main) ne fabrique jamais de lien.
        HotelProfile::allTenants()->where('tenant_id', $b->id)->update(['reception_whatsapp' => 'javascript:alert(1)']);
        $this->assertStringNotContainsString('wa.me', $this->get($url)->assertOk()->getContent());
        $this->assertStringNotContainsString('javascript:alert', $this->get($url)->getContent());
    }

    /* ---------- migration ---------- */

    public function test_the_migration_is_replayable_and_reversible(): void
    {
        $mig = require __DIR__.'/../../Database/migrations/2026_12_29_000200_add_reception_whatsapp_to_hotel_profiles.php';

        $mig->up();                                                                  // colonne déjà là : ne casse pas
        $this->assertTrue(Schema::hasColumn('tagtoa_hotel_profiles', 'reception_whatsapp'));
        $mig->down();
        $this->assertFalse(Schema::hasColumn('tagtoa_hotel_profiles', 'reception_whatsapp'));
        $mig->down();                                                                // rejouable aussi à la descente
        $mig->up();
        $this->assertTrue(Schema::hasColumn('tagtoa_hotel_profiles', 'reception_whatsapp'));
    }
}
