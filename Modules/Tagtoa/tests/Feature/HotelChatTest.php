<?php

namespace Modules\Tagtoa\Tests\Feature;

/*
|--------------------------------------------------------------------------
| TAGTOA HÔTEL (HC-1) — la conversation entre un invité et la réception
|--------------------------------------------------------------------------
| L'invité n'a pas de compte : il écrit depuis la page de sa chambre (QR/NFC) et retrouve sa conversation avec
| référence + secret de 128 bits. La réception répond depuis l'écran du personnel. Ce que ces tests tiennent :
|  - un message renvoyé (file hors ligne, double clic, réseau coupé au mauvais moment) n'existe qu'une fois ;
|  - toutes les conversations inconnues/expirées/au mauvais secret donnent la MÊME 404 neutre ;
|  - isolation entre hôtels, et ménage/maintenance n'ont pas la messagerie ;
|  - l'invité ne voit jamais d'identité du personnel ; un message n'injecte jamais de HTML ;
|  - non-lus, « lu », clôture, plafonds, rétention.
*/

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Tagtoa\App\Models\Audit\AuditLog;
use Modules\Tagtoa\App\Models\Business\Business;
use Modules\Tagtoa\App\Models\Hotel\HotelMessage;
use Modules\Tagtoa\App\Models\Hotel\HotelRoom;
use Modules\Tagtoa\App\Models\Hotel\HotelThread;
use Modules\Tagtoa\App\Models\Stand\Stand;
use Modules\Tagtoa\App\Models\Staff\Staff;
use Modules\Tagtoa\App\Services\Business\BusinessService;
use Modules\Tagtoa\App\Services\Event\StaffPinService;
use Modules\Tagtoa\App\Services\Hotel\HotelChatService;
use Modules\Tagtoa\App\Services\Hotel\HotelRoomSupportService;
use Modules\Tagtoa\App\Services\Stand\StandMinter;
use Modules\Tagtoa\App\Support\Hotel\HotelChatRules as R;
use Modules\Tagtoa\App\Support\Hotel\HotelPortalToken;
use Modules\Tagtoa\App\Support\Pos\StaffAccess;
use Modules\Tagtoa\App\Support\Stand\StandScratch;
use Modules\Tagtoa\App\Support\Tenant;
use Modules\Tagtoa\Tests\TestCase;

class HotelChatTest extends TestCase
{
    use RefreshDatabase;

    private array $secrets = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ---------- fabrique ---------- */

    private function fabriquer(int $n = 4): void
    {
        $this->secrets = app(StandMinter::class)->mint('TAGTOA-2026-001', $n)['secrets'];
    }

    private function stand(int $i): Stand
    {
        return Stand::orderBy('serial')->get()[$i];
    }

    private function compte(string $id): void
    {
        $this->be(new GenericUser(['id' => 1, 'tenant_id' => $id, 'name' => 'Rose']));
        Tenant::flush();
    }

    /** L'invité n'a pas de compte : plus aucun utilisateur ni commerce courant. */
    private function visiteur(): void
    {
        $this->app['auth']->forgetGuards();
        Tenant::flush();
    }

    /** Un hôtel avec une chambre équipée d'un support. @return array{0:Business,1:HotelRoom,2:Stand} */
    private function hotel(string $compte, string $nom, int $standIndex, string $chambre = '101'): array
    {
        $this->compte($compte);
        $b = app(BusinessService::class)->create(Tenant::account(), ['name' => $nom, 'type' => 'hotel', 'currency' => 'HTG']);
        $room = HotelRoom::allTenants()->create(['tenant_id' => $b->id, 'number' => $chambre, 'is_active' => true]);
        $stand = $this->stand($standIndex);
        $r = app(HotelRoomSupportService::class)->attach($b->id, $room->id, StandScratch::payload($stand->public_id, $this->secrets[$stand->public_id]));
        $this->assertSame('ok', $r['result']);

        return [$b, $room, $stand->fresh()];
    }

    private function employe(Business $b, string $role, ?string $equipe, string $pin, string $nom = 'Marie'): Staff
    {
        return Staff::create([
            'tenant_id' => $b->id, 'name' => $nom, 'role' => $role, 'hotel_team' => $equipe,
            'pin_hash' => StaffPinService::hashPin($pin), 'is_active' => true,
        ]);
    }

    /** Se met à la place de l'employé : compte de l'hôtel + code personnel. */
    private function personnel(string $compte, string $pin): void
    {
        $this->compte($compte);
        $this->post(route('tagtoa.hotel.board.login'), ['pin' => $pin])->assertRedirect();
    }

    private function jeton(Stand $stand): string
    {
        return HotelPortalToken::issue($stand->public_id);
    }

