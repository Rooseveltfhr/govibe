<?php

namespace Tests\Feature;

use App\Http\Middleware\ERPMiddleware;
use App\Models\Abonnement;
use App\Models\Client;
use App\Models\CommandeAbonnement;
use App\Models\ComptePortail;
use App\Models\Invoice;
use App\Models\OutboundMessage;
use App\Models\Paiement;
use App\Models\PasserellePaiement;
use App\Models\Plan;
use App\Models\PreuvePaiement;
use App\Models\TauxChange;
use App\Models\User;
use App\Services\AbonnementService;
use App\Services\Factures\FacturePdf;
use App\Services\Factures\FacturesClient;
use App\Services\Factures\ReglementFacture;
use App\Services\PaiementService;
use App\Support\Marque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FactureEnLigneTest extends TestCase
{
    use RefreshDatabase;

    private const V = 'http://voadix.test';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->taux(130);
        PasserellePaiement::query()->update(['actif' => false]);
        PasserellePaiement::where('code', 'natcash')->update(['actif' => true, 'disponible_public' => true,
            'mode' => 'manuel', 'devises_supportees' => json_encode(['HTG'])]);
    }

    private function taux(float $taux): void
    {
        TauxChange::create(['devise_source' => 'USD', 'devise_cible' => 'HTG', 'taux' => $taux, 'applique_depuis' => now()]);
    }

    private function moncash(string $message = 'successful', float $cout = 1300): void
    {
        PasserellePaiement::firstOrNew(['code' => 'moncash'])->fill(['nom' => 'MonCash', 'type' => 'mobile_money', 'actif' => true, 'ordre' => 1,
            'mode' => 'api', 'pilote' => 'moncash', 'environnement' => 'test', 'devises_supportees' => ['HTG'],
            'identifiants' => ['client_id' => 'a', 'client_secret' => 'b'], 'disponible_public' => true])->save();
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'j', 'expires_in' => 3600]),
            '*/Api/v1/CreatePayment' => Http::response(['payment_token' => ['token' => 'jeton']]),
            '*/Api/v1/RetrieveOrderPayment' => fn () => Http::response(['payment' => [
                'transaction_id' => 'TX-1', 'message' => $message, 'cost' => $cout]]),
        ]);
    }

    private function client(string $email = 'marie@sainteanne.ht'): Client
    {
        return Client::create(['name' => 'Boulangerie Sainte-Anne', 'type' => 'company', 'email' => $email]);
    }

    private function entrer(Client $client): ComptePortail
    {
        $compte = ComptePortail::create(['client_id' => $client->id, 'nom' => 'Marie Joseph', 'email' => $client->email,
            'password' => 'MotDePasse2026', 'email_verifie_le' => now(), 'actif' => true]);
        $this->actingAs($compte, 'client');

        return $compte;
    }

    private function plan(array $extra = []): Plan
    {
        return Plan::create($extra + ['slug' => 'depart', 'service' => 'hebergement', 'nom' => 'Départ', 'prix_mensuel' => 10, 'devise' => 'USD',
            'tca_taux' => 0, 'essai_jours' => 0, 'actif' => true, 'traductions' => ['en' => ['nom' => 'Starter'], 'es' => ['nom' => 'Inicial']]]);
    }

    /** Une vraie facture, émise par le moteur d'abonnement. */
    private function facture(?Client $client = null): Invoice
    {
        $service = app(AbonnementService::class);
        $facture = $service->facturer($service->souscrire($client ?? $this->client(), Plan::where('slug', 'depart')->first() ?? $this->plan()));
        OutboundMessage::query()->delete();

        return $facture->refresh();
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function commandePayee(Plan $plan, array $extra = []): CommandeAbonnement
    {
        return CommandeAbonnement::create($extra + ['reference' => CommandeAbonnement::genererReference(), 'plan_id' => $plan->id,
            'service' => $plan->service, 'plan_nom' => $plan->nom, 'cycle' => 'mensuel', 'prix_unitaire' => 10, 'tca_taux' => 0, 'montant_ttc' => 10,
            'devise' => 'USD', 'devise_paiement' => 'HTG', 'montant_a_payer' => 1300, 'nom_complet' => 'Marie Joseph', 'email' => 'marie@sainteanne.ht',
            'whatsapp' => '1', 'mode_paiement' => 'manuel', 'passerelle_nom' => 'NatCash', 'statut' => 'paiement_recu', 'marque' => 'voadix', 'langue' => 'es']);
    }

    private function preuve(string $moyen = 'natcash'): array
    {
        return ['moyen_paiement' => $moyen, 'montant_vu' => 10, 'preuve' => UploadedFile::fake()->image('recu.jpg')];
    }

    // ── La première période ──────────────────────────────

    public function test_une_commande_reglee_n_est_pas_facturee_une_seconde_fois(): void
    {
        $abonnement = app(AbonnementService::class)->activerCommande($this->commandePayee($this->plan()));

        $facture = Invoice::sole();
        $this->assertSame(['paid', 'NatCash', 'voadix', 'es'], [$facture->status, $facture->payment_method, $facture->marque, $facture->langue]);
        $this->assertSame(['Pago recibido de la factura '.$facture->reference], OutboundMessage::pluck('subject')->all());

        $this->artisan('abonnements:facturer');
        $this->assertSame(1, Invoice::count());

        // La deuxième période, elle, est due.
        $this->travel(32)->days();
        $this->artisan('abonnements:facturer');
        $this->assertSame(['paid', 'sent'], Invoice::orderBy('id')->pluck('status')->all());
        $this->assertSame('actif', $abonnement->refresh()->statut);
    }

    public function test_une_commande_reglee_avec_essai_solde_la_facture_de_fin_d_essai(): void
    {
        app(AbonnementService::class)->activerCommande($this->commandePayee($this->plan(['essai_jours' => 14])));
        $this->assertSame(0, Invoice::count());

        $this->travel(15)->days();
        $this->artisan('abonnements:facturer');
        $this->assertSame('paid', Invoice::sole()->status);
    }

    public function test_un_essai_non_paye_est_facture_a_sa_fin(): void
    {
        app(AbonnementService::class)->activerCommande($this->commandePayee($this->plan(['essai_jours' => 14]), ['statut' => 'paiement_attente']));
        $this->travel(15)->days();
        $this->artisan('abonnements:facturer');
        $this->assertSame('sent', Invoice::sole()->status);
    }

    public function test_la_migration_solde_les_factures_deja_payees_a_la_commande(): void
    {
        $facture = $this->facture();
        $paiement = app(PaiementService::class)->ouvrir(PasserellePaiement::where('code', 'natcash')->first(), 1300, 'HTG');
        $paiement->forceFill(['statut' => 'reussi', 'paye_le' => now()])->save();
        $this->commandePayee(Plan::where('slug', 'depart')->first(), ['abonnement_id' => $facture->abonnement_id, 'paiement_id' => $paiement->id]);
        $sansPreuve = $this->facture($this->client('autre@exemple.ht'));
        $facture->abonnement->forceFill(['statut' => 'en_retard'])->save();
        // La première facture a été effacée par l'équipe : la suivante reste due.
        $efface = $this->facture($this->client('c@exemple.ht'));
        $efface->forceFill(['periode_debut' => now()->addMonth()])->save();
        $this->commandePayee(Plan::where('slug', 'depart')->first(), ['abonnement_id' => $efface->abonnement_id, 'paiement_id' => $paiement->id]);

        $migration = require database_path('migrations/2026_12_29_000001_add_reglement_en_ligne_factures.php');
        (fn () => $this->reprendreLesCommandesDejaPayees())->call($migration);

        $this->assertSame(['paid', $paiement->id], [$facture->refresh()->status, $facture->paiement_id]);
        $this->assertSame('actif', $facture->abonnement->refresh()->statut);
        $this->assertSame(['sent', 'sent'], [$sansPreuve->refresh()->status, $efface->refresh()->status]);
        $this->assertNull($efface->abonnement->refresh()->premiere_periode_reglee_par);

        // Suspendu à tort : signalé à l'équipe, jamais rétabli en silence.
        $suspendu = $this->facture($this->client('d@exemple.ht'));
        $suspendu->abonnement->forceFill(['statut' => 'suspendu'])->save();
        $this->commandePayee(Plan::where('slug', 'depart')->first(), ['abonnement_id' => $suspendu->abonnement_id, 'paiement_id' => $paiement->id]);
        (fn () => $this->reprendreLesCommandesDejaPayees())->call($migration);
        $this->assertSame('paid', $suspendu->refresh()->status);
        $this->assertDatabaseHas('evenements_abonnement', ['abonnement_id' => $suspendu->abonnement_id, 'type' => 'a_retablir']);
    }

    // ── Payer ────────────────────────────────────────────

    public function test_payer_par_moncash_solde_la_facture_et_ramene_le_client(): void
    {
        $this->moncash();
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = self::V.'/es/account/invoices/'.$f->reference;

        $this->get($page)->assertOk()->assertSee('Pagar la factura')->assertSee('Inicial')->assertDontSee('Départ');
        $this->post($page, ['moyen_paiement' => 'moncash', 'montant_vu' => 10])->assertRedirectContains('Payment/Redirect?token=');
        $p = Paiement::sole();
        $this->assertSame(['1300.00', 'HTG', 'en_attente', 'voadix', 'es', $c->id], [$p->montant, $p->devise, $p->statut, $p->marque, $p->langue, $p->client_id]);
        $this->assertSame('sent', $f->refresh()->status);

        $this->get(self::V.'/paiement/retour/'.$p->uuid)->assertOk()->assertSee('Gracias, esta factura está pagada.')->assertSee($page);
        $this->post(self::V.'/paiement/notification/'.$p->uuid)->assertOk();

        $f->refresh();
        $this->assertSame(['paid', 'MonCash', $p->id], [$f->status, $f->payment_method, $f->paiement_id]);
        // Retour et notification : un seul courriel, aucune alerte de trop-perçu.
        $this->assertSame(['Pago recibido de la factura '.$f->reference], OutboundMessage::pluck('subject')->all());
        $this->get($page)->assertSee($p->reference)->assertDontSee('moyen_paiement');
        $this->post($page, ['moyen_paiement' => 'moncash'])->assertSessionHasErrors(['moyen_paiement' => 'Esta factura ya está pagada.']);
        $this->assertSame(1, Paiement::count());
    }

    public function test_un_client_revenu_sans_son_navigateur_n_est_pas_invite_a_repayer(): void
    {
        $this->moncash();
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = self::V.'/account/invoices/'.$f->reference;
        $this->post($page, ['moyen_paiement' => 'moncash']);

        // Il a payé, puis fermé l'onglet : la page de la facture le découvre.
        $this->get($page)->assertSee('Thank you, this invoice is paid.');
        $this->assertSame('paid', $f->refresh()->status);
    }

    public function test_une_somme_differente_ne_solde_rien_et_bloque_un_second_paiement(): void
    {
        $this->moncash(cout: 100);
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = self::V.'/account/invoices/'.$f->reference;
        $this->post($page, ['moyen_paiement' => 'moncash']);
        $this->get($page)->assertSee('We are checking your payment');
        $this->post($page, $this->preuve())->assertSessionHasErrors(['moyen_paiement' => 'Your payment is already being checked. There is no need to pay again.']);
        $this->assertSame('sent', $f->refresh()->status);
    }

    public function test_un_paiement_manuel_attend_un_agent(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = 'http://localhost/portail/factures/'.$f->reference;

        $this->post($page, ['moyen_paiement' => 'natcash'])->assertSessionHasErrors('preuve');
        $this->post($page, $this->preuve())->assertSessionHasNoErrors()->assertRedirect($page);
        $this->assertSame('Facture '.$f->reference, PreuvePaiement::sole()->motif);
        $p = Paiement::sole();
        $this->assertSame(1, Paiement::averifier()->count());
        $this->get($page)->assertSee('en cours de vérification')->assertDontSee('moyen_paiement');
        $this->post($page, $this->preuve());
        $this->assertSame(1, Paiement::count());

        app(PaiementService::class)->approuverManuel($p, $this->admin()->id);
        $this->assertSame(['paid', $p->id], [$f->refresh()->status, $f->paiement_id]);
        $this->assertSame(['Paiement reçu pour la facture '.$f->reference], OutboundMessage::pluck('subject')->all());
    }

    public function test_un_paiement_refuse_previent_le_client_qui_peut_recommencer(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = self::V.'/account/invoices/'.$f->reference;
        $this->post($page, $this->preuve());
        app(PaiementService::class)->rejeter(Paiement::sole(), $this->admin()->id, 'Capture illisible');

        $this->assertSame(['Payment not confirmed for invoice '.$f->reference], OutboundMessage::pluck('subject')->all());
        $this->get($page)->assertSee('Your last payment did not go through.')->assertSee('moyen_paiement');
        $this->post($page, $this->preuve())->assertSessionHasNoErrors();
        $this->assertSame(2, Paiement::count());
    }

    public function test_un_second_paiement_est_signale_a_l_equipe(): void
    {
        $f = $this->facture();
        $natcash = PasserellePaiement::where('code', 'natcash')->first();
        $service = app(PaiementService::class);
        [$un, $deux] = [$service->ouvrir($natcash, 1300, 'HTG', $f), $service->ouvrir($natcash, 1300, 'HTG', $f)];
        $service->approuverManuel($un, $this->admin()->id);
        OutboundMessage::query()->delete();
        $service->approuverManuel($deux, $this->admin()->id);

        $this->assertSame($un->id, $f->refresh()->paiement_id);
        $this->assertStringContainsString('déjà réglée', $deux->refresh()->echec_motif);
        $this->assertSame(['Paiement en trop : '.$deux->reference], OutboundMessage::pluck('subject')->all());
    }

    public function test_le_client_regle_la_conversion_ecrite_sur_sa_facture(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->travel(1)->days();
        $this->taux(200);
        $this->entrer($c);
        $this->post(self::V.'/account/invoices/'.$f->reference, $this->preuve());
        $this->assertSame('1300.00', Paiement::sole()->montant);

        // Aucun taux du jour : celui de la facture suffit.
        TauxChange::query()->delete();
        Paiement::sole()->forceFill(['statut' => 'echoue'])->save();
        $this->get(self::V.'/account/invoices/'.$f->reference)->assertSee('NatCash')->assertSee('1,300 HTG');
    }

    public function test_un_total_perime_est_refuse(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $this->post(self::V.'/account/invoices/'.$f->reference, ['montant_vu' => 9] + $this->preuve())->assertSessionHasErrors('montant_vu');
        $this->assertSame(0, Paiement::count());
    }

    // ── Ce que la revue a trouvé ─────────────────────────

    public function test_une_commande_payee_pendant_l_essai_n_est_pas_refacturee(): void
    {
        $natcash = PasserellePaiement::where('code', 'natcash')->first();
        $commande = $this->commandePayee($this->plan(['essai_jours' => 14]), ['statut' => 'paiement_attente']);
        $p = app(PaiementService::class)->ouvrir($natcash, 1300, 'HTG', $commande);
        $commande->forceFill(['paiement_id' => $p->id])->save();
        app(AbonnementService::class)->activerCommande($commande);
        app(PaiementService::class)->approuverManuel($p, $this->admin()->id);

        $this->travel(15)->days();
        $this->artisan('abonnements:facturer');
        $this->assertSame(['paid', $p->id], [Invoice::sole()->status, Invoice::sole()->paiement_id]);
    }

    public function test_une_commande_payee_apres_la_fin_de_l_essai_solde_sa_facture(): void
    {
        $natcash = PasserellePaiement::where('code', 'natcash')->first();
        $commande = $this->commandePayee($this->plan(['essai_jours' => 14]), ['statut' => 'paiement_attente']);
        $p = app(PaiementService::class)->ouvrir($natcash, 1300, 'HTG', $commande);
        app(AbonnementService::class)->activerCommande($commande);
        $this->travel(15)->days();
        $this->artisan('abonnements:facturer');
        $this->assertSame('sent', Invoice::sole()->status);
        app(PaiementService::class)->approuverManuel($p, $this->admin()->id);
        $this->assertSame(['paid', $p->id], [Invoice::sole()->status, Invoice::sole()->paiement_id]);
    }

    public function test_une_commande_en_traitement_sans_paiement_reste_due(): void
    {
        app(AbonnementService::class)->activerCommande($this->commandePayee($this->plan(), ['statut' => 'en_traitement']));
        $this->artisan('abonnements:facturer');
        $this->assertSame('sent', Invoice::sole()->status);
    }

    public function test_un_reglement_constate_puis_valide_n_est_pas_un_trop_percu(): void
    {
        $commande = $this->commandePayee($this->plan());
        $p = app(PaiementService::class)->ouvrir(PasserellePaiement::where('code', 'natcash')->first(), 1300, 'HTG', $commande);
        app(AbonnementService::class)->activerCommande($commande);
        app(PaiementService::class)->approuverManuel($p, $this->admin()->id);
        $this->assertSame($p->id, Invoice::sole()->paiement_id);
        $this->assertFalse(OutboundMessage::where('subject', 'like', 'Paiement en trop%')->exists());
    }

    public function test_une_facture_qui_ne_peut_pas_suivre_ne_fige_pas_le_paiement(): void
    {
        $this->moncash();
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = self::V.'/account/invoices/'.$f->reference;
        $this->post($page, ['moyen_paiement' => 'moncash']);
        $panne = true;
        Invoice::updating(function () use (&$panne) {
            throw_if($panne, new \RuntimeException('base occupée'));
        });

        $this->get($page)->assertOk()->assertSee('We are checking your payment')->assertDontSee('moyen_paiement');
        $this->assertSame(['en_attente', 'sent'], [Paiement::sole()->statut, $f->refresh()->status]);

        $panne = false;
        $this->travel(10)->minutes();
        $this->artisan('factures:relire-paiements');
        $this->assertSame(['reussi', 'paid'], [Paiement::sole()->statut, $f->refresh()->status]);
    }

    public function test_une_passerelle_en_panne_ne_fait_pas_payer_deux_fois(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $page = self::V.'/account/invoices/'.$f->reference;
        $etat = 'panne';
        PasserellePaiement::firstOrNew(['code' => 'moncash'])->fill(['nom' => 'MonCash', 'type' => 'mobile_money', 'actif' => true, 'ordre' => 1,
            'mode' => 'api', 'pilote' => 'moncash', 'environnement' => 'test', 'devises_supportees' => ['HTG'],
            'identifiants' => ['client_id' => 'a', 'client_secret' => 'b'], 'disponible_public' => true])->save();
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'j']),
            '*/Api/v1/CreatePayment' => Http::response(['payment_token' => ['token' => 'jeton']]),
            '*/Api/v1/RetrieveOrderPayment' => function () use (&$etat) {
                return match ($etat) {
                    'panne' => Http::response([], 503),
                    'inconnu' => Http::response(['message' => 'not found'], 404),
                    default => Http::response(['payment' => ['transaction_id' => 'T', 'message' => 'successful', 'cost' => 100]]),
                };
            },
        ]);
        $this->post($page, ['moyen_paiement' => 'moncash']);
        $p = Paiement::sole();
        $this->post($page, $this->preuve())->assertSessionHasErrors('moyen_paiement');
        $this->assertTrue($f->reglementEnCours());

        // MonCash répond enfin : jamais payé, le client peut choisir autre chose.
        $etat = 'inconnu';
        $this->travel(2)->minutes();
        $this->get($page)->assertSee('moyen_paiement');

        // Une somme discordante reste en vérification même si MonCash retombe.
        $etat = 'discordant';
        $this->travel(2)->minutes();
        $this->get($page)->assertDontSee('moyen_paiement');
        $etat = 'panne';
        $this->get(self::V.'/paiement/retour/'.$p->uuid);
        $this->assertSame('verification', $p->refresh()->statut);
        $this->assertNotNull($p->echec_motif);
    }

    public function test_un_compte_moncash_en_panne_ne_bloque_pas_l_autre(): void
    {
        foreach ([1 => 'A', 2 => 'B'] as $passerelle => $nom) {
            foreach (['x', 'y'] as $essai) {
                Paiement::create(['reference' => "P-{$nom}{$essai}", 'cle_idempotence' => $nom.$essai, 'payable_type' => (new Invoice)->getMorphClass(), 'payable_id' => 1,
                    'mode' => 'api', 'pilote' => 'moncash', 'passerelle_nom' => $nom, 'montant' => 1, 'devise' => 'HTG', 'statut' => 'en_attente'])
                    ->forceFill(['passerelle_id' => PasserellePaiement::query()->skip($passerelle)->value('id'), 'created_at' => now()->subHour()])->save();
            }
        }

        $lus = [];
        $this->mock(ReglementFacture::class)->shouldReceive('relire')->andReturnUsing(function (Paiement $p) use (&$lus) {
            $lus[] = $p->reference;

            return $p->passerelle_nom === 'B';
        });
        $this->artisan('factures:relire-paiements');

        $this->assertSame(['P-Ax', 'P-Bx', 'P-By'], $lus);
    }

    public function test_une_tentative_abandonnee_finit_par_expirer(): void
    {
        $this->moncash(message: 'pending');
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $this->post(self::V.'/account/invoices/'.$f->reference, ['moyen_paiement' => 'moncash']);
        $this->travel(4)->days();
        $this->artisan('factures:relire-paiements');
        $this->assertSame('expire', Paiement::sole()->statut);
    }

    public function test_ni_rappel_ni_suspension_pendant_la_verification(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $this->post(self::V.'/account/invoices/'.$f->reference, $this->preuve());
        $this->travelTo($f->due_date->copy()->addDays(15)->setTime(6, 0));
        $this->artisan('abonnements:facturer');
        $this->artisan('notify:reminders');
        $this->assertSame('actif', $f->abonnement->refresh()->statut);
        $this->assertFalse(OutboundMessage::where('subject', 'like', 'Rappel%')->exists());
    }

    public function test_la_preuve_et_la_facture_se_decident_sur_le_paiement(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        $this->post('http://localhost/portail/factures/'.$f->reference, $this->preuve());
        $p = Paiement::sole();
        $transaction = route('erp.transactions.show', $p);
        $this->withoutMiddleware(ERPMiddleware::class)->actingAs($this->admin(), 'web');

        $this->patch(route('erp.preuves.statut', $p->preuve), ['statut' => 'verifiee'])->assertRedirect($transaction);
        $this->patch(route('erp.invoices.mark-paid', $f))->assertRedirect($transaction);
        $this->delete(route('erp.preuves.destroy', $p->preuve))->assertSessionHas('error');
        $this->assertSame(['sent', 'recue'], [$f->refresh()->status, $p->preuve->refresh()->statut]);
        $this->get($transaction)->assertSee('Voir la capture');
        $this->get(route('erp.preuves.show', $p->preuve))->assertSee($transaction);

        app(PaiementService::class)->approuverManuel($p, $this->admin()->id);
        $this->assertSame(['paid', 'verifiee'], [$f->refresh()->status, $p->preuve->refresh()->statut]);
    }

    // ── Isolation ────────────────────────────────────────

    public function test_la_facture_d_un_autre_est_introuvable(): void
    {
        $f = $this->facture($this->client('autre@exemple.ht'));
        $c = $this->client();
        $brouillon = Invoice::create(['reference' => 'INV-B', 'client_id' => $c->id, 'total' => 5, 'devise' => 'HTG', 'status' => 'draft', 'issued_date' => now(), 'due_date' => now()]);
        $manuelle = Invoice::create(['reference' => 'INV-M', 'client_id' => $c->id, 'total' => 5, 'devise' => 'HTG', 'status' => 'sent', 'issued_date' => now(), 'due_date' => now()]);

        $this->get(self::V.'/account/invoices/'.$f->reference.'/pdf')->assertRedirect(self::V.'/account/login');
        $this->entrer($c);

        foreach ([$f, $brouillon] as $interdite) {
            foreach ([self::V.'/account/invoices/', 'http://localhost/portail/factures/'] as $base) {
                $this->get($base.$interdite->reference)->assertNotFound();
                $this->get($base.$interdite->reference.'/pdf')->assertNotFound();
                $this->post($base.$interdite->reference, $this->preuve())->assertNotFound();
            }
        }
        // Une facture GOVIBE ne se montre pas sur VOADIX.
        $this->get(self::V.'/account/invoices/'.$manuelle->reference)->assertNotFound();
        $this->get('http://localhost/portail/factures/'.$manuelle->reference)->assertOk()->assertSee('5,00 HTG');
    }

    // ── PDF ──────────────────────────────────────────────

    public function test_le_pdf_porte_la_marque_la_langue_et_la_bonne_devise(): void
    {
        $c = $this->client();
        $f = $this->facture($c);
        $this->entrer($c);
        foreach ([self::V.'/account/invoices/' => 'invoice-', self::V.'/es/account/invoices/' => 'factura-', 'http://localhost/portail/factures/' => 'facture-'] as $base => $nom) {
            $r = $this->get($base.$f->reference.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $r->getContent());
            $this->assertStringContainsString($nom.$f->reference.'.pdf', $r->headers->get('Content-Disposition'));
        }

        $vue = fn (Marque $m) => view('factures.pdf', ['f' => $f, 'm' => $m,
            'lignes' => app(FacturesClient::class)->lignes($f, $m)])->render();
        $en = $vue(new Marque('voadix', 'en'));
        $this->assertStringContainsString('10 USD', $en);
        $this->assertStringContainsString('Starter · Monthly', $en);
        $this->assertStringContainsString('1,300 HTG', $en);
        $this->assertSame(1, substr_count($en, 'GOVIBE'));
        $this->assertStringContainsString('GOVIBE Innovation Hub', $vue(new Marque));
        $this->assertInstanceOf(FacturePdf::class, app(FacturePdf::class));
    }

    // ── Relances et ERP ──────────────────────────────────

    public function test_une_facture_emise_puis_oubliee_est_annoncee_et_relancee(): void
    {
        $abonnement = app(AbonnementService::class)->souscrire($this->client(), $this->plan());
        $this->artisan('abonnements:facturer');
        $f = Invoice::sole();
        $this->assertSame(['Votre facture '.$f->reference.' est disponible'], OutboundMessage::pluck('subject')->all());
        OutboundMessage::query()->delete();

        // Un jour après l'échéance de sept jours.
        $this->travelTo($f->due_date->copy()->addDay()->setTime(6, 0));
        $this->artisan('abonnements:facturer');
        $this->assertSame(['overdue', 'en_retard'], [$f->refresh()->status, $abonnement->refresh()->statut]);
        $this->artisan('notify:reminders');
        $this->assertSame(['Rappel : facture '.$f->reference.' à régler'], OutboundMessage::pluck('subject')->all());
        $this->assertStringContainsString('USD', OutboundMessage::sole()->body);

        $this->travel(1)->days();
        $this->artisan('notify:reminders');
        $this->assertSame(1, OutboundMessage::count());

        app(AbonnementService::class)->encaisser($f);
        $this->assertSame('actif', $abonnement->refresh()->statut);
    }

    public function test_un_service_suspendu_regle_est_signale(): void
    {
        $f = $this->facture();
        $f->abonnement->forceFill(['statut' => 'suspendu'])->save();
        app(AbonnementService::class)->encaisser($f);
        $this->assertSame('suspendu', $f->abonnement->refresh()->statut);
        $this->assertTrue(OutboundMessage::where('subject', 'like', 'Service à rétablir%')->exists());
    }

    public function test_l_erp_envoie_solde_et_protege_les_factures(): void
    {
        $this->withoutMiddleware(ERPMiddleware::class)->actingAs($this->admin());
        $c = $this->client();
        $f = Invoice::create(['reference' => 'INV-1', 'client_id' => $c->id, 'subtotal' => 5000, 'total' => 5000, 'devise' => 'HTG',
            'status' => 'draft', 'issued_date' => now(), 'due_date' => now()->addDays(5)]);

        $this->patch(route('erp.invoices.envoyer', $f))->assertSessionHas('success');
        $this->patch(route('erp.invoices.envoyer', $f))->assertSessionHas('error');
        $this->assertSame('sent', $f->refresh()->status);
        $this->assertSame(1, OutboundMessage::count());
        $this->get(route('erp.invoices.show', $f))->assertOk()->assertSee('5,000.00 HTG');
        $this->get(route('erp.invoices.pdf', $f))->assertOk();
        $this->patch(route('erp.invoices.mark-paid', $f));
        $this->assertSame('paid', $f->refresh()->status);
        $this->delete(route('erp.invoices.destroy', $f))->assertSessionHas('error');
        $this->assertNotNull($f->fresh());

        $usd = $this->facture($this->client('b@exemple.ht'));
        $p = app(PaiementService::class)->ouvrir(PasserellePaiement::where('code', 'natcash')->first(), 1300, 'HTG', $usd);
        $this->get(route('erp.invoices.index'))->assertSee('10.00 USD');
        $this->get(route('erp.transactions.show', $p))->assertSee($usd->reference);
        $this->get(route('erp.invoices.show', $usd))->assertSee($p->reference);
        $this->delete(route('erp.invoices.destroy', $usd))->assertSessionHas('error');
    }
}
