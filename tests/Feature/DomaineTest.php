<?php

namespace Tests\Feature;

use App\Domaines\NomDomaine;
use App\Models\Client;
use App\Models\CommandeDomaine;
use App\Models\ComptePortail;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Models\Invoice;
use App\Models\OutboundMessage;
use App\Models\PasserellePaiement;
use App\Models\Registraire;
use App\Models\TarifDomaine;
use App\Models\TauxChange;
use App\Models\User;
use App\Services\Domaines\CommandesDomaine;
use App\Services\Domaines\ExecutionDomaine;
use App\Services\PaiementService;
use App\Services\RattachementServicesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FauxNameCom;
use Tests\TestCase;

class DomaineTest extends TestCase
{
    use RefreshDatabase;

    private FauxNameCom $api;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        $this->api = FauxNameCom::brancher();
    }

    private function ouvrirLaVente(array $tarif = []): TarifDomaine
    {
        Registraire::firstOrFail()->update(['environnement' => 'production', 'actif' => true,
            'identifiants' => ['utilisateur' => 'compte-api', 'jeton' => 'jeton-secret-123']]);
        TauxChange::create(['devise_source' => 'USD', 'devise_cible' => 'HTG', 'taux' => 132, 'applique_depuis' => now()]);
        PasserellePaiement::where('code', 'natcash')->update(['actif' => true, 'devises_supportees' => json_encode(['HTG'])]);

        $t = TarifDomaine::where('extension', 'com')->firstOrFail();
        $t->update(array_merge(['actif' => true, 'prix_transfert' => 24, 'cout_enregistrement' => 13.99,
            'cout_renouvellement' => 21.99, 'cout_transfert' => 13.99], $tarif));

        return $t->refresh();
    }

    private function formulaire(array $extra = []): array
    {
        return array_merge([
            'nom' => 'boulanjriayiti.com', 'type' => 'enregistrement',
            'prenom' => 'Marie', 'nom_famille' => 'Joseph', 'email' => 'marie@sainteanne.ht',
            'telephone' => '3712 4455', 'adresse' => '14, rue Capois', 'ville' => 'Port-au-Prince',
            'region' => 'Ouest', 'code_postal' => 'HT6110', 'pays' => 'HT', 'conditions' => '1',
            'moyen_paiement' => 'natcash', 'preuve' => UploadedFile::fake()->image('recu.jpg'),
        ], $extra);
    }

    private function commander(array $extra = []): CommandeDomaine
    {
        $this->post('/domaines/commande', $this->formulaire($extra))->assertSessionHasNoErrors();

        return CommandeDomaine::latest('id')->firstOrFail();
    }

    private function admin(): User
    {
        return User::firstOrCreate(['email' => 'equipe@govibeht.com'],
            ['name' => 'Équipe', 'password' => 'MotDePasse2026', 'is_admin' => true]);
    }

    private function payer(CommandeDomaine $c): CommandeDomaine
    {
        app(PaiementService::class)->approuverManuel($c->paiement, $this->admin()->id);

        return $c->refresh();
    }

    private function compte(string $email = 'marie@sainteanne.ht', ?Client $client = null): ComptePortail
    {
        $client ??= Client::whereRaw('LOWER(email) = ?', [$email])->first() ?? Client::create([
            'name' => 'Client '.$email, 'type' => 'individual', 'email' => $email, 'phone' => '+50937124455']);

        return ComptePortail::create(['client_id' => $client->id, 'nom' => 'Marie Joseph', 'email' => $email,
            'telephone' => '+50937124455', 'password' => 'MotDePasse2026', 'email_verifie_le' => now(), 'actif' => true]);
    }

    private function domaineLivre(): Domaine
    {
        $this->ouvrirLaVente();
        $this->payer($this->commander());

        return Domaine::firstOrFail();
    }

    // ── Nom de domaine ───────────────────────────────────

    public function test_un_nom_se_lit_malgre_la_saisie(): void
    {
        $e = ['com', 'com.do', 'do'];
        $this->assertSame('boutik-la.com', (string) NomDomaine::lire(' HTTPS://www.Boutik-La.com/accueil?x=1 ', $e));
        $this->assertSame('com.do', NomDomaine::lire('magazen.com.do', $e)->extension);
        $this->assertSame('kreyol', NomDomaine::libelleDepuis('Krèyol'));

        foreach (['-a.com', 'a-.com', 'xn--abc.com', 'a.b.com', '.com', 'a_b.com', str_repeat('a', 64).'.com', 'exemple.org', "a\n.com"] as $mauvais) {
            $this->assertNull(NomDomaine::lire($mauvais, $e), $mauvais);
        }
    }

    // ── Vente ────────────────────────────────────────────

    public function test_rien_n_est_en_vente_a_l_installation(): void
    {
        $this->assertCount(0, TarifDomaine::enVente());
        $this->assertEquals(24, TarifDomaine::where('extension', 'com')->value('prix_enregistrement'));
        $this->get('/domaines')->assertOk()->assertDontSee('Rechercher</button>', false);
        $this->get('/domaines/recherche?q=test')->assertOk()->assertSee('pas ouverte');
        Http::assertNothingSent();
    }

    public function test_le_mode_test_n_est_jamais_propose_au_public(): void
    {
        $this->ouvrirLaVente();
        Registraire::first()->update(['environnement' => 'test']);
        $this->assertCount(0, TarifDomaine::enVente());

        config(['domaines.vente_en_test' => true]);
        $this->assertCount(1, TarifDomaine::enVente());
    }

    public function test_une_vente_a_perte_ou_au_cout_inconnu_se_ferme(): void
    {
        foreach ([['cout_enregistrement' => 24.01], ['cout_renouvellement' => 30], ['cout_renouvellement' => null], ['prix_renouvellement' => null]] as $cas) {
            $t = $this->ouvrirLaVente($cas);
            $this->assertNotNull($t->obstacle());
            $this->assertCount(0, TarifDomaine::enVente());
            $t->update(['prix_renouvellement' => 24]);
        }
    }

    public function test_la_recherche_affiche_prix_mensuel_total_et_renouvellement(): void
    {
        $this->ouvrirLaVente();
        $this->get('/domaines')->assertOk()->assertSee('2 USD/mois')->assertSee('24 USD');
        $this->get('/domaines/recherche?q=boulanjriayiti')->assertOk()
            ->assertSee('boulanjriayiti.com')->assertSee('24 USD pour 12 mois')->assertSee('renouvellement 24 USD/an')->assertSee('Commander');

        $this->api->pris = ['okipe.com'];
        $this->get('/domaines/recherche?q=okipe.com')->assertSee('Non disponible')->assertSee('transférer');
        $this->get('/domaines/recherche?q[]=x')->assertOk();
    }

    public function test_un_nom_premium_ou_trop_cher_n_est_pas_vendu(): void
    {
        $this->ouvrirLaVente();
        $this->api->premium = true;
        $this->get('/domaines/recherche?q=lor')->assertSee('Non disponible');
        $this->api->premium = false;
        $this->api->cout = 99;
        $this->post('/domaines/commande', $this->formulaire())->assertSessionHasErrors('nom');
        $this->assertSame(0, CommandeDomaine::count());
    }

    public function test_la_recherche_est_mise_en_cache_et_plafonnee(): void
    {
        $this->ouvrirLaVente();
        $this->get('/domaines/recherche?q=kafe');
        $this->get('/domaines/recherche?q=kafe');
        Http::assertSentCount(1);

        RateLimiter::clear('domaines:recherche');
        config(['domaines.recherches_par_heure' => 1]);
        $this->get('/domaines/recherche?q=diri');
        $this->get('/domaines/recherche?q=pwa')->assertOk()->assertSee('indisponible pour le moment');
        Http::assertSentCount(2);
    }

    public function test_une_panne_du_registraire_n_affiche_pas_d_erreur_serveur(): void
    {
        $this->ouvrirLaVente();
        $this->api->pannes = ['/checkAvailability/' => 503];
        $this->get('/domaines/recherche?q=kafe')->assertOk()->assertSee('indisponible pour le moment');
        $this->post('/domaines/commande', $this->formulaire())->assertSessionHasErrors('nom');
        $this->assertSame(0, CommandeDomaine::count());
    }

    // ── Commande ─────────────────────────────────────────

    public function test_une_commande_gele_le_prix_et_n_achete_rien(): void
    {
        $this->ouvrirLaVente(['tca_taux' => 10]);
        $this->get('/domaines/commande?nom=boulanjriayiti.com')->assertOk()->assertSee('26,4 USD');
        $c = $this->commander(['prix' => 1, 'montant' => 1, 'montant_a_payer' => 1]);

        $this->assertEquals(26.40, $c->montant_ttc);
        $this->assertSame('HTG', $c->devise_paiement);
        $this->assertEquals(3484.80, (float) $c->montant_a_payer);
        $this->assertEquals($c->montant_a_payer, $c->paiement->montant);
        $this->assertSame('paiement_attente', $c->statut);
        $this->assertSame('+50937124455', $c->whatsapp);
        $this->assertSame([], $this->api->achats);
        $this->get('/domaines/merci')->assertOk()->assertSee($c->reference);

        $brut = DB::table('commandes_domaine')->first();
        $this->assertStringNotContainsString('Capois', $brut->titulaire);
    }

    public function test_la_page_merci_ne_s_ouvre_pas_sans_commande(): void
    {
        $this->get('/domaines/merci')->assertRedirect('/domaines/recherche');
        $this->get('/domaines/commande?nom=pabon')->assertRedirect();
    }

    public function test_la_saisie_est_controlee(): void
    {
        $this->ouvrirLaVente();
        foreach (['telephone' => '12', 'pays' => 'ZZ', 'email' => 'x', 'conditions' => '', 'moyen_paiement' => 'inconnu',
            'preuve' => UploadedFile::fake()->create('x.svg', 5, 'image/svg+xml'), 'adresse' => ''] as $champ => $valeur) {
            $this->post('/domaines/commande', $this->formulaire([$champ => $valeur]))->assertSessionHasErrors($champ);
            $this->travel(11)->minutes();
        }
        $this->post('/domaines/commande', $this->formulaire(['preuve' => null]))->assertSessionHasErrors('preuve');
        $this->post('/domaines/commande', $this->formulaire(['nom' => 'x.com/../../transfers']))->assertRedirect();
        $this->assertSame(0, CommandeDomaine::where('nom', 'like', '%/%')->count());
    }

    public function test_un_nom_reserve_par_une_preuve_ne_se_vend_pas_deux_fois(): void
    {
        $this->ouvrirLaVente();
        $premiere = $this->commander();
        $this->post('/domaines/commande', $this->formulaire(['email' => 'autre@exemple.ht']))->assertSessionHasErrors('nom');

        // Paiement refusé par un agent : le nom redevient libre.
        app(PaiementService::class)->rejeter($premiere->paiement, $this->admin()->id, 'Reçu illisible');
        $this->assertSame('annulee', $premiere->refresh()->statut);
        $this->assertNotSame($premiere->id, $this->commander(['email' => 'autre@exemple.ht'])->id);
    }

    // ── Enregistrement ───────────────────────────────────

    public function test_le_paiement_declenche_l_enregistrement(): void
    {
        $this->ouvrirLaVente();
        $c = $this->payer($this->commander());

        $this->assertSame('livree', $c->statut, (string) $c->motif);
        $this->assertSame(['enregistrement boulanjriayiti.com'], $this->api->achats);
        $this->assertEquals(13.99, $c->cout_reel);
        $this->assertSame('4242', $c->reference_registraire);

        $d = $c->domaine;
        $this->assertSame($c->client_id, $d->client_id);
        $this->assertTrue($d->expire_le->isSameDay(now()->addYear()));
        $this->assertSame('paid', $c->facture->status);
        $this->assertEquals(24, $c->facture->total);
        $this->assertTrue(OutboundMessage::where('context_type', 'commande_domaine')->exists());

        Http::assertSent(function ($r) {
            if ($r->method() !== 'POST' || ! str_ends_with($r->url(), '/core/v1/domains')) {
                return false;
            }
            $t = $r['domain']['contacts']['registrant'];

            return str_starts_with($r->url(), 'https://api.name.com/')
                && $r->hasHeader('Authorization', 'Basic '.base64_encode('compte-api:jeton-secret-123'))
                && $r['domain']['autorenewEnabled'] === false
                && $t['phone'] === '+50937124455' && $t['country'] === 'HT' && $t['firstName'] === 'Marie';
        });
    }

    public function test_un_paiement_constate_deux_fois_n_achete_qu_une_fois(): void
    {
        $this->ouvrirLaVente();
        $c = $this->payer($this->commander());
        $c->paiementReussi($c->paiement);
        $this->payer($c);
        app(ExecutionDomaine::class)->executer($c->id);

        $this->assertCount(1, $this->api->achats);
        $this->assertSame(1, Invoice::count());
    }

    public function test_une_reponse_perdue_n_achete_pas_deux_fois(): void
    {
        $this->ouvrirLaVente();
        $this->api->perdreReponse = true;
        $c = $this->payer($this->commander());
        $this->assertSame('payee', $c->statut);
        $this->assertNotNull($c->appel_lance_le);

        $this->artisan('domaines:traiter');
        $this->assertSame(1, $c->refresh()->tentatives, 'Pas avant le délai de reprise.');

        $this->api->perdreReponse = false;
        $this->travel(2)->minutes();
        $this->artisan('domaines:traiter');
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertCount(1, $this->api->achats);
    }

    public function test_une_lecture_refusee_n_efface_pas_la_trace_de_l_achat(): void
    {
        $this->ouvrirLaVente();
        $this->api->perdreReponse = true;
        $c = $this->payer($this->commander());

        $this->api->pannes = ['/GET .*domains\/boulanjriayiti.com$/' => 401];
        $this->travel(2)->minutes();
        $this->artisan('domaines:traiter');
        $this->assertSame('a_verifier', $c->refresh()->statut);
        $this->assertNotNull($c->appel_lance_le);

        $this->api->pannes = [];
        $this->api->perdreReponse = false;
        app(CommandesDomaine::class)->relancer($c, $this->admin()->id);
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertCount(1, $this->api->achats);
    }

    public function test_un_worker_tue_est_repris(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $c->update(['statut' => 'en_cours', 'en_cours_depuis' => now(), 'client_id' => Client::create(['name' => 'M', 'type' => 'individual'])->id]);
        $this->artisan('domaines:traiter');
        $this->assertSame('en_cours', $c->refresh()->statut);

        $this->travel(16)->minutes();
        $this->artisan('domaines:traiter');
        $this->assertSame('livree', $c->refresh()->statut);
    }

    public function test_un_solde_insuffisant_alerte_l_equipe_puis_se_relance(): void
    {
        $this->ouvrirLaVente();
        $this->api->pannes = ['/POST .*v1\/domains$/' => 402];
        $c = $this->payer($this->commander());
        $this->assertSame('a_verifier', $c->statut);
        $this->assertNull($c->appel_lance_le);
        $this->assertTrue(OutboundMessage::where('context_type', 'alerte_domaine')->exists());
        $cle = $c->cle_idempotence;

        $this->api->pannes = [];
        $this->actingAs($this->admin())->get(route('erp.domaines.commande', $c))->assertOk()->assertSee('402');
        $this->actingAs($this->admin())->post(route('erp.domaines.relancer', $c))->assertSessionHasNoErrors();
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertCount(1, $this->api->achats);
        $this->assertSame($cle, $c->cle_idempotence);
    }

    public function test_un_nom_parti_ou_devenu_trop_cher_attend_un_agent(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $this->api->pris = ['boulanjriayiti.com'];
        $this->assertSame('a_verifier', $this->payer($c)->statut);

        $c2 = $this->commander(['nom' => 'lotnon.com']);
        $this->api->cout = 40;
        $this->assertStringContainsString('perte', $this->payer($c2)->motif);
        $this->assertSame([], $this->api->achats);
    }

    public function test_un_paiement_arrive_apres_annulation_attend_un_agent(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        app(CommandesDomaine::class)->annuler($c, 'Test');
        $this->payer($c);
        $this->assertSame('a_verifier', $c->refresh()->statut);
        $this->assertSame([], $this->api->achats);

        app(CommandesDomaine::class)->relancer($c, $this->admin()->id);
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertSame(1, Invoice::count());
    }

    public function test_une_commande_ne_s_execute_pas_dans_l_autre_mode(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        Registraire::first()->update(['environnement' => 'test']);
        $this->assertSame('a_verifier', $this->payer($c)->statut);
        $this->assertSame([], $this->api->achats);
    }

    public function test_les_reprises_s_arretent(): void
    {
        $this->ouvrirLaVente();
        $this->api->pannes = ['/POST .*v1\/domains$/' => 503];
        $c = $this->payer($this->commander());
        for ($i = 0; $i < 8; $i++) {
            $this->travel(1)->hours();
            $this->artisan('domaines:traiter');
        }
        $this->assertSame('a_verifier', $c->refresh()->statut);
        $this->assertSame(6, $c->tentatives);
    }

    public function test_un_debit_limite_se_reprend_seul(): void
    {
        $this->ouvrirLaVente();
        $this->api->pannes = ['/POST .*v1\/domains$/' => 429];
        $c = $this->payer($this->commander());
        $this->assertSame('payee', $c->statut);
        $this->assertNull($c->appel_lance_le);
        $this->api->pannes = [];
        $this->travel(2)->minutes();
        $this->artisan('domaines:traiter');
        $this->assertSame('livree', $c->refresh()->statut);
    }

    // ── Transfert ────────────────────────────────────────

    public function test_un_transfert_va_a_son_terme(): void
    {
        $this->ouvrirLaVente();
        $this->get('/domaines/commande?nom=ansyen.com&type=transfert')->assertOk()->assertSee('Code de transfert');
        $this->post('/domaines/commande', $this->formulaire(['nom' => 'ansyen.com', 'type' => 'transfert']))->assertSessionHasErrors('code_transfert');

        $c = $this->payer($this->commander(['nom' => 'ansyen.com', 'type' => 'transfert', 'code_transfert' => 'EPP-abc']));
        $this->assertSame('transfert_en_cours', $c->statut, (string) $c->motif);
        $this->assertStringNotContainsString('EPP-abc', DB::table('commandes_domaine')->value('code_transfert'));

        $this->artisan('domaines:suivre');
        $this->assertSame('transfert_en_cours', $c->refresh()->statut);

        $this->api->transferts['ansyen.com'] = 'completed';
        $this->api->domaines['ansyen.com'] = ['domainName' => 'ansyen.com', 'expireDate' => now()->addYears(2)->toIso8601ZuluString(),
            'nameservers' => ['ns1.x.com'], 'locked' => true, 'autorenewEnabled' => true];
        $this->artisan('domaines:suivre');
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertNull($c->code_transfert);
        $this->assertFalse($this->api->domaines['ansyen.com']['autorenewEnabled']);
    }

    public function test_un_transfert_perdu_n_est_pas_renvoye_et_un_echec_alerte(): void
    {
        $this->ouvrirLaVente();
        $this->api->perdreReponse = true;
        $c = $this->payer($this->commander(['nom' => 'ansyen.com', 'type' => 'transfert', 'code_transfert' => 'EPP-abc']));
        $this->travel(2)->minutes();
        $this->artisan('domaines:traiter');
        $this->assertSame('transfert_en_cours', $c->refresh()->statut);
        $this->assertCount(1, $this->api->achats);

        $this->api->transferts['ansyen.com'] = 'failed';
        $this->artisan('domaines:suivre');
        $this->assertSame('a_verifier', $c->refresh()->statut);
    }

    // ── Portail ──────────────────────────────────────────

    public function test_un_client_ne_voit_ni_ne_touche_le_domaine_d_un_autre(): void
    {
        $d = $this->domaineLivre();
        $this->get(route('portail.domaines.show', $d))->assertRedirect();
        $this->actingAs($this->compte('voizen@exemple.ht'), 'client');

        $this->get(route('portail.domaines.index'))->assertOk()->assertDontSee($d->nom);
        $this->get(route('portail.domaines.show', $d))->assertNotFound();
        $this->get(route('portail.domaines.renouveler', $d))->assertNotFound();
        foreach (['renouveler.post', 'dns.ajouter', 'serveurs', 'partir', 'verrouiller'] as $r) {
            $this->post(route('portail.domaines.'.$r, $d), ['mot_de_passe' => 'MotDePasse2026'])->assertNotFound();
        }
        $this->delete(route('portail.domaines.dns.supprimer', [$d, 1]))->assertNotFound();
        $this->assertTrue($this->api->domaines[$d->nom]['locked']);
    }

    public function test_le_client_gere_son_dns(): void
    {
        $d = $this->domaineLivre();
        $this->actingAs($this->compte(), 'client');
        $this->get(route('portail.domaines.index'))->assertOk()->assertSee($d->nom);
        $this->get(route('portail.services'))->assertOk()->assertSee($d->nom);

        $dns = fn (array $x) => $this->post(route('portail.domaines.dns.ajouter', $d), $x + ['hote' => '@', 'ttl' => 300]);
        $dns(['type' => 'A', 'valeur' => '203.0.113.10'])->assertSessionHasNoErrors();
        $dns(['type' => 'MX', 'valeur' => 'mail.govibeht.com', 'priorite' => 10])->assertSessionHasNoErrors();
        $this->assertSame('', $this->api->dns[1]['host']);
        $this->assertSame(10, $this->api->dns[2]['priority']);
        $this->get(route('portail.domaines.show', $d))->assertOk()->assertSee('203.0.113.10');

        $dns(['type' => 'A', 'valeur' => 'pa-yon-ip'])->assertSessionHasErrors('valeur');
        $dns(['type' => 'MX', 'valeur' => 'mail.govibeht.com'])->assertSessionHasErrors('priorite');
        $dns(['type' => 'CNAME', 'valeur' => 'govibeht.com'])->assertSessionHasErrors('hote');
        $dns(['type' => 'NS', 'valeur' => 'ns1.x.com'])->assertSessionHasErrors('type');

        $this->delete(route('portail.domaines.dns.supprimer', [$d, 1]))->assertSessionHasNoErrors();
        $this->assertCount(1, $this->api->dns);

        $this->post(route('portail.domaines.serveurs', $d), ['serveurs' => 'ns1.govibeht.com'])->assertSessionHasErrors();
        $this->post(route('portail.domaines.serveurs', $d), ['serveurs' => "NS1.govibeht.com.\nns2.govibeht.com"])->assertSessionHasNoErrors();
        $this->assertSame(['ns1.govibeht.com', 'ns2.govibeht.com'], $this->api->domaines[$d->nom]['nameservers']);

        $this->api->pannes = ['/records/' => 503];
        $this->get(route('portail.domaines.show', $d))->assertOk()->assertSee('momentanément illisibles');
        $dns(['type' => 'A', 'valeur' => '203.0.113.10'])->assertSessionHasErrors('action');
    }

    public function test_le_code_de_depart_exige_le_mot_de_passe(): void
    {
        $d = $this->domaineLivre();
        $this->actingAs($this->compte(), 'client');
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('portail.domaines.partir', $d), ['mot_de_passe' => 'movè'])->assertSessionHasErrors('mot_de_passe');
        }
        $this->post(route('portail.domaines.partir', $d), ['mot_de_passe' => 'MotDePasse2026'])->assertSessionHasErrors('mot_de_passe');
        $this->assertTrue($this->api->domaines[$d->nom]['locked']);

        $this->travel(16)->minutes();
        $this->post(route('portail.domaines.partir', $d), ['mot_de_passe' => 'MotDePasse2026'])->assertSessionHas('code_depart', 'EPP-7f3k9');
        $this->assertFalse($d->refresh()->verrouille);
        $this->assertStringNotContainsString('EPP-7f3k9', EvenementDomaine::all()->toJson());

        $this->post(route('portail.domaines.verrouiller', $d));
        $this->assertTrue($this->api->domaines[$d->nom]['locked']);
    }

    // ── Renouvellement ───────────────────────────────────

    private function renouveler(Domaine $d)
    {
        return $this->post(route('portail.domaines.renouveler.post', $d),
            ['moyen_paiement' => 'natcash', 'preuve' => UploadedFile::fake()->image('r.jpg')]);
    }

    public function test_un_renouvellement_ajoute_un_an_et_ne_se_double_pas(): void
    {
        $d = $this->domaineLivre();
        $avant = $d->expire_le->copy();
        $d->update(['dernier_rappel' => 30]);
        $this->actingAs($this->compte(), 'client');
        $this->get(route('portail.domaines.renouveler', $d))->assertOk()->assertSee('24,00 USD');

        $this->renouveler($d)->assertSessionHasNoErrors();
        $this->renouveler($d)->assertSessionHasErrors('renouvellement');
        $c = CommandeDomaine::where('type', 'renouvellement')->sole();
        $this->payer($c);

        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertTrue($d->refresh()->expire_le->equalTo($avant->addYear()));
        $this->assertNull($d->dernier_rappel);
        $this->assertCount(2, $this->api->achats);
    }

    public function test_un_renouvellement_sans_reponse_n_est_jamais_renvoye(): void
    {
        $d = $this->domaineLivre();
        $this->actingAs($this->compte(), 'client');
        $this->renouveler($d);
        $c = CommandeDomaine::where('type', 'renouvellement')->sole();

        // Coupure avant tout débit : l'échéance ne bouge pas, un agent tranche.
        $this->api->pannes = ['/:renew/' => 'coupure'];
        $this->payer($c);
        $this->api->pannes = [];
        for ($i = 0; $i < 7; $i++) {
            $this->travel(1)->hours();
            $this->artisan('domaines:traiter');
        }
        $this->assertSame('a_verifier', $c->refresh()->statut);
        $this->assertCount(1, $this->api->achats);

        app(CommandesDomaine::class)->relancer($c, $this->admin()->id, achatExclu: true);
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertCount(2, $this->api->achats);
    }

    public function test_un_renouvellement_debite_sans_reponse_est_reconnu(): void
    {
        $d = $this->domaineLivre();
        $this->actingAs($this->compte(), 'client');
        $this->renouveler($d);
        $this->api->perdreReponse = true;
        $c = $this->payer(CommandeDomaine::where('type', 'renouvellement')->sole());
        $this->travel(2)->minutes();
        $this->artisan('domaines:traiter');
        $this->assertSame('livree', $c->refresh()->statut);
        $this->assertCount(2, $this->api->achats);
    }

    public function test_un_domaine_expire_ne_se_renouvelle_pas_en_ligne(): void
    {
        $d = $this->domaineLivre();
        $d->update(['expire_le' => now()->subDay()]);
        $this->actingAs($this->compte(), 'client');
        $this->renouveler($d)->assertSessionHasErrors('renouvellement');
        $this->get(route('portail.domaines.show', $d))->assertOk()->assertSee('Expiré');
    }

    // ── Tâches planifiées ────────────────────────────────

    public function test_les_rappels_partent_une_fois_par_palier(): void
    {
        $d = $this->domaineLivre();
        $nb = fn () => OutboundMessage::where('context_type', 'domaine')->where('channel', 'email')->count();

        $d->update(['expire_le' => now()->addDays(90)]);
        $this->artisan('domaines:rappels');
        $this->assertSame(0, $nb());

        $d->update(['expire_le' => now()->addDays(29)]);
        $this->artisan('domaines:rappels');
        $this->artisan('domaines:rappels');
        $this->assertSame(1, $nb());
        $this->assertSame(30, $d->refresh()->dernier_rappel);

        $d->update(['expire_le' => now()->addDays(6)]);
        $this->artisan('domaines:rappels');
        $this->assertSame(2, $nb());

        $d->update(['expire_le' => now()->subDay(), 'dernier_rappel' => null]);
        $this->artisan('domaines:rappels');
        $this->assertSame(2, $nb());
    }

    public function test_la_synchronisation_relit_couts_solde_et_domaines(): void
    {
        $d = $this->domaineLivre();
        $this->api->coutRenouvellement = 25;
        $this->api->solde = 0;
        $this->api->domaines[$d->nom]['nameservers'] = ['ns9.x.com'];
        $this->artisan('domaines:synchroniser')->assertSuccessful();

        $this->assertEquals(25, TarifDomaine::where('extension', 'com')->value('cout_renouvellement'));
        $this->assertCount(0, TarifDomaine::enVente(), 'Le renouvellement est passé à perte.');
        $this->assertSame(['ns9.x.com'], $d->refresh()->serveurs);
        $this->assertTrue(OutboundMessage::where('subject', 'like', 'Solde bas%')->exists());

        // Une panne ne fait pas disparaître un domaine ; une absence, si.
        $this->api->pannes = ['/domains\//' => 503];
        $this->artisan('domaines:synchroniser');
        $this->assertSame('actif', $d->refresh()->statut);
        $this->api->pannes = [];
        $this->api->domaines = [];
        $this->artisan('domaines:synchroniser');
        $this->assertSame('sorti', $d->refresh()->statut);
    }

    public function test_une_commande_automatique_jamais_reglee_expire(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $c->update(['mode_paiement' => 'api']);
        $c->paiement->forceFill(['statut' => 'en_attente', 'pilote' => null])->save();
        $this->artisan('domaines:suivre');
        $this->assertSame('paiement_attente', $c->refresh()->statut);
        $this->travel(73)->hours();
        $this->artisan('domaines:suivre');
        $this->assertSame('annulee', $c->refresh()->statut);
    }

    // ── ERP ──────────────────────────────────────────────

    public function test_l_erp_est_reserve_a_l_equipe(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $simple = User::create(['name' => 'X', 'email' => 'x@exemple.ht', 'password' => 'MotDePasse2026', 'is_admin' => false]);
        foreach ([null, $simple] as $u) {
            $u && $this->actingAs($u);
            $this->assertContains($this->get('/erp/domaines')->status(), [302, 403]);
            $this->assertContains($this->post(route('erp.domaines.relancer', $c))->status(), [302, 403]);
        }
        $this->assertSame('paiement_attente', $c->refresh()->statut);
    }

    public function test_l_equipe_configure_sans_jamais_relire_les_cles(): void
    {
        $r = Registraire::first();
        $this->actingAs($this->admin());
        $this->get('/erp/domaines')->assertOk()->assertSee('clés API manquantes');
        $this->post(route('erp.domaines.registraires.actualiser', $r))->assertSessionHasErrors('registraire');

        $conf = fn (array $x) => $this->put(route('erp.domaines.registraires.configurer', $r), $x + ['environnement' => 'production', 'solde_alerte' => 50, 'actif' => '1']);
        $conf(['identifiants' => ['utilisateur' => 'compte-api', 'jeton' => 'jeton-secret-123']])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('jeton-secret', DB::table('registraires')->value('identifiants'));
        $conf(['identifiants' => ['utilisateur' => '', 'jeton' => '']]);
        $this->assertSame('jeton-secret-123', $r->refresh()->identifiants['jeton']);
        $this->get(route('erp.domaines.tarifs'))->assertOk()->assertDontSee('jeton-secret-123');

        $this->post(route('erp.domaines.registraires.actualiser', $r))->assertSessionHas('success');
        $this->assertEquals(500, $r->refresh()->solde);
        $com = TarifDomaine::first();
        $this->assertEquals(21.99, $com->cout_renouvellement);

        $conf(['environnement' => 'test']);
        $this->assertNull($r->refresh()->identifiants);
        $this->assertNull($com->refresh()->cout_enregistrement);
    }

    public function test_l_equipe_fixe_les_tarifs_mais_pas_a_perte(): void
    {
        $t = $this->ouvrirLaVente();
        $this->actingAs($this->admin());
        $maj = fn (array $x) => $this->put(route('erp.domaines.tarifs.update', $t), $x + ['prix_enregistrement' => 24, 'prix_renouvellement' => 24, 'tca_taux' => 0, 'ordre' => 1, 'actif' => '1']);
        $maj(['prix_renouvellement' => 20])->assertSessionHasErrors('tarif');
        $this->assertEquals(24, $t->refresh()->prix_renouvellement);
        $maj(['prix_renouvellement' => 26])->assertSessionHasNoErrors();

        $r = ['registraire_id' => $t->registraire_id];
        $this->post(route('erp.domaines.tarifs.store'), $r + ['extension' => '.NET'])->assertSessionHasNoErrors();
        $this->post(route('erp.domaines.tarifs.store'), $r + ['extension' => 'net'])->assertSessionHasErrors('extension');
        $this->post(route('erp.domaines.tarifs.store'), $r + ['extension' => 'ai'])->assertSessionHasErrors('extension');
        $this->assertFalse(TarifDomaine::where('extension', 'net')->first()->actif);
    }

    public function test_l_equipe_annule_et_la_facture_suit(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $this->api->pris = [$c->nom];
        $this->payer($c);
        $this->actingAs($this->admin())->get('/erp/domaines?statut=a_verifier&q=boulanjri')->assertOk()->assertSee($c->reference);
        $this->post(route('erp.domaines.annuler', $c), ['motif' => 'Remboursé'])->assertSessionHasNoErrors();
        $this->assertSame('annulee', $c->refresh()->statut);
        $this->assertSame('cancelled', $c->facture->status);
        $this->post(route('erp.domaines.annuler', $c), ['motif' => 'x'])->assertSessionHasErrors('commande');
        $this->post(route('erp.domaines.relancer', $c))->assertSessionHasErrors('commande');
    }

    public function test_une_commande_se_rattache_au_compte_verifie(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $compte = $this->compte();
        app(RattachementServicesClient::class)->rattacher($compte);
        $this->assertSame($compte->client_id, $c->refresh()->client_id);
    }

    public function test_un_verrou_empeche_deux_executions_simultanees(): void
    {
        $this->ouvrirLaVente();
        $c = $this->commander();
        $verrou = Cache::lock('domaine:'.$c->nom, 60);
        $verrou->get();
        $this->assertSame('payee', $this->payer($c)->statut);
        $verrou->release();
        $this->artisan('domaines:traiter');
        $this->assertSame('livree', $c->refresh()->statut);
    }

    public function test_le_service_refuse_une_seconde_commande_sur_le_meme_nom(): void
    {
        $t = $this->ouvrirLaVente();
        $c = $this->commander();
        $this->expectException(\DomainException::class);
        app(CommandesDomaine::class)->passer('enregistrement', $c->nom, $t,
            PasserellePaiement::where('code', 'natcash')->first(),
            ['nom_complet' => 'M', 'email' => 'm@exemple.ht', 'whatsapp' => '+50937124455']);
    }
}