    /** Ouvre une conversation par le chemin public. @return array{0:HotelThread,1:string} [conversation, secret] */
    private function ouvrir(Stand $stand, string $texte = 'Bonjour, une question'): array
    {
        $this->visiteur();
        $loc = $this->post(route('tagtoa.hotel.chat.start', $stand->public_id), [
            'body' => $texte, 'client_uuid' => (string) Str::uuid(), 'tk' => $this->jeton($stand),
        ])->assertRedirect()->headers->get('Location');
        preg_match('#/h/chat/(HC-[A-Z0-9]{8})/([a-f0-9]{32})#', $loc, $m);
        $this->assertNotEmpty($m, "Redirection inattendue : $loc");

        return [HotelThread::allTenants()->where('reference', $m[1])->firstOrFail(), $m[2]];
    }

    private function envoyer(HotelThread $t, string $secret, string $texte, ?string $uuid = null)
    {
        return $this->postJson(route('tagtoa.hotel.chat.send', [$t->reference, $secret]), ['body' => $texte, 'client_uuid' => $uuid ?? (string) Str::uuid()]);
    }

    private function lire(HotelThread $t, string $secret, int $since = 0)
    {
        return $this->getJson(route('tagtoa.hotel.chat.feed', [$t->reference, $secret]).'?since='.$since);
    }

    /** La configuration que la page injecte à son script (messages compris), relue comme le navigateur la lira. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.HC = (\{.*\});<\/script>/sU', $html, $m), 'Configuration de la page introuvable.');

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** Une conversation créée directement (sans HTTP) pour les tests d'isolation. */
    private function conversation(Business $b, HotelRoom $room, string $texte = 'Bonjour'): array
    {
        $r = app(HotelChatService::class)->start($b->id, $room->id, $texte, (string) Str::uuid());
        $this->assertSame('ok', $r['result']);

        return [$r['thread'], $r['secret']];
    }

    /* ---------- la page de la chambre ---------- */

    public function test_the_room_page_offers_the_chat_with_its_own_single_use_token(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->visiteur();

        $html = $this->get('/h/'.$stand->public_id)->assertOk()->getContent();

        $this->assertStringContainsString(route('tagtoa.hotel.chat.start', $stand->public_id), $html);
        $this->assertMatchesRegularExpression('/name="client_uuid" value="[0-9a-f-]{36}"/', $html);
        $this->assertMatchesRegularExpression('/name="tk" value="\d+\.[a-f0-9]{16}\.[a-f0-9]{64}"/', $html);
    }

    /* ---------- ouverture ---------- */

    public function test_a_guest_opens_a_conversation_and_only_the_hash_of_the_secret_is_stored(): void
    {
        $this->fabriquer();
        [$b, $room, $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);

        [$t, $secret] = $this->ouvrir($stand, 'Une serviette de plus svp');

        $this->assertSame($b->id, $t->tenant_id);
        $this->assertSame($room->id, $t->room_id);
        $this->assertSame('open', $t->status);
        $this->assertSame(hash('sha256', $secret), $t->secret_hash);
        $this->assertStringNotContainsString($secret, json_encode(HotelThread::allTenants()->get()->toArray()).json_encode(HotelMessage::allTenants()->get()->toArray()));
        $this->assertArrayNotHasKey('secret_hash', $t->toArray(), 'Le secret ne sort jamais en JSON.');
        $m = HotelMessage::allTenants()->where('thread_id', $t->id)->sole();
        $this->assertSame('guest', $m->sender);
        $this->assertSame('Une serviette de plus svp', $m->body);
        $this->assertSame($m->id, $t->last_guest_msg_id);
    }

    public function test_opening_needs_a_valid_single_use_token(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->visiteur();
        $url = route('tagtoa.hotel.chat.start', $stand->public_id);
        $corps = fn (string $tk) => ['body' => 'Bonjour', 'client_uuid' => (string) Str::uuid(), 'tk' => $tk];

        $this->post($url, $corps('n-importe-quoi'))->assertRedirect(route('tagtoa.hotel.portal', $stand->public_id))->assertSessionHas('guest_error');
        $this->post($url, $corps(HotelPortalToken::issue('TG-999999')))->assertSessionHas('guest_error');   // jeton d'un autre support
        $this->assertSame(0, HotelThread::allTenants()->count());

        $tk = $this->jeton($stand);
        $this->post($url, $corps($tk))->assertRedirectContains('/h/chat/');
        $this->post($url, $corps($tk))->assertSessionHas('guest_error');                                     // même jeton : refusé
        $this->assertSame(1, HotelThread::allTenants()->count());
    }

    public function test_an_empty_or_malformed_opening_creates_nothing_and_keeps_the_token(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->visiteur();
        $url = route('tagtoa.hotel.chat.start', $stand->public_id);
        $tk = $this->jeton($stand);

        $this->post($url, ['body' => '   ', 'client_uuid' => (string) Str::uuid(), 'tk' => $tk])->assertSessionHasErrors('body');
        $this->post($url, ['body' => 'Bonjour', 'client_uuid' => 'pas-un-uuid', 'tk' => $tk])->assertSessionHasErrors('client_uuid');
        $this->assertSame(0, HotelThread::allTenants()->count());

        // Le jeton n'a pas été brûlé par ces refus : l'invité n'a pas à recharger la page.
        $this->post($url, ['body' => 'Bonjour', 'client_uuid' => (string) Str::uuid(), 'tk' => $tk])->assertRedirectContains('/h/chat/');
    }

