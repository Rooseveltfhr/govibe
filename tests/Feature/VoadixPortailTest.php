<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthentifieClient;
use App\Models\Abonnement;
use App\Models\Client;
use App\Models\CommandeAbonnement;
use App\Models\CommandeDomaine;
use App\Models\ComptePortail;
use App\Models\DemandeAgentIa;
use App\Models\Domaine;
use App\Models\Invoice;
use App\Models\OutboundMessage;
use App\Models\PasserellePaiement;
use App\Models\Plan;
use App\Models\Registraire;
use App\Models\TarifDomaine;
use App\Models\TauxChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Tests\Support\FauxNameCom;
use Tests\TestCase;

class VoadixPortailTest extends TestCase
{
    use RefreshDatabase;

    private const V = 'http://voadix.test';

    private const MDP = 'MotDePasse2026';

    private FauxNameCom $api;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->api = FauxNameCom::brancher();
        config(['mail.default' => 'array']);
        Mail::swap(new MailManager($this->app));
    }

    private function client(string $email = 'marie@sainteanne.ht'): Client
    {
        return Client::create(['name' => 'Boulangerie '.$email, 'type' => 'company', 'email' => $email, 'phone' => '+50937124455']);
    }

    private function compte(?Client $client = null, array $extra = []): ComptePortail
    {
        $client ??= $this->client();

        return ComptePortail::create($extra + ['client_id' => $client->id, 'nom' => 'Marie Joseph', 'email' => $client->email,
            'telephone' => '+50937124455', 'password' => self::MDP, 'email_verifie_le' => now(), 'actif' => true]);
    }

    private function domaine(Client $client, array $extra = []): Domaine
    {
        $r = Registraire::firstOrFail();
        $r->update(['environnement' => 'production', 'actif' => true, 'identifiants' => ['utilisateur' => 'x', 'jeton' => 'y']]);
        TarifDomaine::where('extension', 'com')->update(['actif' => true, 'prix_renouvellement' => 24, 'cout_renouvellement' => 21.99]);
        $d = Domaine::create($extra + ['nom' => 'sainteanne.com', 'extension' => 'com', 'client_id' => $client->id, 'registraire_id' => $r->id,
            'environnement' => 'production', 'statut' => 'actif', 'expire_le' => now()->addDays(20), 'verrouille' => true]);
        $this->api->domaines[$d->nom] = ['domainName' => $d->nom, 'locked' => true, 'expireDate' => $d->expire_le->toIso8601ZuluString()];

        return $d->refresh();
    }

    private function facture(Client $client, array $extra = []): Invoice
    {
        return Invoice::create($extra + ['reference' => 'FA-'.fake()->unique()->numerify('######'), 'client_id' => $client->id, 'subtotal' => 10,
            'total' => 10, 'devise' => 'USD', 'status' => 'sent', 'issued_date' => now(), 'due_date' => now()->addDays(10)]);
    }

    private function abonnement(Client $client, string $service = 'hebergement'): Abonnement
    {
        $plan = Plan::create(['slug' => 'p-'.$service, 'service' => $service, 'nom' => 'Départ '.$service, 'prix_mensuel' => 10, 'devise' => 'USD',
            'actif' => true, 'traductions' => ['en' => ['nom' => 'Starter '.$service]]]);

        return Abonnement::create(['reference' => Abonnement::genererReference(), 'client_id' => $client->id, 'plan_id' => $plan->id,
            'service' => $service, 'plan_nom' => $plan->nom, 'statut' => 'actif', 'cycle' => 'mensuel', 'prix_unitaire' => 10, 'devise' => 'USD',
            'tca_taux' => 0, 'date_debut' => now(), 'periode_debut' => now(), 'periode_fin' => now()->addMonth()]);
    }

    /** Le dernier courriel réellement composé, avec ses liens. */
    private function dernierCourriel(): Email
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    }

    private function lienDuCourriel(): string
    {
        preg_match('/href="([^"]+)"/', $this->dernierCourriel()->getHtmlBody(), $m);

        return html_entity_decode($m[1]);
    }

    private function inscrire(string $prefixe = '', string $email = 'marie@sainteanne.ht')
    {
        return $this->post(self::V.$prefixe.'/account/register', ['nom' => 'Marie Joseph', 'email' => $email,
            'password' => self::MDP, 'password_confirmation' => self::MDP]);
    }

    // ── Compte ───────────────────────────────────────────

    public function test_un_client_s_inscrit_et_confirme_son_adresse_en_espagnol(): void
    {
        CommandeAbonnement::create(['reference' => 'CM-1', 'service' => 'hebergement', 'plan_nom' => 'Départ', 'cycle' => 'mensuel', 'prix_unitaire' => 10,
            'tca_taux' => 0, 'montant_ttc' => 10, 'devise' => 'USD', 'devise_paiement' => 'USD', 'montant_a_payer' => 10, 'nom_complet' => 'Marie Joseph',
            'email' => 'Marie@SainteAnne.ht', 'whatsapp' => '1', 'mode_paiement' => 'manuel', 'statut' => 'nouvelle']);

        $this->inscrire('/es')->assertRedirect(self::V.'/es/account/verify');
        $this->get(self::V.'/es/account')->assertRedirect(self::V.'/es/account/verify');
        $this->get(self::V.'/es/account/verify')->assertOk()->assertSee('Revise su correo');

        $this->assertSame('Confirme su correo electrónico', $this->dernierCourriel()->getSubject());
        $this->assertSame('VOADIX', $this->dernierCourriel()->getFrom()[0]->getName());
        $lien = $this->lienDuCourriel();
        $this->assertStringStartsWith(self::V.'/es/account/verify/', $lien);

        $this->get($lien)->assertRedirect(self::V.'/es/account');
        $this->get(self::V.'/es/account')->assertOk()->assertSee('Hola, Marie Joseph')->assertSee('CM-1');
        $this->get($lien)->assertRedirect(self::V.'/es/account');
    }

    public function test_les_liens_d_acces_ne_restent_pas_dans_le_journal(): void
    {
        $this->inscrire();
        $jeton = ComptePortail::sole()->jeton_verification;
        $this->post(self::V.'/account/logout');
        $this->post(self::V.'/account/forgot-password', ['email' => 'marie@sainteanne.ht']);
        $reset = basename(parse_url($this->lienDuCourriel(), PHP_URL_PATH));

        $journal = OutboundMessage::all()->toJson();
        $this->assertSame(2, OutboundMessage::count());
        $this->assertStringNotContainsString($jeton, $journal);
        $this->assertStringNotContainsString($reset, $journal);
    }

    /** Quelqu'un s'inscrit avec l'adresse d'un tiers et attend que celui-ci clique. */
    public function test_le_clic_de_la_victime_n_ouvre_rien_a_celui_qui_a_pris_son_adresse(): void
    {
        $victime = $this->client();
        $this->facture($victime, ['abonnement_id' => $this->abonnement($victime)->id, 'reference' => 'FA-SECRET']);

        $this->inscrire();
        $lien = $this->lienDuCourriel();
        $sessionAttaquant = session()->all();

        // La victime, dans son propre navigateur.
        $this->flushSession();
        auth()->forgetGuards();
        $this->get($lien)->assertRedirect(self::V.'/account/login');
        $this->assertNull(ComptePortail::sole()->email_verifie_le);

        // Elle ne connaît pas le mot de passe : elle en choisit un autre.
        $this->post(self::V.'/account/forgot-password', ['email' => $victime->email])->assertSessionHas('succes');
        parse_str(parse_url($this->lienDuCourriel(), PHP_URL_QUERY), $q);
        $jeton = basename(parse_url($this->lienDuCourriel(), PHP_URL_PATH));
        $this->get($this->lienDuCourriel())->assertOk()->assertSee($victime->email);
        $this->post(self::V.'/account/reset-password', ['jeton' => $jeton, 'email' => $q['email'], 'password' => 'Nouveau2027', 'password_confirmation' => 'Nouveau2027'])
            ->assertRedirect(self::V.'/account/login');
        $this->assertTrue(ComptePortail::sole()->estVerifie());

        // L'attaquant a toujours sa session : elle est fermée.
        $this->flushSession();
        auth()->forgetGuards();
        $this->withSession($sessionAttaquant)->get(self::V.'/account/invoices')->assertRedirect(self::V.'/account/login')
            ->assertSessionHasErrors(['email' => 'Your password has changed. Log in again.']);
        $this->post(self::V.'/account/login', ['email' => $victime->email, 'password' => self::MDP])->assertSessionHasErrors('email');

        $this->post(self::V.'/account/login', ['email' => $victime->email, 'password' => 'Nouveau2027'])->assertRedirect();
        $this->get(self::V.'/account/invoices')->assertOk()->assertSee('FA-SECRET');
    }

    /** Une session sans empreinte, laissée par le cookie « rester connecté ». */
    public function test_une_session_sans_empreinte_est_fermee(): void
    {
        $c = $this->compte();
        $this->withSession([auth('client')->getName() => $c->id])->get(self::V.'/account/invoices')
            ->assertRedirect(self::V.'/account/login');
        $this->assertGuest('client');
    }

    public function test_le_cookie_rester_connecte_ne_survit_pas_au_nouveau_mot_de_passe(): void
    {
        $c = $this->compte();
        $reponse = $this->post(self::V.'/account/login', ['email' => $c->email, 'password' => self::MDP, 'memoire' => '1']);
        $nom = auth('client')->getRecallerName();
        $cookie = $reponse->getCookie($nom)->getValue();
        $revenir = function () use ($nom, $cookie) {
            $this->flushSession();
            auth()->forgetGuards();

            return $this->withCookie($nom, $cookie);
        };

        // Rétablie par une page ouverte à tous, puis utilisée après le changement.
        $revenir()->get(self::V.'/account/verify')->assertRedirect(self::V.'/account');
        $session = session()->all();
        $this->assertNotNull(session(AuthentifieClient::EMPREINTE));
        $c->refresh()->forceFill(['password' => 'Nouveau2027', 'remember_token' => 'autre'])->save();

        $this->flushSession();
        auth()->forgetGuards();
        $this->withSession($session)->get(self::V.'/account/invoices')->assertRedirect(self::V.'/account/login');
        $revenir()->get(self::V.'/account/invoices')->assertRedirect(self::V.'/account/login');
    }

    public function test_un_hote_invente_ne_detourne_pas_le_lien_de_mot_de_passe(): void
    {
        config(['app.url' => 'https://govibeht.com']);
        $this->compte();
        $this->post('http://evil.example/portail/mot-de-passe-oublie', ['email' => 'marie@sainteanne.ht']);
        $this->assertStringStartsWith('https://govibeht.com/portail/nouveau-mot-de-passe/', $this->lienDuCourriel());
    }

    public function test_le_courriel_de_confirmation_ne_porte_pas_le_texte_d_un_inconnu(): void
    {
        $this->post(self::V.'/account/register', ['nom' => 'Pay now at www.evil.example', 'email' => 'cible@exemple.ht',
            'password' => self::MDP, 'password_confirmation' => self::MDP]);
        $this->assertStringNotContainsString('evil', $this->dernierCourriel()->toString());
    }

    public function test_un_numero_saisi_ne_donne_pas_la_formation_d_un_tiers(): void
    {
        $this->compte();
        DB::enableQueryLog();
        $this->post(self::V.'/account/login', ['email' => 'marie@sainteanne.ht', 'password' => self::MDP])->assertRedirect(self::V.'/account');
        $this->assertStringNotContainsString('inscriptions_session', json_encode(DB::getQueryLog()));
    }

    public function test_le_lien_de_mot_de_passe_marche_aussi_en_etant_connecte(): void
    {
        $c = $this->compte();
        $this->post(self::V.'/account/forgot-password', ['email' => $c->email]);
        $lien = $this->lienDuCourriel();
        $this->post(self::V.'/account/login', ['email' => $c->email, 'password' => self::MDP]);
        $this->get($lien)->assertOk();
        $this->post(self::V.'/account/reset-password', ['jeton' => basename(parse_url($lien, PHP_URL_PATH)), 'email' => $c->email,
            'password' => 'Nouveau2027', 'password_confirmation' => 'Nouveau2027'])->assertRedirect(self::V.'/account/login');
        $this->assertGuest('client');
    }

    public function test_les_factures_saisies_dans_l_erp_sont_en_gourdes(): void
    {
        $c = $this->client();
        $manuelle = $this->facture($c, ['reference' => 'INV-2026-A']);
        $abonnement = $this->facture($c, ['reference' => 'INV-2026-B', 'abonnement_id' => $this->abonnement($c)->id]);
        (require database_path('migrations/2026_12_25_000002_fix_devise_factures_manuelles.php'))->up();
        $this->assertSame(['HTG', 'USD'], [$manuelle->refresh()->devise, $abonnement->refresh()->devise]);

        $this->withoutMiddleware()->post('http://localhost'.route('erp.invoices.store', [], false), ['client_id' => $c->id,
            'due_date' => now()->addDays(5)->toDateString(), 'items' => [['description' => 'Site', 'quantity' => 1, 'unit_price' => 5000]]]);
        $this->assertSame('HTG', Invoice::latest('id')->first()->devise);
    }

    public function test_mot_de_passe_oublie_ne_dit_pas_si_le_compte_existe(): void
    {
        $this->compte();
        $this->compte($this->client('ferme@exemple.ht'), ['actif' => false]);
        $message = 'If an account exists for this address, a link is on its way. Check your spam folder too.';

        foreach (['personne@exemple.ht' => 0, 'ferme@exemple.ht' => 0, 'marie@sainteanne.ht' => 1] as $email => $envois) {
            $this->post(self::V.'/account/forgot-password', ['email' => $email])->assertSessionHas('succes', $message)->assertSessionHasNoErrors();
            $this->assertSame($envois, OutboundMessage::where('recipient', $email)->count());
        }

        $nouveau = fn ($jeton) => $this->post(self::V.'/account/reset-password', ['jeton' => $jeton, 'email' => 'marie@sainteanne.ht',
            'password' => 'Nouveau2027', 'password_confirmation' => 'Nouveau2027']);
        $jeton = basename(parse_url($this->lienDuCourriel(), PHP_URL_PATH));
        $nouveau('faux')->assertRedirect(self::V.'/account/forgot-password')->assertSessionHasErrors('email');
        $this->travel(61)->minutes();
        $nouveau($jeton)->assertSessionHasErrors(['email' => 'This link no longer works. Ask for a new one.']);
    }

    public function test_les_erreurs_de_compte_sont_dans_la_langue_du_site(): void
    {
        $this->compte();
        $envoi = ['nom' => 'M', 'email' => 'autre@exemple.ht'];
        $regle = 'Choose at least 8 characters, with a letter and a number.';

        foreach (['court1', 'seulementdeslettres', '1234567890'] as $faible) {
            $this->post(self::V.'/account/register', $envoi + ['password' => $faible, 'password_confirmation' => $faible])
                ->assertSessionHasErrors(['password' => $regle]);
        }
        $this->post(self::V.'/account/register', $envoi + ['password' => self::MDP, 'password_confirmation' => 'x'])
            ->assertSessionHasErrors(['password' => 'The two passwords do not match.']);
        $this->travel(11)->minutes();
        $this->inscrire()->assertSessionHasErrors(['email' => 'An account already exists for this address. Log in.']);
        $this->post(self::V.'/es/account/login', ['email' => 'marie@sainteanne.ht', 'password' => 'non'])
            ->assertSessionHasErrors(['email' => 'Correo o contraseña incorrectos.']);
        $this->post(self::V.'/account/login', ['email' => ['x'], 'password' => 'non'])->assertSessionHasErrors('email');
    }

    public function test_la_connexion_mene_a_la_page_demandee(): void
    {
        $c = $this->client();
        $this->compte($c);
        $adresse = self::V.'/fr/account/domains/'.$this->domaine($c)->uuid;

        $this->get($adresse)->assertRedirect(self::V.'/fr/account/login');
        $this->post(self::V.'/fr/account/login', ['email' => $c->email, 'password' => self::MDP])->assertRedirect($adresse);
        // Déjà connecté : la page de connexion renvoie à l'espace client.
        $this->get(self::V.'/fr/account/login')->assertRedirect(self::V.'/fr/account');
    }

    public function test_une_commande_passee_sans_se_connecter_apparait_a_la_visite_suivante(): void
    {
        $this->compte();
        CommandeAbonnement::create(['reference' => 'CM-2', 'service' => 'vps', 'plan_nom' => 'VPS', 'cycle' => 'mensuel', 'prix_unitaire' => 10,
            'tca_taux' => 0, 'montant_ttc' => 10, 'devise' => 'USD', 'devise_paiement' => 'USD', 'montant_a_payer' => 10, 'nom_complet' => 'M',
            'email' => 'marie@sainteanne.ht', 'whatsapp' => '1', 'mode_paiement' => 'manuel', 'statut' => 'nouvelle']);
        $this->post(self::V.'/account/login', ['email' => 'marie@sainteanne.ht', 'password' => self::MDP]);
        $this->get(self::V.'/account/services')->assertSee('CM-2');
    }

    // ── Données ──────────────────────────────────────────

    public function test_l_espace_voadix_ne_montre_que_les_services_voadix_du_client(): void
    {
        $c = $this->client();
        $autre = $this->client('autre@exemple.ht');
        $this->facture($c, ['abonnement_id' => $this->abonnement($c)->id, 'reference' => 'FA-HEB', 'total' => 12.5]);
        $this->facture($c, ['reference' => 'FA-FORMATION', 'devise' => 'HTG', 'total' => 5000]);
        $this->facture($c, ['reference' => 'FA-BROUILLON', 'abonnement_id' => Abonnement::sole()->id, 'status' => 'draft']);
        $this->facture($autre, ['reference' => 'FA-AUTRE']);
        $d = $this->domaine($c);
        $autreDomaine = $this->domaine($autre, ['nom' => 'autre.com']);
        DemandeAgentIa::create(['reference' => 'AI-1', 'client_id' => $c->id, 'agent_nom' => 'Agent IA', 'entreprise' => 'B', 'responsable' => 'M',
            'email' => $c->email, 'telephone' => '1', 'statut' => 'actif', 'statut_paiement' => 'recu', 'devise' => 'USD']);
        $this->actingAs($this->compte($c), 'client');

        $this->get(self::V.'/account')->assertOk()->assertSee('Starter hebergement')->assertSee('Web hosting')->assertSee('12.50 USD')
            ->assertSee($d->nom)->assertDontSee('AI-1')->assertDontSee('FA-FORMATION')->assertDontSee('HTG')->assertDontSee('autre.com');
        $this->get(self::V.'/account/invoices')->assertSee('FA-HEB')->assertSee('Pay the invoice')
            ->assertDontSee('FA-FORMATION')->assertDontSee('FA-BROUILLON')->assertDontSee('FA-AUTRE');
        $this->get(self::V.'/account/domains/'.$autreDomaine->uuid)->assertNotFound();
        $this->get(self::V.'/account/domains/'.$autreDomaine->uuid.'/renew')->assertNotFound();
        $this->post(self::V.'/account/domains/'.$autreDomaine->uuid.'/transfer-out', ['mot_de_passe' => self::MDP])->assertNotFound();

        // GOVIBE garde la vue complète, avec un total par devise.
        $this->get('http://localhost/portail')->assertSee('AI-1')->assertSee('FA-FORMATION')->assertDontSee('FA-BROUILLON')
            ->assertSee('5 000,00 HTG')->assertSee('12,50 USD');
    }

    public function test_toutes_les_pages_du_compte_repondent_en_trois_langues(): void
    {
        $c = $this->client();
        $this->facture($c, ['abonnement_id' => $this->abonnement($c)->id]);
        $d = $this->domaine($c);

        foreach (['' => 'en', '/fr' => 'fr', '/es' => 'es'] as $prefixe => $langue) {
            $verifier = function (string $chemin) use ($prefixe, $langue) {
                $html = $this->get(self::V.$prefixe.'/account'.$chemin)->assertOk()->assertHeader('X-Frame-Options', 'DENY')
                    ->assertSee('<html lang="'.$langue.'">', false)->assertSee('noindex')->getContent();
                [$haut, $pied] = explode('<footer', $html);
                $this->assertStringNotContainsString('GOVIBE', $haut);
                $this->assertStringNotContainsString('voadix.', strip_tags(preg_replace('#<script.*?</script>#s', '', $haut)), $chemin);
            };
            auth('client')->logout();
            array_map($verifier, ['/login', '/register', '/forgot-password', '/reset-password/abc?email=a@b.c']);
            $this->actingAs(ComptePortail::first() ?? $this->compte($c), 'client');
            array_map($verifier, ['', '/services', '/invoices', '/domains', "/domains/{$d->uuid}", "/domains/{$d->uuid}/renew"]);
        }

        // Un compte vide n'affiche pas une page vide.
        $this->flushSession();
        $this->actingAs($this->compte($this->client('nouveau@exemple.ht')), 'client');
        $this->get(self::V.'/account')->assertSee('No service on this account yet.')->assertSee('Nothing to pay');
    }

    // ── Domaines ─────────────────────────────────────────

    public function test_le_client_gere_son_domaine_en_anglais(): void
    {
        $c = $this->client();
        $d = $this->domaine($c);
        $this->actingAs($this->compte($c), 'client');
        $base = self::V.'/account/domains/'.$d->uuid;

        $this->post($base.'/dns', ['type' => 'A', 'hote' => '@', 'valeur' => 'pas-une-ip', 'ttl' => 300])
            ->assertSessionHasErrors(['valeur' => 'An A record needs an IPv4 address, for example 203.0.113.10.']);
        $this->post($base.'/dns', ['type' => 'A', 'hote' => '@', 'valeur' => '203.0.113.10', 'ttl' => 300])
            ->assertRedirect($base)->assertSessionHas('succes', 'Record added. It becomes visible everywhere within minutes to a few hours.');
        $this->get($base)->assertSee('203.0.113.10');
        $this->post($base.'/nameservers', ['serveurs' => 'ns1.exemple.com'])->assertSessionHasErrors(['serveurs' => 'Enter at least two nameservers.']);
        $this->post($base.'/transfer-out', ['mot_de_passe' => 'faux'])->assertSessionHasErrors(['mot_de_passe' => 'Wrong password.']);
        $this->post($base.'/transfer-out', ['mot_de_passe' => self::MDP])->assertRedirect($base)->assertSessionHas('code_depart');
        $this->post($base.'/lock')->assertSessionHas('succes', 'Domain locked: nobody can move it.');
    }

    public function test_un_renouvellement_depuis_voadix_garde_sa_langue(): void
    {
        TauxChange::create(['devise_source' => 'USD', 'devise_cible' => 'HTG', 'taux' => 132, 'applique_depuis' => now()]);
        PasserellePaiement::where('code', 'natcash')->update(['actif' => true, 'devises_supportees' => json_encode(['HTG'])]);
        $c = $this->client();
        $d = $this->domaine($c);
        $this->actingAs($this->compte($c), 'client');
        $page = self::V.'/es/account/domains/'.$d->uuid.'/renew';

        $this->get($page)->assertOk()->assertSee('Renovar sainteanne.com');
        $this->post($page, [])->assertSessionHasErrors(['moyen_paiement' => 'Elija cómo quiere pagar.']);
        $envoi = ['moyen_paiement' => 'natcash', 'preuve' => UploadedFile::fake()->image('r.jpg')];
        $this->post($page, $envoi)->assertSessionHasNoErrors()->assertRedirect(self::V.'/es/account/domains');

        $commande = CommandeDomaine::sole();
        $this->assertSame(['voadix', 'es', 'renouvellement'], [$commande->marque, $commande->langue, $commande->type]);
        $this->get(self::V.'/es/account/domains')->assertSee('Pago pendiente')->assertSee($commande->reference);
        $this->get($page)->assertRedirect(self::V.'/es/account/domains/'.$d->uuid)
            ->assertSessionHasErrors(['renouvellement' => 'Ya hay una renovación en curso para este dominio.']);
    }

    // ── GOVIBE profite des mêmes corrections ─────────────

    public function test_govibe_envoie_aussi_la_confirmation_et_le_mot_de_passe_oublie(): void
    {
        $this->post('/portail/inscription', ['nom' => 'Marie Joseph', 'email' => 'marie@sainteanne.ht',
            'password' => self::MDP, 'password_confirmation' => self::MDP])->assertRedirect(route('portail.verification.attente'));
        $this->get('/portail/verification')->assertOk()->assertSee('Renvoyer le message');
        $this->post('/portail/verification')->assertSessionHas('succes');
        $this->assertSame(2, OutboundMessage::count());
        $this->assertStringContainsString('/portail/verification/', $this->lienDuCourriel());
        $this->get($this->lienDuCourriel())->assertRedirect(route('portail.tableau-bord'));
        $this->post('/portail/deconnexion');

        $this->get('/portail/mot-de-passe-oublie')->assertOk();
        $this->post('/portail/mot-de-passe-oublie', ['email' => 'marie@sainteanne.ht'])->assertSessionHas('succes');
        $this->get($this->lienDuCourriel())->assertOk()->assertSee('Changer le mot de passe');
    }
}
