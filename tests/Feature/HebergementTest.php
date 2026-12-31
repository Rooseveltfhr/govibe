<?php

namespace Tests\Feature;

use App\Hebergement\CourrierDomaine;
use App\Hebergement\ServeurException;
use App\Models\Abonnement;
use App\Models\Client;
use App\Models\CommandeAbonnement;
use App\Models\CompteHebergement;
use App\Models\ComptePortail;
use App\Models\Domaine;
use App\Models\Invoice;
use App\Models\OutboundMessage;
use App\Models\Paiement;
use App\Models\Plan;
use App\Models\Registraire;
use App\Models\ServeurHebergement;
use App\Models\User;
use App\Services\AbonnementService;
use App\Services\Hebergement\ComptesHebergement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FauxDirectAdmin;
use Tests\TestCase;

class HebergementTest extends TestCase
{
    use RefreshDatabase;

    private const V = 'http://voadix.test';

    private FauxDirectAdmin $da;

    private Plan $plan;

    /** @var array<int, string> Domaines qui ont déjà du courrier, « ? » si le DNS se tait */
    private array $mx = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->da = FauxDirectAdmin::brancher();
        config(['mail.default' => 'array']);
        Mail::swap(new MailManager($this->app));

        $this->mock(CourrierDomaine::class)->shouldReceive('sertAilleurs')->andReturnUsing(function (string $d) {
            throw_if(in_array('?', $this->mx, true), new ServeurException('DNS muet'));

            return in_array($d, $this->mx, true);
        });