    public function test_a_revoked_or_unknown_support_opens_nothing_with_the_neutral_404(): void
    {
        $this->fabriquer();
        [$b, $room, $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $tk = $this->jeton($stand);
        app(HotelRoomSupportService::class)->revoke($b->id, $room->id);
        $this->visiteur();

        $this->post(route('tagtoa.hotel.chat.start', $stand->public_id), ['body' => 'Bonjour', 'client_uuid' => (string) Str::uuid(), 'tk' => $tk])->assertNotFound();
        $this->post(route('tagtoa.hotel.chat.start', 'TG-999999'), ['body' => 'Bonjour', 'client_uuid' => (string) Str::uuid(), 'tk' => $tk])->assertNotFound();
        $this->assertSame(0, HotelThread::allTenants()->count());
    }

    public function test_a_room_cannot_flood_the_reception_with_conversations(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);

        for ($i = 0; $i < R::START_PER_STAND_HOURLY; $i++) {
            $this->ouvrir($stand);
        }
        $this->post(route('tagtoa.hotel.chat.start', $stand->public_id), ['body' => 'Encore', 'client_uuid' => (string) Str::uuid(), 'tk' => $this->jeton($stand)])
            ->assertSessionHas('guest_error');

        $this->assertSame(R::START_PER_STAND_HOURLY, HotelThread::allTenants()->count());
    }

    public function test_two_guests_of_the_same_room_never_see_each_others_conversation(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);

        [$t1, $s1] = $this->ouvrir($stand, 'Premier invité — secret');
        [$t2, $s2] = $this->ouvrir($stand, 'Deuxième invité');