        $this->plan = Plan::create(['slug' => 'heb-test', 'service' => 'hebergement', 'nom' => 'Hosting Test', 'prix_mensuel' => 10,
            'devise' => 'USD', 'tca_taux' => 0, 'actif' => true, 'forfait_serveur' => 'start', 'essai_jours' => 0, 'ordre' => 1]);
    }

    private function serveur(array $extra = []): ServeurHebergement
    {
        return ServeurHebergement::create($extra + ['nom' => 'Serveur 1', 'hote' => 'serveur.exemple.com', 'utilisateur' => 'voadix', 'cle' => 'cle-secrete',
            'ip' => '203.0.113.7', 'ns1' => 'ns1.exemple.com', 'ns2' => 'ns2.exemple.com', 'actif' => true]);
    }

    private function commande(array $extra = []): CommandeAbonnement
    {
        $c = CommandeAbonnement::create($extra + ['reference' => CommandeAbonnement::genererReference(), 'plan_id' => $this->plan->id,
            'service' => 'hebergement', 'plan_nom' => 'Hosting Test', 'cycle' => 'mensuel', 'prix_unitaire' => 10, 'tca_taux' => 0, 'montant_ttc' => 10,
            'devise' => 'USD', 'devise_paiement' => 'USD', 'montant_a_payer' => 10, 'nom_complet' => 'Marie Joseph', 'email' => 'marie@sainteanne.ht',
            'whatsapp' => '1', 'mode_paiement' => 'manuel', 'passerelle_nom' => 'NatCash', 'statut' => 'paiement_attente',
            'domaine' => 'www.SainteAnne.com', 'marque' => 'voadix', 'langue' => 'en']);

        return $c->refresh();
    }

    private function payer(CommandeAbonnement $c): CompteHebergement
    {
        $c->paiementReussi(new Paiement);

        return CompteHebergement::where('commande_id', $c->id)->firstOrFail();
    }

    private function traiter(): void
    {
        $this->artisan('hebergement:traiter')->assertSuccessful();
    }

    private function livre(array $extra = []): CompteHebergement
    {
        ServeurHebergement::exists() || $this->serveur();
        $compte = $this->payer($this->commande($extra));
        $this->traiter();

        return $compte->refresh();
    }

    private function admin(): self
    {
        return $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    private function sujets(): array
    {
        return OutboundMessage::orderBy('id')->pluck('subject')->all();
    }

    // ── Création ─────────────────────────────────────────

    public function test_un_paiement_ouvre_le_compte_l_abonnement_et_previent_le_client(): void
    {
        $this->serveur();
        $commande = $this->commande();
        $compte = $this->payer($commande);

        // Le paiement n'attend pas le serveur.
        $this->assertSame(['a_creer', 'sainteanne.com', 'en_traitement'], [$compte->statut, $compte->domaine, $commande->refresh()->statut]);
        $this->assertSame([], $this->da->ecritures);

        $this->traiter();
        $compte->refresh();
        $commande->refresh();

        $this->assertSame('actif', $compte->statut);
        $this->assertMatchesRegularExpression('/^sain[a-z0-9]{4}$/', $compte->identifiant);
        $this->assertSame(['sainteanne.com', 'start'], [$this->da->comptes[$compte->identifiant]['domain'], $this->da->comptes[$compte->identifiant]['package']]);
        $this->assertSame('livree', $commande->statut);
        $this->assertSame($commande->abonnement_id, $compte->abonnement_id);
        $this->assertSame('actif', $commande->abonnement->statut);
        $this->assertContains('Your hosting for sainteanne.com is ready', $this->sujets());
    }

    public function test_le_mot_de_passe_ne_part_ni_par_courriel_ni_en_clair_dans_la_base(): void
    {
        $compte = $this->livre();
        $clair = $compte->mot_de_passe;

        $this->assertSame($clair, $this->da->comptes[$compte->identifiant]['passwd']);
        $this->assertStringNotContainsString($clair, OutboundMessage::all()->toJson());
        $this->assertStringNotContainsString($clair, DB::table('comptes_hebergement')->get()->toJson());
        $this->assertStringNotContainsString('cle-secrete', DB::table('serveurs_hebergement')->get()->toJson());
        $this->assertStringNotContainsString($clair, $compte->toJson());
    }

    public function test_un_second_paiement_ou_un_second_passage_ne_double_rien(): void
    {
        $this->serveur();
        $commande = $this->commande();
        $this->payer($commande);
        $commande->paiementReussi(new Paiement);
        app(ComptesHebergement::class)->preparerCommande($commande->refresh());
        $this->traiter();
        $this->traiter();
        app(ComptesHebergement::class)->creer(CompteHebergement::sole()->id);

        $this->assertCount(1, $this->da->comptes);
        $this->assertSame(['CMD_API_ACCOUNT_USER'], $this->da->ecritures);
        $this->assertSame([1, 1, 1], [CompteHebergement::count(), Abonnement::count(), Invoice::count()]);
    }

    public function test_une_reponse_perdue_ne_cree_pas_un_second_compte(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $this->da->perdreReponse = true;
        $this->traiter();
        $this->assertSame(['a_creer', 1], [$compte->refresh()->statut, $compte->tentatives]);

        $this->traiter();
        $this->assertSame('a_creer', $compte->refresh()->statut, 'pas avant l\'heure prévue');

        $this->travel(3)->minutes();
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);
        $this->assertSame(['CMD_API_ACCOUNT_USER'], $this->da->ecritures);
    }

    public function test_une_tache_tuee_en_plein_appel_est_reprise(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $compte->update(['statut' => 'en_cours', 'en_cours_depuis' => now()]);
        $this->traiter();
        $this->assertSame('en_cours', $compte->refresh()->statut);

        $this->travel(16)->minutes();
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);
    }

    public function test_un_serveur_muet_est_reessaye_puis_confie_a_l_equipe(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());

        foreach (['coupure', 'acces', 'page', 'coupure', 'coupure'] as $panne) {
            $this->da->panne = $panne;
            $this->traiter();
            $this->assertSame('a_creer', $compte->refresh()->statut);
            $this->travel(4)->hours();
        }

        $this->assertSame([], $this->sujets());
        $this->traiter();
        $this->assertSame('a_verifier', $compte->refresh()->statut);
        $this->assertSame(['Hébergement à vérifier : sainteanne.com'], $this->sujets());

        $this->da->panne = null;
        $this->admin()->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'sainteanne.com'])->assertSessionHas('success');
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);
    }

    public function test_un_refus_va_tout_de_suite_a_l_equipe(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $this->da->panne = '<b>Package</b> limit reached';
        $this->traiter();

        $this->assertSame(['a_verifier', 'Error Package limit reached'], [$compte->refresh()->statut, $compte->motif]);
        $this->assertSame(0, Abonnement::count(), 'rien n\'est facturé pour un compte non livré');
    }

    public function test_un_identifiant_pris_par_un_autre_est_remplace(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $this->da->comptes[$compte->identifiant] = ['username' => $compte->identifiant, 'domain' => 'autre.com', 'suspended' => 'no'];
        $this->traiter();

        $nouveau = $compte->fresh()->identifiant;
        $this->assertNotSame($compte->identifiant, $nouveau);
        $this->assertSame(['sainteanne.com', 'autre.com'], [$this->da->comptes[$nouveau]['domain'], $this->da->comptes[$compte->identifiant]['domain']]);
    }

    public function test_les_domaines_douteux_attendent_l_equipe(): void
    {
        $this->serveur();
        $this->livre(['domaine' => 'dejala.com']);
        $autre = Client::create(['name' => 'Autre', 'type' => 'company', 'email' => 'autre@exemple.ht', 'phone' => '1']);
        Domaine::create(['nom' => 'pris.com', 'extension' => 'com', 'client_id' => $autre->id, 'registraire_id' => Registraire::firstOrFail()->id,
            'environnement' => 'production', 'statut' => 'actif', 'expire_le' => now()->addYear(), 'verrouille' => true]);

        foreach ([null, 'boutik', 'gmail.com', 'mail.google.com', 'com.ht', 'dejala.com', 'blog.dejala.com', 'pris.com', 'www.pris.com', 'a b.com', "x.com\ny"] as $domaine) {
            $this->assertSame('a_verifier', $this->payer($this->commande(['domaine' => $domaine]))->statut, (string) $domaine);
        }

        // Son propriétaire, lui, passe.
        $this->assertSame('a_creer', $this->payer($this->commande(['domaine' => 'pris.com', 'email' => 'Autre@exemple.ht']))->statut);

        $this->traiter();
        $this->assertSame(['dejala.com', 'pris.com'], array_column(array_values($this->da->comptes), 'domain'));
    }

    public function test_sans_forfait_ou_sans_serveur_l_equipe_traite_comme_avant(): void
    {
        $this->commande()->paiementReussi(new Paiement);
        $this->serveur(['capacite' => 1]);
        $this->plan->update(['forfait_serveur' => null]);
        $this->commande()->paiementReussi(new Paiement);
        $this->plan->update(['forfait_serveur' => 'start']);
        $this->assertSame(0, CompteHebergement::count());
        $this->assertSame(['paiement_recu'], CommandeAbonnement::distinct()->pluck('statut')->all());

        // Complet : le second attend.
        $this->payer($this->commande());
        $this->commande(['domaine' => 'autre.com'])->paiementReussi(new Paiement);
        $this->assertSame(1, CompteHebergement::count());
    }

    public function test_une_commande_annulee_avant_la_creation_ne_cree_rien(): void
    {
        $this->serveur();
        $compte = $this->payer($commande = $this->commande());
        $commande->forceFill(['statut' => 'annulee'])->save();
        $this->traiter();

        $this->assertSame('annule', $compte->refresh()->statut);
        $this->assertSame([], $this->da->comptes);
    }

    // ── Suspension et réouverture ────────────────────────

    public function test_un_impaye_suspend_puis_le_paiement_rouvre(): void
    {
        $compte = $this->livre();
        $abonnement = $compte->abonnement;
        $etat = fn () => $this->da->comptes[$compte->identifiant]['suspended'];

        $this->travelTo($abonnement->periode_fin->copy()->addDay()->setTime(9, 0));
        $facture = app(AbonnementService::class)->facturer($abonnement);
        $this->travel(30)->days();
        app(AbonnementService::class)->releverLesImpayes(14);
        $this->assertSame('suspendu', $abonnement->refresh()->statut);

        $this->traiter();
        $this->traiter();
        $this->assertSame(['yes', 'suspendu'], [$etat(), $compte->refresh()->statut]);

        app(AbonnementService::class)->encaisser($facture->refresh());
        $this->assertSame('actif', $abonnement->refresh()->statut);
        $this->traiter();
        $this->assertSame(['no', 'actif'], [$etat(), $compte->refresh()->statut]);

        $sujets = array_count_values($this->sujets());
        $this->assertSame([1, 1], [$sujets['Your hosting for sainteanne.com is suspended'], $sujets['Your hosting for sainteanne.com is back online']]);
        $this->assertCount(1, $this->da->comptes, 'rien n\'est supprimé');
    }

    public function test_une_suspension_par_l_equipe_ne_se_leve_pas_en_payant(): void
    {
        $compte = $this->livre();
        $facture = app(AbonnementService::class)->facturer($compte->abonnement, $compte->abonnement->periode_fin->copy()->addDay());
        app(AbonnementService::class)->changerStatut($compte->abonnement, 'suspendu', User::factory()->create()->id);
        app(AbonnementService::class)->encaisser($facture->refresh());
        $this->traiter();

        $this->assertSame('suspendu', $compte->abonnement->refresh()->statut);
        $this->assertSame('yes', $this->da->comptes[$compte->identifiant]['suspended']);
    }

    public function test_une_resiliation_coupe_apres_la_periode_payee(): void
    {
        $compte = $this->livre();
        app(AbonnementService::class)->resilier($compte->abonnement, 'fermeture');
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);

        $this->travelTo($compte->abonnement->refresh()->resiliation_effective_le->copy()->addDay()->setTime(8, 0));
        $this->traiter();
        $this->assertSame('suspendu', $compte->refresh()->statut);
        $this->assertCount(1, $this->da->comptes);
    }

    public function test_une_suspension_impossible_est_reessayee_et_signalee(): void
    {
        $compte = $this->livre();
        $compte->abonnement->forceFill(['statut' => 'suspendu'])->save();
        $this->da->panne = 'coupure';

        foreach (range(1, 4) as $i) {
            $this->traiter();
            $this->travel(7)->hours();
        }

        $this->assertSame(1, array_count_values($this->sujets())['Hébergement à vérifier : sainteanne.com']);
        $this->da->panne = null;
        $this->da->perdreReponse = true;
        $this->traiter();
        $this->travel(7)->hours();
        $this->traiter();
        $this->assertSame(['suspendu', 'yes'], [$compte->refresh()->statut, $this->da->comptes[$compte->identifiant]['suspended']]);
    }

    public function test_payer_juste_apres_une_suspension_sans_reponse_rouvre_le_site(): void
    {
        $compte = $this->livre();
        $compte->abonnement->forceFill(['statut' => 'suspendu'])->save();
        $this->da->perdreReponse = true;
        $this->traiter();
        $this->assertSame(['actif', 'yes'], [$compte->refresh()->statut, $this->da->comptes[$compte->identifiant]['suspended']]);

        $compte->abonnement->forceFill(['statut' => 'actif'])->save();
        $this->travel(1)->hours();
        $this->traiter();
        $this->assertSame(['actif', 'no', false], [$compte->refresh()->statut, $this->da->comptes[$compte->identifiant]['suspended'], $compte->a_relire]);
        $this->assertNotContains('Your hosting for sainteanne.com is back online', $this->sujets());
    }

    public function test_les_jours_de_coupure_ne_sont_pas_factures(): void
    {
        $compte = $this->livre();
        $abonnement = $compte->abonnement;
        $this->travelTo($abonnement->periode_fin->copy()->addDay()->setTime(9, 0));
        $facture = app(AbonnementService::class)->facturer($abonnement);
        $prevue = $abonnement->refresh()->date_prochaine_facture->copy();

        $this->travel(22)->days();
        app(AbonnementService::class)->releverLesImpayes(14);
        $this->assertSame('suspendu', $abonnement->refresh()->statut);
        $this->travel(79)->days();
        app(AbonnementService::class)->encaisser($facture->refresh());

        $this->assertSame($prevue->addDays(79)->toDateString(), $abonnement->refresh()->date_prochaine_facture->toDateString());
        $this->artisan('abonnements:facturer');
        $this->assertSame(2, Invoice::count(), 'pas de facture pour les mois coupés');
    }

    public function test_le_message_dit_la_vraie_raison(): void
    {
        $compte = $this->livre();
        app(AbonnementService::class)->changerStatut($compte->abonnement, 'suspendu', User::factory()->create()->id);
        $this->traiter();
        $corps = OutboundMessage::latest('id')->value('body');
        $this->assertStringContainsString('Our team has suspended this service', $corps);
        $this->assertStringNotContainsString('unpaid', $corps);
    }

    // ── Cas relevés en revue ─────────────────────────────

    public function test_un_domaine_qui_a_deja_du_courrier_attend_une_verification(): void
    {
        $this->serveur();
        $this->mx = ['sainteanne.com'];
        $compte = $this->payer($this->commande());
        $this->traiter();
        $this->assertSame('a_verifier', $compte->refresh()->statut);
        $this->assertSame([], $this->da->comptes);

        $this->admin()->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'sainteanne.com'])->assertSessionHas('success');
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);

        // Sans réponse du DNS, on n'ouvre pas à l'aveugle.
        $this->mx = ['?'];
        $autre = $this->payer($this->commande(['domaine' => 'autre.com']));
        $this->traiter();
        $this->assertSame('a_creer', $autre->refresh()->statut);
        $this->assertCount(1, $this->da->comptes);
    }

    public function test_corriger_vers_le_domaine_d_un_autre_demande_confirmation(): void
    {
        $this->livre(['domaine' => 'dejala.com']);
        $compte = $this->payer($this->commande(['domaine' => 'boutik', 'email' => 'jean@autre.ht']));
        $this->admin()->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'blog.dejala.com']);
        $this->assertSame(['a_verifier', 'blog.dejala.com', false], [$compte->refresh()->statut, $compte->domaine, $compte->confirme]);
        $this->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'blog.dejala.com']);
        $this->assertSame(['a_creer', true], [$compte->refresh()->statut, $compte->confirme]);
    }

    public function test_un_compte_peut_etre_deja_cree_n_est_ni_annule_ni_change(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $this->da->perdreReponse = true;
        $this->traiter();

        $this->admin()->post(route('erp.hebergement.annuler', $compte))->assertSessionHasErrors();
        $this->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'autre.com'])->assertSessionHasErrors();
        $this->da->panne = 'coupure';
        $this->post(route('erp.hebergement.annuler', $compte))->assertSessionHasErrors();
        $this->da->panne = null;

        // Commande annulée entre-temps : signalé, ni livré ni facturé.
        $compte->commande->forceFill(['statut' => 'annulee'])->save();
        $this->travel(1)->hours();
        $this->traiter();
        $this->assertSame(['a_verifier', 0], [$compte->refresh()->statut, Abonnement::count()]);

        $this->da->comptes = [];
        $this->post(route('erp.hebergement.annuler', $compte))->assertSessionHas('success');
        $this->assertSame('annule', $compte->refresh()->statut);
    }

    public function test_une_commande_annulee_pendant_l_appel_n_est_ni_livree_ni_facturee(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $this->da->pendant = fn () => CommandeAbonnement::query()->update(['statut' => 'annulee']);
        $this->traiter();

        $this->assertSame(['a_verifier', 'annulee', 0], [$compte->refresh()->statut, $compte->commande->statut, Abonnement::count()]);
        $this->assertStringContainsString('existe sur le serveur', $compte->motif);
    }

    public function test_un_compte_illisible_ne_bloque_pas_les_autres(): void
    {
        $this->serveur();
        $casse = $this->payer($this->commande());
        $bon = $this->payer($this->commande(['domaine' => 'autre.com']));
        DB::table('comptes_hebergement')->where('id', $casse->id)->update(['mot_de_passe' => 'illisible']);
        $this->traiter();

        $this->assertSame(['a_verifier', 'actif'], [CompteHebergement::where('id', $casse->id)->value('statut'), $bon->refresh()->statut]);
        $this->assertContains('Hébergement à vérifier : sainteanne.com', $this->sujets());
    }

    public function test_une_commande_activee_a_la_main_garde_un_seul_compte_relie(): void
    {
        $this->serveur();
        $compte = $this->payer($commande = $this->commande(['domaine' => 'boutik']));
        $abonnement = app(AbonnementService::class)->activerCommande($commande->refresh());
        $this->assertSame($abonnement->id, $compte->refresh()->abonnement_id);

        $this->admin()->post(route('erp.hebergement.creer', $abonnement), ['domaine' => 'boutik.com']);
        $this->assertSame(1, CompteHebergement::count());
        $this->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'boutik.com']);
        $this->traiter();
        $this->assertSame(['actif', 1], [$compte->refresh()->statut, Abonnement::count()]);
    }

    public function test_un_plan_retire_livre_le_compte_puis_se_relie(): void
    {
        $this->serveur();
        $compte = $this->payer($commande = $this->commande());
        $commande->refresh()->forceFill(['plan_id' => null])->save();
        $this->traiter();
        $this->assertSame(['actif', null], [$compte->refresh()->statut, $compte->abonnement_id]);
        $this->assertContains('Hébergement à vérifier : sainteanne.com', $this->sujets());

        $commande->refresh()->forceFill(['plan_id' => $this->plan->id])->save();
        $abonnement = app(AbonnementService::class)->activerCommande($commande);
        $this->assertSame($abonnement->id, $compte->refresh()->abonnement_id);
    }

    public function test_un_client_heberge_ne_se_supprime_pas(): void
    {
        $client = $this->livre()->abonnement->client;
        $this->admin()->delete(route('erp.crm.clients.destroy', $client))->assertSessionHas('error');
        $this->assertModelExists($client);
    }

    public function test_un_reglement_constate_par_un_agent_lance_la_creation(): void
    {
        $this->serveur();
        $commande = $this->commande();
        $this->admin()->patch(route('erp.commandes.update', $commande), ['statut' => 'paiement_recu'])->assertSessionHas('success');
        $this->traiter();
        $this->assertSame(['actif', 'livree', 'paid'], [CompteHebergement::sole()->statut, $commande->refresh()->statut, Invoice::sole()->status]);
    }

    public function test_seul_l_hebergement_web_se_cree_tout_seul(): void
    {
        $this->serveur();
        $this->commande(['service' => 'site_web'])->paiementReussi(new Paiement);
        $this->assertSame(0, CompteHebergement::count());
    }

    public function test_un_paiement_apres_resiliation_est_signale_a_rembourser(): void
    {
        $this->plan->update(['essai_jours' => 14]);
        $commande = $this->commande();
        $abonnement = app(AbonnementService::class)->activerCommande($commande);
        app(AbonnementService::class)->resilier($abonnement, 'fin');
        $paiement = Paiement::create(['reference' => 'PA-TEST', 'cle_idempotence' => 'pa-test', 'payable_type' => $commande->getMorphClass(), 'payable_id' => $commande->id, 'mode' => 'manuel',
            'pilote' => 'manuel', 'passerelle_nom' => 'NatCash', 'montant' => 10, 'devise' => 'USD', 'statut' => 'reussi']);
        $commande->refresh()->paiementReussi($paiement);
        $this->assertContains('Paiement à rembourser : PA-TEST', $this->sujets());
    }

    // ── Seconde revue ────────────────────────────────────

    public function test_un_resilie_suspendu_qui_paie_retrouve_ses_jours(): void
    {
        $compte = $this->livre();
        $abonnement = $compte->abonnement;
        $this->travelTo($abonnement->periode_fin->copy()->addDay()->setTime(9, 0));
        $facture = app(AbonnementService::class)->facturer($abonnement);
        app(AbonnementService::class)->resilier($abonnement->refresh(), 'fin');
        $this->travel(22)->days();
        app(AbonnementService::class)->releverLesImpayes(14);
        $this->traiter();
        $this->assertSame('suspendu', $compte->refresh()->statut);

        $this->travel(15)->days();
        app(AbonnementService::class)->encaisser($facture->refresh());
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);
        $this->travel(30)->days();
        $this->traiter();
        $this->assertSame('suspendu', $compte->refresh()->statut);
    }

    public function test_un_client_resilie_peut_revenir(): void
    {
        $compte = $this->livre();
        $url = route('erp.abonnements.reprendre', $compte->abonnement);
        $this->admin()->post($url)->assertSessionHasErrors();
        app(AbonnementService::class)->resilier($compte->abonnement, 'fin');
        $this->travel(60)->days();
        $this->traiter();
        $this->assertSame('suspendu', $compte->refresh()->statut);

        $this->get(route('erp.abonnements.show', $compte->abonnement))->assertOk()->assertSee('Reprendre');
        $this->post($url)->assertSessionHas('success');
        $this->traiter();
        $this->assertSame(['actif', today()->toDateString()], [$compte->refresh()->statut, $compte->abonnement->refresh()->date_prochaine_facture->toDateString()]);

        app(AbonnementService::class)->facturer($compte->abonnement);
        app(AbonnementService::class)->resilier($compte->abonnement->refresh(), 'fin');
        $this->post($url)->assertSessionHasErrors();
    }

    public function test_une_commande_qui_n_est_plus_payee_n_ouvre_rien(): void
    {
        $this->serveur();
        $compte = $this->payer($commande = $this->commande());
        $commande->refresh()->forceFill(['statut' => 'nouvelle'])->save();
        $this->traiter();
        $this->assertSame(['a_verifier', []], [$compte->refresh()->statut, $this->da->comptes]);

        $commande->forceFill(['statut' => 'paiement_recu'])->save();
        app(ComptesHebergement::class)->relancer($compte);
        $this->da->pendant = fn () => CommandeAbonnement::query()->update(['statut' => 'nouvelle']);
        $this->traiter();
        $this->assertSame(['a_verifier', null, 0], [$compte->refresh()->statut, $compte->cree_le, Abonnement::count()]);
    }

    public function test_une_lecture_refusee_ne_fait_pas_croire_a_une_absence(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $this->da->perdreReponse = true;
        $this->traiter();
        $this->da->lectureRefusee = true;
        $this->travel(1)->hours();
        $this->traiter();

        $this->assertSame(['CMD_API_ACCOUNT_USER'], $this->da->ecritures);
        $this->admin()->post(route('erp.hebergement.annuler', $compte))->assertSessionHasErrors();
        $this->assertSame('a_creer', $compte->refresh()->statut);
    }

    public function test_une_adresse_de_site_compte_comme_un_usage(): void
    {
        $dns = new class extends CourrierDomaine
        {
            public array $zones = [];

            protected function lire(string $domaine, int $type): array
            {
                return $this->zones[$type] ?? [];
            }
        };

        $this->assertFalse($dns->sertAilleurs('neuf.com', '203.0.113.7'));
        $dns->zones = [DNS_A => [['ip' => '203.0.113.7']]];
        $this->assertFalse($dns->sertAilleurs('chez-nous.com', '203.0.113.7'));
        foreach ([[DNS_A => [['ip' => '198.51.100.1']]], [DNS_AAAA => [['ipv6' => '2001:db8::1']]], [DNS_MX => [['target' => 'mx.x.com']]]] as $zone) {
            $dns->zones = $zone;
            $this->assertTrue($dns->sertAilleurs('pris.com', '203.0.113.7'));
        }
    }

    public function test_reessayer_apres_une_panne_controle_encore_le_domaine(): void
    {
        $this->serveur();
        $this->mx = ['sainteanne.com'];
        $compte = $this->payer($this->commande());
        $compte->update(['tentatives' => 5]);
        $this->da->panne = 'coupure';
        $this->traiter();
        $this->assertSame('a_verifier', $compte->refresh()->statut);

        $this->da->panne = null;
        app(ComptesHebergement::class)->relancer($compte);
        $this->traiter();
        $this->assertSame(['a_verifier', true, []], [$compte->refresh()->statut, $compte->domaine_douteux, $this->da->comptes]);
    }

    public function test_une_commande_retablie_apres_annulation_repart(): void
    {
        $this->serveur();
        $compte = $this->payer($commande = $this->commande());
        $commande->refresh()->forceFill(['statut' => 'annulee'])->save();
        $this->traiter();
        $this->assertSame('annule', $compte->refresh()->statut);

        $this->admin()->patch(route('erp.commandes.update', $commande), ['statut' => 'paiement_recu']);
        $this->traiter();
        $this->assertSame(['annule', 'actif'], CompteHebergement::orderBy('id')->pluck('statut')->all());
    }

    public function test_corriger_le_forfait_du_plan_debloque_la_commande(): void
    {
        $this->serveur();
        $this->plan->update(['forfait_serveur' => 'Strat']);
        $compte = $this->payer($this->commande());
        $this->traiter();
        $this->assertSame('a_verifier', $compte->refresh()->statut);

        $this->plan->update(['forfait_serveur' => 'start']);
        app(ComptesHebergement::class)->relancer($compte->fresh());
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);
    }

    public function test_une_commande_annulee_ailleurs_n_est_pas_remise_en_cours(): void
    {
        $this->serveur();
        $vieille = $this->commande(['statut' => 'paiement_recu']);
        CommandeAbonnement::query()->update(['statut' => 'annulee']);

        $this->assertNull(app(ComptesHebergement::class)->preparerCommande($vieille));
        $this->assertSame('annulee', $vieille->fresh()->statut);
    }

    public function test_un_paiement_efface_l_attente_et_un_formulaire_renvoye_ne_bloque_pas(): void
    {
        $compte = $this->livre();
        $abonnement = $compte->abonnement;
        $this->travelTo($abonnement->periode_fin->copy()->addDay()->setTime(9, 0));
        $facture = app(AbonnementService::class)->facturer($abonnement);
        $this->travel(22)->days();
        app(AbonnementService::class)->releverLesImpayes(14);
        $this->traiter();
        app(AbonnementService::class)->changerStatut($abonnement->refresh(), 'suspendu', User::factory()->create()->id);
        $compte->refresh()->update(['prochaine_tentative_le' => now()->addHours(6), 'tentatives' => 9]);

        app(AbonnementService::class)->encaisser($facture->refresh());
        $this->traiter();
        $this->assertSame('actif', $compte->refresh()->statut);
    }

    public function test_un_message_d_acces_perdu_se_renvoie(): void
    {
        $this->serveur();
        $compte = $this->payer($this->commande());
        $url = route('erp.hebergement.renvoyer', $compte);
        Mail::shouldReceive('html')->andThrow(new \RuntimeException('SMTP'));
        $this->traiter();
        $this->assertSame(['actif', null], [$compte->refresh()->statut, $compte->acces_le]);
        $this->assertStringContainsString('pas parti', $compte->motif);
        $this->admin()->post($url)->assertSessionHasErrors();

        // Tant qu'il n'est pas parti, le mot de passe est gardé.
        $this->travel(9)->days();
        $this->traiter();
        $this->assertNotNull($compte->refresh()->mot_de_passe);

        Mail::swap(new MailManager($this->app));
        $compte->abonnement->client->update(['email' => 'nouvelle@sainteanne.ht']);
        $this->post($url)->assertSessionHas('success');
        $message = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame('nouvelle@sainteanne.ht', $message->getTo()[0]->getAddress());
        preg_match('#https?://[^"]*hosting-access/[A-Za-z0-9]{48}#', $message->getHtmlBody(), $lien);
        $this->get($lien[0])->assertOk()->assertSee($compte->mot_de_passe);

        $compte->update(['mot_de_passe' => null]);
        $this->post($url)->assertSessionHasErrors();
    }

    public function test_un_serveur_ouvert_le_reste_pendant_l_essai(): void
    {
        $serveur = $this->serveur();
        $vu = null;
        $this->da->aLecture = function () use (&$vu) {
            $vu = ServeurHebergement::disponible()?->id;
        };
        $this->admin()->put(route('erp.hebergement.serveurs.update', $serveur), ['capacite' => 50, 'actif' => 1, 'cle' => ''] + $serveur->only('nom', 'hote', 'port', 'utilisateur', 'ip', 'ns1', 'ns2'))
            ->assertSessionHasNoErrors();
        $this->assertSame([$serveur->id, 50, true], [$vu, $serveur->refresh()->capacite, $serveur->actif]);
    }

    // ── Ce que voit le client ────────────────────────────

    public function test_le_lien_du_courriel_montre_les_acces_puis_se_ferme(): void
    {
        foreach (['en' => 'Username', 'fr' => 'Identifiant', 'es' => 'Usuario'] as $langue => $mot) {
            $compte = $this->livre(['langue' => $langue, 'domaine' => "site-{$langue}.com"]);
            $corps = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
            preg_match('#https?://[^"]*hosting-access/([A-Za-z0-9]{48})#', $corps, $lien);

            $this->get($lien[0])->assertOk()->assertSee($mot)->assertSee($compte->identifiant)->assertSee($compte->mot_de_passe)
                ->assertSee('noindex')
                ->assertSee('https://serveur.exemple.com:2222');
        }

        $this->get(self::V.'/hosting-access/'.str_repeat('a', 48))->assertNotFound();
        $this->travel(8)->days();
        $this->get($lien[0])->assertNotFound();
        $this->traiter();
        $this->assertNull($compte->refresh()->mot_de_passe);
    }

    public function test_un_client_govibe_recoit_les_pages_govibe(): void
    {
        $compte = $this->livre(['marque' => 'govibe', 'langue' => 'fr']);
        $corps = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
        preg_match('#https?://[^"]*hebergement/acces/[A-Za-z0-9]{48}#', $corps, $lien);
        $this->get($lien[0])->assertOk()->assertSee($compte->mot_de_passe)->assertDontSee('VOADIX');
        $this->get('/hebergement/acces/'.str_repeat('a', 48))->assertNotFound()->assertSee('plus valable');
    }

    public function test_l_espace_client_montre_son_hebergement_et_pas_celui_des_autres(): void
    {
        $sien = $this->livre();
        $autre = $this->livre(['domaine' => 'autre.com', 'email' => 'jean@autre.ht']);
        $acces = ComptePortail::create(['client_id' => $sien->abonnement->client_id, 'nom' => 'Marie', 'email' => 'marie@sainteanne.ht',
            'telephone' => '1', 'password' => 'MotDePasse2026', 'email_verifie_le' => now(), 'actif' => true]);

        $this->get(self::V."/account/services/{$sien->uuid}")->assertRedirect();
        $this->post(self::V.'/account/login', ['email' => $acces->email, 'password' => 'MotDePasse2026'])->assertRedirect();
        $this->assertAuthenticatedAs($acces, 'client');

        $this->get(self::V.'/account/services')->assertOk()->assertSee('Manage hosting for sainteanne.com')->assertDontSee('autre.com');
        $this->get(self::V."/account/services/{$sien->uuid}")->assertOk()->assertSee($sien->identifiant);
        $this->get(self::V."/account/services/{$autre->uuid}")->assertNotFound();
        $this->get("http://localhost/portail/services/{$sien->uuid}")->assertOk()->assertSee($sien->identifiant);
        $this->get('http://localhost/portail/services')->assertOk()->assertSee('sainteanne.com');

        $sien->update(['mot_de_passe' => null, 'statut' => 'suspendu']);
        $this->get(self::V."/account/services/{$sien->uuid}")->assertOk()->assertSee('no longer shown here')->assertSee('This hosting is suspended.');
    }

    // ── ERP ──────────────────────────────────────────────

    public function test_un_serveur_ne_s_ouvre_que_s_il_repond(): void
    {
        $this->get(route('erp.hebergement.index'))->assertRedirect(route('erp.login'));
        $this->admin()->get(route('erp.hebergement.index'))->assertOk()->assertSee('Ajouter un serveur');
        $champs = ['nom' => 'S1', 'hote' => 'serveur.exemple.com', 'port' => 2222, 'utilisateur' => 'voadix', 'cle' => 'mauvaise',
            'ip' => '203.0.113.7', 'ns1' => 'ns1.exemple.com', 'ns2' => 'ns2.exemple.com', 'actif' => 1];

        $this->post(route('erp.hebergement.serveurs.store'), $champs)->assertSessionHasErrors();
        $serveur = ServeurHebergement::sole();
        $this->assertFalse($serveur->actif);

        $url = route('erp.hebergement.serveurs.update', $serveur);
        $this->put($url, ['cle' => 'cle-secrete'] + $champs)->assertSessionHasNoErrors();
        $this->assertTrue($serveur->refresh()->actif);

        // La clé enregistrée est gardée, sauf si la machine change.
        $this->put($url, ['cle' => ''] + $champs)->assertSessionHasNoErrors();
        $this->assertSame('cle-secrete', $serveur->refresh()->cle);
        $this->put($url, ['cle' => '', 'hote' => 'ailleurs.exemple.com'] + $champs)->assertSessionHasErrors();
        $this->assertNull($serveur->refresh()->cle);
        $this->assertFalse($serveur->actif);

        foreach (['https://serveur.exemple.com', '127.0.0.1', 'localhost', 'a.com/x'] as $hote) {
            $this->put($url, ['hote' => $hote] + $champs)->assertSessionHasErrors('hote');
        }

        $this->get(route('erp.hebergement.index'))->assertOk()->assertDontSee('cle-secrete');
    }

    public function test_le_test_signale_un_forfait_ou_une_ip_absents(): void
    {
        $serveur = $this->serveur(['ip' => '198.51.100.1']);
        $this->plan->update(['forfait_serveur' => 'inconnu']);

        $this->admin()->post(route('erp.hebergement.serveurs.tester', $serveur))->assertSessionHas('success')->assertSessionHasErrors();
        $erreurs = implode(' ', session('errors')->all());
        $this->assertStringContainsString('« inconnu »', $erreurs);
        $this->assertStringContainsString('198.51.100.1', $erreurs);
        $this->da->panne = 'acces';
        $this->post(route('erp.hebergement.serveurs.tester', $serveur))->assertSessionMissing('success');
    }

    public function test_un_abonnement_ouvert_a_la_main_recoit_son_compte(): void
    {
        $client = Client::create(['name' => 'Marie', 'type' => 'company', 'email' => 'marie@sainteanne.ht', 'phone' => '1']);
        $abonnement = app(AbonnementService::class)->souscrire($client, $this->plan);
        $url = route('erp.hebergement.creer', $abonnement);

        $this->admin()->post($url, ['domaine' => 'main.com'])->assertSessionHasErrors();
        $this->serveur();
        $this->post($url, ['domaine' => 'gmail.com'])->assertSessionHasErrors();
        $this->get(route('erp.abonnements.show', $abonnement))->assertOk()->assertSee('Créer le compte sur le serveur');
        $this->post($url, ['domaine' => 'main.com'])->assertSessionHas('success');
        $this->post($url, ['domaine' => 'main.com']);
        $this->traiter();

        $compte = CompteHebergement::sole();
        $this->assertSame(['actif', $abonnement->id], [$compte->statut, $compte->abonnement_id]);
        $this->get(route('erp.abonnements.show', $abonnement))->assertOk()->assertSee($compte->identifiant);
        $this->get(route('erp.hebergement.index', ['statut' => 'actif']))->assertOk()->assertSee('main.com');
    }

    public function test_corriger_ou_annuler_un_compte_a_verifier(): void
    {
        $this->serveur();
        $compte = $this->payer($commande = $this->commande(['domaine' => 'boutik']));
        $this->admin()->get(route('erp.hebergement.index'))->assertOk()->assertSee('pas complet');
        $this->get(route('erp.commandes.show', $commande))->assertOk()->assertSee('À vérifier');
        $this->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'gmail.com'])->assertSessionHasErrors();
        $this->post(route('erp.hebergement.relancer', $compte), ['domaine' => 'boutik.com'])->assertSessionHas('success');
        $this->traiter();
        $this->assertSame(['actif', 'boutik.com'], [$compte->refresh()->statut, $compte->domaine]);
        $this->post(route('erp.hebergement.annuler', $compte))->assertSessionHasErrors();

        $autre = $this->payer($this->commande(['domaine' => 'x']));
        $this->post(route('erp.hebergement.annuler', $autre))->assertSessionHas('success');
        $this->post(route('erp.hebergement.relancer', $autre), ['domaine' => 'x.com'])->assertSessionHasErrors();
        $this->assertSame('annule', $autre->refresh()->statut);
    }

    public function test_le_forfait_du_plan_se_regle_dans_le_catalogue(): void
    {
        $this->admin()->put(route('erp.abonnements.plans.update', $this->plan), ['nom' => 'Hosting Test', 'service' => 'hebergement', 'devise' => 'USD',
            'prix_mensuel' => 10, 'forfait_serveur' => 'business', 'actif' => 1])->assertSessionHasNoErrors();
        $this->assertSame('business', $this->plan->refresh()->forfait_serveur);
    }
}