        $this->assertNotSame($t1->reference, $t2->reference);
        $this->assertNotSame($s1, $s2);
        $corps = $this->lire($t2, $s2)->assertOk()->json('messages');
        $this->assertCount(1, $corps);
        $this->assertSame('Deuxième invité', $corps[0]['body']);
        $this->lire($t2, $s1)->assertNotFound();   // le secret de l'un n'ouvre pas la conversation de l'autre
    }

    /* ---------- la page de conversation ---------- */

    public function test_the_guest_page_shows_the_conversation_without_any_staff_identity_and_is_never_cached(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321', 'Marie Dupont');
        [$t, $secret] = $this->ouvrir($stand, 'Pouvez-vous réserver un taxi ?');
        $this->personnel('c-a', '4321');
        $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Bien sûr, pour quelle heure ?', 'client_uuid' => (string) Str::uuid()])->assertOk();
        $this->visiteur();

        $r = $this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]))->assertOk()
            ->assertSee('Hôtel Alpha')->assertSee('Chambre 101')
            ->assertDontSee('Marie Dupont')->assertDontSee('Dupont');
        $this->assertSame(['Pouvez-vous réserver un taxi ?', 'Bien sûr, pour quelle heure ?'], array_column($this->config($r->getContent())['messages'], 'body'));
        $this->assertStringNotContainsString('Dupont', $r->getContent());
        $r->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_every_unavailable_conversation_gets_the_same_neutral_404(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);

        $mauvais = [
            [$t->reference, str_repeat('0', 32)],        // mauvais secret
            ['HC-AAAAAAAA', $secret],                    // référence inconnue
            [$t->reference, 'x'],                        // forme invalide
            [str_repeat('A', 40), $secret],              // trop long
        ];
        $pages = [];
        foreach ($mauvais as [$ref, $sec]) {
            $pages[] = $this->get('/h/chat/'.$ref.'/'.$sec)->assertNotFound()->getContent();
            $this->getJson('/h/chat/'.$ref.'/'.$sec.'/feed')->assertNotFound()->assertExactJson(['error' => 'gone']);
            $this->postJson('/h/chat/'.$ref.'/'.$sec.'/send', ['body' => 'x', 'client_uuid' => (string) Str::uuid()])->assertNotFound();
        }
        $this->assertCount(1, array_unique($pages), 'Aucune page ne doit dire pourquoi.');

        // Expirée : plus de GUEST_DAYS sans activité.
        $t->forceFill(['last_message_at' => now()->subDays(R::GUEST_DAYS + 1)])->save();
        $this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]))->assertNotFound();
        $this->lire($t, $secret)->assertNotFound();
        $this->envoyer($t, $secret, 'Encore là ?')->assertNotFound();
    }

    public function test_a_message_never_injects_html_or_breaks_out_of_the_page_script(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        $piege = '</script><script>alert(1)</script><img src=x onerror=alert(2)>';
        [$t, $secret] = $this->ouvrir($stand, $piege);

        $page = $this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $page);
        $this->assertStringNotContainsString('<img src=x', $page);
        $this->assertStringContainsString('\u003C', $page);

        $this->personnel('c-a', '4321');
        $ecran = $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $ecran);
        $this->assertStringNotContainsString('<img src=x', $ecran);
        $liste = $this->get(route('tagtoa.hotel.board.messages'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $liste);
    }

    /* ---------- envoi ---------- */

    public function test_sending_the_same_message_twice_creates_it_once(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);
        $uuid = (string) Str::uuid();

        $a = $this->envoyer($t, $secret, 'Mon message', $uuid)->assertOk()->json('message');
        $b = $this->envoyer($t, $secret, 'Mon message', $uuid)->assertOk()->json('message');

        $this->assertSame($a['id'], $b['id'], 'Un renvoi rend le même message.');
        $this->assertSame(2, HotelMessage::allTenants()->where('thread_id', $t->id)->count());   // l'ouverture + ce message
        $this->assertSame(2, $t->fresh()->guest_msg_count, 'Un renvoi ne consomme pas le plafond.');
    }

    public function test_a_replay_with_the_same_id_but_another_text_returns_the_first_never_a_second_message(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);
        $uuid = (string) Str::uuid();

        $this->envoyer($t, $secret, 'Texte d\'origine', $uuid)->assertOk();
        $rep = $this->envoyer($t, $secret, 'Texte modifié', $uuid)->assertOk()->json('message');

        $this->assertSame('Texte d\'origine', $rep['body']);
        $this->assertSame(2, HotelMessage::allTenants()->where('thread_id', $t->id)->count());
    }

    public function test_message_text_is_validated_and_bounded(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);

        $this->postJson(route('tagtoa.hotel.chat.send', [$t->reference, $secret]), ['body' => '', 'client_uuid' => (string) Str::uuid()])->assertStatus(422);
        $this->postJson(route('tagtoa.hotel.chat.send', [$t->reference, $secret]), ['body' => 'x', 'client_uuid' => 'pas-un-uuid'])->assertStatus(422);
        $this->postJson(route('tagtoa.hotel.chat.send', [$t->reference, $secret]), ['body' => str_repeat('a', 1001), 'client_uuid' => (string) Str::uuid()])->assertStatus(422);
        $this->postJson(route('tagtoa.hotel.chat.send', [$t->reference, $secret]), ['body' => "\u{202E}\x00\x07", 'client_uuid' => (string) Str::uuid()])
            ->assertStatus(422)->assertJson(['error' => 'invalid']);   // rien de lisible une fois nettoyé

        $long = $this->envoyer($t, $secret, str_repeat('é', 700))->assertOk()->json('message.body');
        $this->assertSame(R::BODY_MAX, mb_strlen($long));
        $this->assertSame(2, HotelMessage::allTenants()->where('thread_id', $t->id)->count());
    }

    public function test_a_closed_conversation_refuses_new_messages_but_acknowledges_a_replay(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t, $secret] = $this->ouvrir($stand);
        $uuid = (string) Str::uuid();
        $this->envoyer($t, $secret, 'Reçu avant la clôture', $uuid)->assertOk();

        $this->personnel('c-a', '4321');
        $this->post(route('tagtoa.hotel.board.thread.close', $t->id))->assertRedirect(route('tagtoa.hotel.board.messages'));
        $this->visiteur();

        $this->envoyer($t, $secret, 'Trop tard')->assertStatus(409)->assertJson(['error' => 'closed']);
        // L'appareil qui n'avait pas reçu l'accusé renvoie son message : il doit pouvoir le marquer « envoyé ».
        $this->envoyer($t, $secret, 'Reçu avant la clôture', $uuid)->assertOk();
        $cfg = $this->config($this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]))->assertOk()->getContent());
        $this->assertTrue($cfg['closed']);
        $this->assertContains('Reçu avant la clôture', array_column($cfg['messages'], 'body'));
        $this->assertTrue($this->lire($t, $secret)->json('closed'));
    }

    public function test_a_conversation_has_a_ceiling_of_guest_messages(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);
        $t->forceFill(['guest_msg_count' => R::GUEST_MSG_MAX])->save();

        $this->envoyer($t, $secret, 'Un de plus')->assertStatus(422)->assertJson(['error' => 'full']);
    }

    public function test_messages_are_limited_per_conversation_not_per_address(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t1, $s1] = $this->ouvrir($stand);
        [$t2, $s2] = $this->ouvrir($stand);

        for ($i = 0; $i < R::MSG_PER_THREAD_HOURLY; $i++) {
            RateLimiter::hit('hotel-chat-msg:thread:'.$t1->id, 3600);
        }

        $this->envoyer($t1, $s1, 'Trop')->assertStatus(429)->assertHeader('Retry-After');
        $this->envoyer($t2, $s2, 'Autre invité, même Wi-Fi')->assertOk();   // un voisin bavard ne coupe pas l'autre chambre
    }

    public function test_a_replayed_message_does_not_use_up_the_conversation_ceiling(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);
        $uuid = (string) Str::uuid();

        for ($i = 0; $i < 4; $i++) {
            $this->envoyer($t, $secret, 'Même message', $uuid)->assertOk();
        }

        $this->assertSame(1, RateLimiter::attempts('hotel-chat-msg:thread:'.$t->id), 'Quatre envois du même message = un seul décompte.');
        $this->assertSame(1, RateLimiter::attempts('hotel-chat-msg:tenant:'.$t->tenant_id));
    }

    public function test_writing_does_not_mark_the_receptions_reply_as_read(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t, $secret] = $this->ouvrir($stand);
        $this->personnel('c-a', '4321');
        $reponse = $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Bienvenue', 'client_uuid' => (string) Str::uuid()])->json('message.id');

        // L'invité était hors ligne : sa file se vide et envoie un message APRÈS la réponse, sans l'avoir chargée.
        $this->visiteur();
        $this->envoyer($t, $secret, 'Message écrit hors ligne')->assertOk();

        $this->assertLessThan($reponse, $t->fresh()->guest_seen_id, 'Écrire n\'est pas lire : la réponse n\'est pas « lue ».');
        $this->personnel('c-a', '4321');
        $this->assertLessThan($reponse, $this->getJson(route('tagtoa.hotel.board.thread.feed', $t->id))->json('seen'));
    }

    public function test_reading_is_limited_per_conversation(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);
        for ($i = 0; $i < 90; $i++) {
            RateLimiter::hit('hotel-chat-feed:'.$t->id, 60);
        }

        $this->lire($t, $secret)->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_a_conversation_survives_a_replaced_support_but_not_a_deactivated_room(): void
    {
        $this->fabriquer();
        [$b, $room, $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);

        app(HotelRoomSupportService::class)->revoke($b->id, $room->id);   // le support disparaît pendant le séjour
        $this->visiteur();
        $this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]))->assertOk();
        $this->envoyer($t, $secret, 'Toujours là')->assertOk();

        HotelRoom::allTenants()->whereKey($room->id)->update(['is_active' => false]);
        $this->envoyer($t, $secret, 'Chambre désactivée')->assertNotFound();
    }

    /* ---------- lecture, « lu », non-lus ---------- */

    public function test_the_feed_returns_only_newer_messages_and_hides_staff_identity(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321', 'Marie Dupont');
        [$t, $secret] = $this->ouvrir($stand, 'Premier');
        $deux = $this->envoyer($t, $secret, 'Deuxième')->json('message.id');
        $this->personnel('c-a', '4321');
        $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Réponse', 'client_uuid' => (string) Str::uuid()])->assertOk();
        $this->visiteur();

        $tous = $this->lire($t, $secret)->assertOk();
        $this->assertSame(['Premier', 'Deuxième', 'Réponse'], array_column($tous->json('messages'), 'body'));
        $this->assertSame(['guest', 'guest', 'staff'], array_column($tous->json('messages'), 'from'));
        $this->assertStringNotContainsString('Dupont', $tous->getContent());
        $this->assertStringNotContainsString('staff_id', $tous->getContent());
        $this->assertStringNotContainsString('tenant_id', $tous->getContent());

        $this->assertSame(['Réponse'], array_column($this->lire($t, $secret, $deux)->json('messages'), 'body'));
        $this->assertSame([], $this->lire($t, $secret, 999999)->json('messages'));
        foreach (['-5', 'abc', '1e9', '9999999999999999999999'] as $curseur) {
            $this->lire($t, $secret, 0)->assertOk();
            $this->getJson(route('tagtoa.hotel.chat.feed', [$t->reference, $secret]).'?since='.$curseur)->assertOk();
        }
        $this->assertNotEmpty($tous->json('csrf'), 'Le flux rend un jeton frais : un appareil resté hors ligne peut renvoyer sa file.');
    }

    public function test_read_receipts_follow_what_each_side_has_loaded(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t, $secret] = $this->ouvrir($stand);
        $premier = HotelMessage::allTenants()->where('thread_id', $t->id)->value('id');

        $this->assertSame(0, $this->lire($t, $secret)->json('seen'), 'La réception n\'a encore rien chargé.');

        $this->personnel('c-a', '4321');
        $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertOk();           // ouvrir la conversation = lire
        $this->visiteur();
        $this->assertSame($premier, $this->lire($t, $secret)->json('seen'), 'Son message est lu.');

        $this->personnel('c-a', '4321');
        $r = $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Oui ?', 'client_uuid' => (string) Str::uuid()])->json('message.id');
        $this->assertSame($premier, $this->getJson(route('tagtoa.hotel.board.thread.feed', $t->id))->json('seen'), 'L\'invité n\'a pas encore chargé la réponse.');
        $this->visiteur();
        $this->lire($t, $secret);                                                        // l'invité charge la réponse
        $this->personnel('c-a', '4321');
        $this->assertSame($r, $this->getJson(route('tagtoa.hotel.board.thread.feed', $t->id))->json('seen'));
    }

    public function test_the_read_cursor_never_goes_backwards(): void
    {
        $this->fabriquer();
        [$b, $room] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t] = $this->conversation($b, $room);
        $svc = app(HotelChatService::class);
        $t->forceFill(['staff_seen_id' => 50])->save();

        $svc->feed($t->fresh(), 'staff', 0);   // aucun message ≥ 50 : le curseur ne doit pas reculer

        $this->assertSame(50, $t->fresh()->staff_seen_id);
    }

    public function test_unread_counts_follow_the_conversations_the_reception_has_not_opened(): void
    {
        $this->fabriquer();
        [$b, $room, $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t, $secret] = $this->ouvrir($stand);
        $premier = $t->fresh()->last_guest_msg_id;

        $this->personnel('c-a', '4321');
        $this->getJson(route('tagtoa.hotel.board.alerts'))->assertOk()->assertJson(['chat_unread' => 1, 'chat_latest_id' => $premier]);

        $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertOk();
        $this->getJson(route('tagtoa.hotel.board.alerts'))->assertJson(['chat_unread' => 0, 'chat_latest_id' => $premier]);

        $this->visiteur();
        $deux = $this->envoyer($t, $secret, 'Une autre question')->json('message.id');
        $this->personnel('c-a', '4321');
        $this->getJson(route('tagtoa.hotel.board.alerts'))->assertJson(['chat_unread' => 1, 'chat_latest_id' => $deux]);

        $this->post(route('tagtoa.hotel.board.thread.close', $t->id));
        $this->getJson(route('tagtoa.hotel.board.alerts'))->assertJson(['chat_unread' => 0, 'chat_latest_id' => 0]);   // une conversation clôturée ne sonne plus
    }

    public function test_the_staff_board_links_to_the_messages_with_the_unread_count(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        $this->ouvrir($stand);

        $this->personnel('c-a', '4321');
        $this->get(route('tagtoa.hotel.board'))->assertOk()->assertSee('Messages des invités')->assertSee('1 non lu');
        $this->get(route('tagtoa.hotel.board.messages'))->assertOk()->assertSee('une question')->assertSee('Nouveau');
    }

    /* ---------- réponse de la réception ---------- */

    public function test_the_reception_replies_once_per_message_id_and_the_guest_receives_it(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $staff = $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t, $secret] = $this->ouvrir($stand);
        $this->personnel('c-a', '4321');
        $uuid = (string) Str::uuid();
        $url = route('tagtoa.hotel.board.thread.reply', $t->id);

        $a = $this->postJson($url, ['body' => 'Avec plaisir', 'client_uuid' => $uuid])->assertOk()->json('message');
        $d = $this->postJson($url, ['body' => 'Avec plaisir', 'client_uuid' => $uuid])->assertOk()->json('message');

        $this->assertSame($a['id'], $d['id']);
        $m = HotelMessage::allTenants()->whereKey($a['id'])->sole();
        $this->assertSame('staff', $m->sender);
        $this->assertSame($staff->id, $m->staff_id, 'La réponse est attribuée à la personne, en interne.');
        $this->assertSame($a['id'], $t->fresh()->last_staff_msg_id);
        $this->visiteur();
        $this->assertContains('Avec plaisir', array_column($this->lire($t, $secret)->json('messages'), 'body'));
    }

    public function test_replying_to_a_closed_conversation_is_refused(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t] = $this->ouvrir($stand);
        $this->personnel('c-a', '4321');
        $this->post(route('tagtoa.hotel.board.thread.close', $t->id));

        $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Encore ?', 'client_uuid' => (string) Str::uuid()])
            ->assertStatus(409)->assertJson(['error' => 'closed']);
    }

    public function test_closing_is_audited_once_and_idempotent(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $staff = $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t] = $this->ouvrir($stand);
        $this->personnel('c-a', '4321');

        $this->post(route('tagtoa.hotel.board.thread.close', $t->id))->assertRedirect();
        $this->post(route('tagtoa.hotel.board.thread.close', $t->id))->assertRedirect();

        $t = $t->fresh();
        $this->assertSame('closed', $t->status);
        $this->assertNotNull($t->closed_at);
        $this->assertSame($staff->id, $t->closed_by_staff_id);
        $this->assertSame(1, AuditLog::where('action', 'hotel.chat.close')->count());
    }

    /* ---------- qui a accès ---------- */

    public function test_housekeeping_and_maintenance_do_not_have_the_messaging(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'housekeeping', '1111', 'Ménage');
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'maintenance', '2222', 'Technique');
        [$t] = $this->ouvrir($stand, 'Confidentiel');

        foreach (['1111', '2222'] as $pin) {
            $this->personnel('c-a', $pin);
            $this->get(route('tagtoa.hotel.board.messages'))->assertNotFound();
            $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertNotFound();
            $this->getJson(route('tagtoa.hotel.board.thread.feed', $t->id))->assertNotFound();
            $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Moi aussi', 'client_uuid' => (string) Str::uuid()])->assertNotFound();
            $this->post(route('tagtoa.hotel.board.thread.close', $t->id))->assertNotFound();
            $this->get(route('tagtoa.hotel.board'))->assertOk()->assertDontSee('Messages des invités');
            $this->getJson(route('tagtoa.hotel.board.alerts'))->assertOk()->assertJson(['chat_unread' => 0, 'chat_latest_id' => 0]);
        }
        $this->assertSame(1, HotelMessage::allTenants()->count());
    }

    public function test_reception_manager_and_owner_all_hold_the_conversation(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '1111', 'Accueil');
        $this->employe($b, StaffAccess::ROLE_MANAGER, null, '2222', 'Gérant');
        $this->employe($b, StaffAccess::ROLE_OWNER, null, '3333', 'Patron');
        [$t] = $this->ouvrir($stand);

        foreach (['1111', '2222', '3333'] as $pin) {
            $this->personnel('c-a', $pin);
            $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertOk();
        }
    }

    public function test_the_messaging_needs_the_personal_code(): void
    {
        $this->fabriquer();
        [$b, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        [$t] = $this->ouvrir($stand);
        $this->compte('c-a');   // le compte est connecté, personne ne s'est identifié

        $this->get(route('tagtoa.hotel.board.messages'))->assertRedirect(route('tagtoa.hotel.board'));
        $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertRedirect(route('tagtoa.hotel.board'));
        $this->getJson(route('tagtoa.hotel.board.thread.feed', $t->id))->assertStatus(401)->assertJson(['error' => 'login']);
        $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'x', 'client_uuid' => (string) Str::uuid()])->assertStatus(401);
        $this->assertSame(1, HotelMessage::allTenants()->count());
    }

    public function test_another_hotel_never_sees_reads_answers_or_closes_a_conversation(): void
    {
        $this->fabriquer();
        [$a, $roomA] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->conversation($a, $roomA, 'Secret de l\'hôtel Alpha');

        [$b] = $this->hotel('c-b', 'Hôtel Bravo', 1);   // courant : Bravo
        $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        $this->personnel('c-b', '4321');

        $this->get(route('tagtoa.hotel.board.messages'))->assertOk()->assertDontSee('Secret de l\'hôtel Alpha');
        $this->get(route('tagtoa.hotel.board.thread', $t->id))->assertNotFound();
        $this->getJson(route('tagtoa.hotel.board.thread.feed', $t->id))->assertNotFound();
        $this->postJson(route('tagtoa.hotel.board.thread.reply', $t->id), ['body' => 'Intrus', 'client_uuid' => (string) Str::uuid()])->assertNotFound();
        $this->post(route('tagtoa.hotel.board.thread.close', $t->id))->assertNotFound();
        $this->getJson(route('tagtoa.hotel.board.alerts'))->assertJson(['chat_unread' => 0]);

        $this->assertSame('open', $t->fresh()->status);
        $this->assertSame(1, HotelMessage::allTenants()->where('thread_id', $t->id)->count());
    }

    public function test_the_service_refuses_a_staff_member_of_another_hotel_or_an_inactive_one(): void
    {
        $this->fabriquer();
        [$a, $roomA] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t] = $this->conversation($a, $roomA);
        [$b] = $this->hotel('c-b', 'Hôtel Bravo', 1);
        $etranger = $this->employe($b, StaffAccess::ROLE_HOTEL, 'reception', '4321');
        $inactif = $this->employe($a, StaffAccess::ROLE_HOTEL, 'reception', '5555', 'Parti');
        $inactif->forceFill(['is_active' => false])->save();
        $svc = app(HotelChatService::class);

        $this->assertSame('not_found', $svc->staffSend($a->id, $t->id, $etranger, 'Intrus', (string) Str::uuid())['result']);
        $this->assertSame('not_found', $svc->staffSend($a->id, $t->id, $inactif, 'Parti', (string) Str::uuid())['result']);
        $this->assertSame('not_found', $svc->close($a->id, $t->id, $etranger)['result']);
        $this->assertSame(0, $svc->queryFor($a->id, $etranger)->count());
        $this->assertSame(1, HotelMessage::allTenants()->count());
    }

    public function test_the_model_scope_isolates_threads_and_messages_by_hotel(): void
    {
        $this->fabriquer();
        [$a, $roomA] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        $this->conversation($a, $roomA, 'Chez Alpha');
        [$b, $roomB] = $this->hotel('c-b', 'Hôtel Bravo', 1);   // courant : Bravo
        $this->conversation($b, $roomB, 'Chez Bravo');

        $this->assertSame(1, HotelThread::count());
        $this->assertSame('Chez Bravo', HotelMessage::sole()->body);
        $this->assertSame(2, HotelThread::allTenants()->count());
    }

    /* ---------- hors ligne ---------- */

    public function test_the_service_worker_is_served_before_the_room_route_and_only_caches_the_conversation_page(): void
    {
        $r = $this->get('/h/sw.js')->assertOk();

        $this->assertStringContainsString('javascript', (string) $r->headers->get('Content-Type'));
        $r->assertHeader('Service-Worker-Allowed', '/h/')->assertHeader('X-Content-Type-Options', 'nosniff');
        $js = $r->getContent();
        $this->assertStringContainsString("req.method !== 'GET'", $js, 'Un envoi (POST) n\'est jamais intercepté.');
        $this->assertStringContainsString('HC-[A-Z0-9]{8}', $js);
        $this->assertStringNotContainsString('/feed', $js, 'La lecture des nouveaux messages ne passe jamais par le cache.');
        $this->assertStringContainsString('ca.delete(key)', $js, 'Une conversation devenue introuvable sort du cache.');
    }

    public function test_the_guest_page_carries_the_offline_outbox_and_the_resume_link(): void
    {
        $this->fabriquer();
        [, , $stand] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$t, $secret] = $this->ouvrir($stand);
        $this->visiteur();

        $html = $this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]).'?s='.$stand->public_id)->assertOk()->getContent();

        $this->assertStringContainsString('hc:out:'.$t->reference, $html);                               // la file d'envoi de CET appareil
        $this->assertStringContainsString('hc:link:'.$stand->public_id, $html);                          // retrouver sa conversation en rescannant
        $this->assertStringContainsString(route('tagtoa.hotel.chat.sw', [], false), str_replace('\/', '/', $html));
        $this->assertStringContainsString(route('tagtoa.hotel.portal', $stand->public_id), $html);       // « Retour aux services »

        // Un paramètre `s` falsifié n'écrit rien dans la page.
        $faux = $this->get(route('tagtoa.hotel.chat', [$t->reference, $secret]).'?s='.urlencode('"><script>x</script>'))->assertOk()->getContent();
        $this->assertStringNotContainsString('hc:link:"><script>', $faux);
        $this->assertStringNotContainsString('<script>x</script>', $faux);
        $this->assertNull($this->config($faux)['remember'], 'Un identifiant de support invalide n\'est jamais mémorisé.');
    }

    /* ---------- rétention ---------- */

    public function test_purge_erases_old_messages_and_keeps_recent_ones_and_the_conversation_rows(): void
    {
        $this->fabriquer();
        [$b, $room] = $this->hotel('c-a', 'Hôtel Alpha', 0);
        [$vieille] = $this->conversation($b, $room, 'Vieux message');
        [$recente] = $this->conversation($b, $room, 'Message récent');
        HotelThread::allTenants()->whereKey($vieille->id)->update(['last_message_at' => now()->subDays(R::PURGE_DAYS + 1)]);
        HotelThread::allTenants()->whereKey($recente->id)->update(['last_message_at' => now()->subDays(R::PURGE_DAYS - 1)]);

        $this->artisan('tagtoa:hotel:purge-requests')->assertExitCode(0)->expectsOutputToContain('Messagerie : 1 message(s)');

        $this->assertSame(0, HotelMessage::allTenants()->where('thread_id', $vieille->id)->count());
        $this->assertSame(1, HotelMessage::allTenants()->where('thread_id', $recente->id)->count());
        $this->assertSame(2, HotelThread::allTenants()->count(), 'La conversation reste (dates, statut) pour les statistiques.');

        $this->artisan('tagtoa:hotel:purge-requests')->expectsOutputToContain('Messagerie : 0 message(s)');   // rejouable sans effet
    }

    /* ---------- règles pures ---------- */

    public function test_message_text_is_cleaned_without_breaking_emoji(): void
    {
        $this->assertSame("a b\n\nc", R::cleanBody("  a\tb\r\n\n\n\n\nc  "));
        $this->assertSame('x', R::cleanBody("\x00\x07x\u{202E}"));
        $this->assertSame('ab', R::cleanBody("a\x00b"), 'Un octet nul au milieu du texte est retiré (trim() ne le voit qu\'aux bords).');
        $this->assertSame('👨‍👩‍👧', R::cleanBody('👨‍👩‍👧'), 'Le joint de largeur nulle des emojis composés est conservé.');
        $this->assertNull(R::cleanBody("  \n\t "));
        $this->assertNull(R::cleanBody(null));
        $this->assertNull(R::cleanBody("\xff\xfe"), 'Un texte qui n\'est pas de l\'UTF-8 valide ne passe pas.');
        $this->assertSame(R::BODY_MAX, mb_strlen((string) R::cleanBody(str_repeat('é', 900))));
        $this->assertSame('Café', R::cleanBody('Café'));
    }

    public function test_device_ids_and_cursors_are_validated(): void
    {
        $this->assertTrue(R::validUuid('123e4567-e89b-42d3-a456-426614174000'));
        foreach ([null, '', 'x', '123E4567-E89B-42D3-A456-426614174000', '123e4567e89b42d3a456426614174000', str_repeat('a', 36), "123e4567-e89b-42d3-a456-426614174000\n"] as $mauvais) {
            $this->assertFalse(R::validUuid($mauvais), var_export($mauvais, true));
        }
        $this->assertSame(0, R::cursor(null));
        $this->assertSame(0, R::cursor('-4'));
        $this->assertSame(0, R::cursor('abc'));
        $this->assertSame(12, R::cursor('12'));
        $this->assertSame(PHP_INT_MAX - 1, R::cursor('99999999999999999999'));
    }
}
