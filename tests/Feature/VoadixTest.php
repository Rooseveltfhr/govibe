<?php

namespace Tests\Feature;

use App\Models\Abonnement;
use App\Models\CommandeAbonnement;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\Invoice;
use App\Models\OutboundMessage;
use App\Models\PasserellePaiement;
use App\Models\Plan;
use App\Models\Registraire;
use App\Models\TarifDomaine;
use App\Models\TauxChange;
use App\Models\User;
use App\Services\Domaines\AlerteDomaine;
use App\Services\PaiementService;
use App\Support\Marque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FauxNameCom;
use Tests\TestCase;

class VoadixTest extends TestCase
{
    use RefreshDatabase;

    private const V = 'http://voadix.test';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        FauxNameCom::brancher();
        TauxChange::create(['devise_source' => 'USD', 'devise_cible' => 'HTG', 'taux' => 132, 'applique_depuis' => now()]);
        PasserellePaiement::where('code', 'natcash')->update(['actif' => true, 'devises_supportees' => json_encode(['HTG'])]);
    }

    private function ouvrirDomaines(): void
    {
        Registraire::firstOrFail()->update(['environnement' => 'production', 'actif' => true,
            'identifiants' => ['utilisateur' => 'compte-api', 'jeton' => 'jeton-secret-123']]);
        TarifDomaine::where('extension', 'com')->firstOrFail()->update(['actif' => true, 'prix_transfert' => 24,
            'cout_enregistrement' => 13.99, 'cout_renouvellement' => 21.99, 'cout_transfert' => 13.99]);
    }

    private function plan(array $extra = []): Plan
    {
        return Plan::create($extra + ['slug' => 'depart', 'service' => 'hebergement', 'nom' => 'Départ',
            'prix_mensuel' => 1250.5, 'devise' => 'USD', 'actif' => true, 'fonctionnalites' => ['Un site'],
            'traductions' => ['en' => ['nom' => 'Starter', 'fonctionnalites' => ['One website']]]]);
    }

    private function acheteur(array $extra = []): array
    {
        return $extra + ['nom_complet' => 'Marie Joseph', 'email' => 'marie@sainteanne.ht', 'whatsapp' => '+50937124455',
            'domaine' => 'sainteanne.ht', 'moyen_paiement' => 'natcash', 'preuve' => UploadedFile::fake()->image('recu.jpg')];
    }

    private function domaine(array $extra = []): array
    {
        return $extra + ['nom' => 'boulanjriayiti.com', 'type' => 'enregistrement', 'prenom' => 'Marie', 'nom_famille' => 'Joseph',
            'email' => 'marie@sainteanne.ht', 'telephone' => '+50937124455', 'adresse' => '14, rue Capois', 'ville' => 'Port-au-Prince',
            'region' => 'Ouest', 'code_postal' => 'HT6110', 'pays' => 'HT', 'conditions' => '1',
            'moyen_paiement' => 'natcash', 'preuve' => UploadedFile::fake()->image('recu.jpg')];
    }

    // ── Langues ──────────────────────────────────────────

    public function test_les_trois_langues_ont_les_memes_textes(): void
    {
        $textes = fn ($l) => Arr::except(require lang_path("{$l}/voadix.php"), 'messages');
        $en = Arr::dot($textes('en'));

        foreach (['fr', 'es'] as $l) {
            $autre = Arr::dot($textes($l));
            $this->assertSame(array_keys($en), array_keys($autre), "Clés différentes en {$l}.");
            foreach ($en as $cle => $texte) {
                preg_match_all('/:[a-z]+/', (string) (is_array($texte) ? '' : $texte), $a);
                preg_match_all('/:[a-z]+/', (string) (is_array($autre[$cle]) ? '' : $autre[$cle]), $b);
                $this->assertEqualsCanonicalizing($a[0], $b[0], "{$l}.{$cle}");
            }
        }

        foreach (collect(config('voadix.familles'))->collapse() as $adresse => $service) {
            $this->assertArrayHasKey($service, Plan::services());
            $this->assertArrayHasKey("pages.{$adresse}.titre", $en);
        }
    }

    public function test_aucune_phrase_commune_n_est_oubliee_en_anglais_ou_en_espagnol(): void
    {
        $phrases = [];
        foreach ([...File::allFiles(app_path()), new \SplFileInfo(resource_path('views/emails/domaine.blade.php')),
            new \SplFileInfo(resource_path('views/factures/pdf.blade.php'))] as $f) {
            $code = file_get_contents($f->getPathname());
            preg_match_all("/->mot\\((?:\\$\\w+(?: > 1)? \\? )?'((?:[^'\\\\]|\\\\.)*)'(?: : '((?:[^'\\\\]|\\\\.)*)')?/", $code, $m);
            array_push($phrases, ...array_filter([...$m[1], ...$m[2]]));
        }
        foreach (['Concerns/PaieUneCommandeDomaine', 'Concerns/TraduitLesMessages', 'CommandeAbonnementController',
            'DomaineController', 'Portail/AuthController', 'Portail/MotDePasseController', 'Portail/DomaineController'] as $fichier) {
            // Les messages de validation : « champ.regle » => phrase.
            preg_match_all("/'[a-z_]+\\.[a-z_]+' => '((?:[^'\\\\]|\\\\.)*)',/", file_get_contents(app_path("Http/Controllers/{$fichier}.php")), $m);
            array_push($phrases, ...$m[1]);
        }
        // Les états que l'espace client affiche.
        array_push($phrases, ...array_values(Abonnement::statuts()), ...array_values(CommandeAbonnement::statuts()),
            ...['Paiement en attente', 'En cours de traitement', 'Transfert en cours', 'Annulée', 'Livrée'],
            ...['N\'est plus chez GOVIBE', 'Expiré', 'À renouveler', 'Actif']);
        preg_match_all("/=> '((?:[^'\\\\]|\\\\.)*)',/", file_get_contents(app_path('Services/Factures/ReglementFacture.php')), $m);
        array_push($phrases, ...array_filter($m[1], fn ($t) => str_ends_with($t, '.')), ...array_values(Invoice::statutsClient()));
        $phrases = array_unique(array_map('stripslashes', $phrases));
        $this->assertGreaterThan(40, count($phrases));

        foreach (['en', 'es'] as $l) {
            $this->assertSame([], array_values(array_diff($phrases, array_keys(trans('voadix.messages', [], $l)))), $l);
        }
    }

    public function test_chaque_page_du_plan_du_site_repond_dans_sa_langue(): void
    {
        $xml = $this->get(self::V.'/sitemap.xml')->assertOk()->getContent();
        preg_match_all('#<loc>(.+?)</loc>#', $xml, $m);
        $this->assertCount(3 * 16, array_unique($m[1]));

        foreach ($m[1] as $adresse) {
            $langue = preg_match('#voadix\.test/(fr|es)\b#', $adresse, $x) ? $x[1] : 'en';
            $html = $this->get($adresse)->assertOk()->assertSee('<html lang="'.$langue.'">', false)
                ->assertSee('hreflang="x-default"', false)
                ->getContent();
            $this->assertStringNotContainsString('voadix.', str_replace(['voadix.test', 'voadix.css'], '', strip_tags($html)));
        }
    }

    public function test_l_accueil_porte_le_slogan_et_govibe_reste_au_pied(): void
    {
        $html = $this->get(self::V.'/')->assertOk()->assertSee('Your digital infrastructure partner')->getContent();
        [$haut, $pied] = explode('<footer', $html);
        $this->assertStringNotContainsString('GOVIBE', $haut);
        $this->assertStringContainsString('Copyright © 2019-2027 VOADIX by GOVIBE Innovation Hub', $pied);
        $this->assertStringContainsString('A global technology company', $pied);
        $this->get(self::V.'/fr')->assertSee('Votre partenaire en infrastructure numérique')->assertSee('Une compagnie technologique mondiale');
        $this->get(self::V.'/es')->assertSee('Su socio en infraestructura digital')->assertSee('Una compañía tecnológica mundial');

        $this->travelTo('2029-03-01');
        $this->get(self::V.'/')->assertSee('2019-2029 VOADIX');
    }

    public function test_les_consignes_de_paiement_sont_traduites_et_sans_govibe(): void
    {
        $this->plan();
        $prets = PasserellePaiement::public()->get()->reject->est_incomplete;
        $this->assertNotEmpty($prets);

        foreach (['en', 'fr', 'es'] as $l) {
            foreach ($prets as $p) {
                $texte = (new Marque('voadix', $l))->mot($p->instructions);
                $this->assertStringNotContainsString('GOVIBE', $texte);
                $this->assertSame($l === 'fr', (bool) preg_match('/[èêç]|Envoyez|Paiement|Réseau/u', $texte), $texte);
            }
        }
        $this->assertStringNotContainsString('GOVIBE', explode('<footer', $this->get(self::V.'/fr/order/depart')->getContent())[0]);
        $this->get(self::V.'/order/depart')->assertSee('are lost for good');

        // Sans compte renseigné, Unibank n'est ni annoncée ni proposée.
        $this->get(self::V.'/')->assertSee('NatCash')->assertDontSee('Unibank');
    }

    public function test_un_prix_qui_change_pendant_la_saisie_est_a_confirmer(): void
    {
        $plan = $this->plan();
        $this->get(self::V.'/order/depart')->assertSee('name="montant_vu" value="1250.5"', false);
        $plan->update(['prix_mensuel' => 1300]);
        $this->post(self::V.'/order/depart', $this->acheteur(['montant_vu' => '1250.5']))->assertSessionHasErrors('montant_vu');
        $this->assertSame(0, CommandeAbonnement::count());
        $this->from('http://localhost/commande/depart')->followingRedirects()
            ->post('http://localhost/commande/depart', $this->acheteur(['montant_vu' => '1250.5']))->assertSee('Le prix vient de changer');
        $this->post(self::V.'/order/depart', $this->acheteur(['montant_vu' => '1300']))->assertSessionHasNoErrors();
    }

    public function test_le_courriel_voadix_est_signe_voadix(): void
    {
        config(['mail.default' => 'array', 'mail.from.name' => 'GOVIBE']);
        Mail::swap(new MailManager($this->app));
        $signataire = fn () => Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getFrom()[0]->getName();
        $commande = fn ($marque) => (new CommandeDomaine)->forceFill(['nom' => 'a.com', 'nom_complet' => 'Marie Joseph', 'type' => 'transfert',
            'email' => 'marie@sainteanne.ht', 'marque' => $marque, 'langue' => $marque === 'voadix' ? 'en' : 'fr']);

        app(AlerteDomaine::class)->transfertLance($commande('voadix'));
        $this->assertSame('VOADIX', $signataire());
        app(AlerteDomaine::class)->transfertLance($commande('govibe'));
        $this->assertSame('GOVIBE', $signataire());
    }

    public function test_chercher_des_noms_ne_consomme_pas_le_droit_de_commander(): void
    {
        $this->ouvrirDomaines();
        for ($i = 0; $i < 12; $i++) {
            $this->get(self::V.'/domains')->assertOk();
        }
        $this->post(self::V.'/domains/order', $this->domaine())->assertRedirect(self::V.'/domains/thanks');
    }

    // ── Séparation des deux sites ────────────────────────

    public function test_chaque_domaine_ne_sert_que_son_site(): void
    {
        foreach (['/about', '/erp/login', '/commande/depart', '/fr/landry'] as $chemin) {
            $this->get(self::V.$chemin)->assertNotFound()->assertSee('VOADIX');
        }
        $this->get(self::V.'/es/nada')->assertNotFound()->assertSee('Esta página no existe');
        $this->get(self::V.'/portail/connexion')->assertNotFound();
        $this->get(self::V.'/up')->assertOk();
        $this->get('http://www.voadix.test/fr/vps?a=1')->assertStatus(301)->assertRedirect(self::V.'/fr/vps?a=1');

        $this->get('http://localhost/')->assertOk()->assertDontSee('VOADIX');
        $this->get('http://localhost/web-hosting')->assertNotFound();
    }

    public function test_sans_domaine_configure_une_commande_voadix_retombe_sur_govibe(): void
    {
        config(['voadix.domaine' => null]);
        $this->assertSame('GOVIBE', (new Marque('voadix', 'en'))->nom());
        $this->assertSame(route('home'), (new Marque('voadix', 'en'))->lien('home'));
    }

    // ── Offres et commandes ──────────────────────────────

    public function test_une_offre_s_affiche_traduite_ou_a_defaut_en_francais(): void
    {
        $this->get(self::V.'/web-hosting')->assertSee('Priced for your project')->assertDontSee('/order/', false);
        $this->plan();
        $this->get(self::V.'/web-hosting')->assertSee('Starter')->assertSee('One website')->assertSee('1,250.50 USD');
        $this->get(self::V.'/es/web-hosting')->assertSee('Départ')->assertSee('1.250,50 USD');
        $this->get(self::V.'/website-builder')->assertSee('Coming soon')->assertSee('Tell me when it opens');
    }

    public function test_une_commande_de_plan_garde_le_site_et_la_langue(): void
    {
        $plan = $this->plan();
        $this->get(self::V.'/order/depart')->assertOk()->assertSee('Your details')->assertSee('Domain name for this service');
        $this->from(self::V.'/order/depart')->post(self::V.'/order/depart', [])
            ->assertSessionHasErrors(['nom_complet' => 'Enter your name.', 'moyen_paiement' => 'Choose how you want to pay.']);

        $this->post(self::V.'/order/depart', $this->acheteur())->assertSessionHasNoErrors()->assertRedirect(self::V.'/order/thanks');
        $c = CommandeAbonnement::sole();
        $this->assertSame(['voadix', 'en'], [$c->marque, $c->langue]);
        $this->get(self::V.'/order/thanks')->assertOk()->assertSee($c->reference)->assertSee('Starter')->assertDontSee('Merci');

        $admin = User::create(['name' => 'Équipe', 'email' => 'equipe@govibeht.com', 'password' => 'MotDePasse2026', 'is_admin' => true]);
        $this->actingAs($admin)->get('http://localhost'.route('erp.commandes.show', $c, false))->assertOk()->assertSee('VOADIX (EN)');

        // La même offre reste vendue par GOVIBE, en français.
        $this->post('http://localhost'.route('abonnements.store', $plan, false), $this->acheteur(['email' => 'b@exemple.ht']))->assertRedirect(route('abonnements.merci'));
        $this->assertSame('govibe', CommandeAbonnement::latest('id')->first()->marque);
    }

    public function test_un_plan_hors_catalogue_voadix_n_y_est_pas_vendu(): void
    {
        $this->plan(['slug' => 'dedie', 'service' => 'serveur_dedie']);
        $this->get(self::V.'/order/dedie')->assertNotFound();
        $this->post(self::V.'/order/dedie', $this->acheteur())->assertNotFound();
        $this->plan(['slug' => 'devis', 'service' => 'vps', 'sur_devis' => true]);
        $this->get(self::V.'/fr/order/devis')->assertRedirect(self::V.'/fr/vps');
        $this->get(self::V.'/es/order/thanks')->assertRedirect(self::V.'/es');
    }

    public function test_un_domaine_s_achete_en_espagnol_jusqu_au_courriel(): void
    {
        $this->get(self::V.'/es/domains')->assertOk()->assertSee('no está abierta');
        $this->ouvrirDomaines();
        $this->get(self::V.'/es/domains?q=boulanjriayiti.com')->assertSee('Disponible')->assertSee('24 USD por 12 meses')
            ->assertSee(self::V.'/es/domains/order?nom=boulanjriayiti.com');
        $this->get(self::V.'/es/domains?q=!!!')->assertSee('Este nombre no es válido');
        $this->get(self::V.'/es/domains/transfer?nom=ansyen.com')->assertRedirect(self::V.'/es/domains/order?nom=ansyen.com&type=transfert');
        $this->get(self::V.'/es/domains/order?nom=boulanjriayiti.com')->assertOk()->assertSee('Titular del dominio')->assertSee('República Dominicana');
        $this->post(self::V.'/es/domains/order', ['nom' => 'boulanjriayiti.com'])->assertSessionHasErrors(['ville' => 'Este campo es obligatorio.']);

        $this->post(self::V.'/es/domains/order', $this->domaine())->assertSessionHasNoErrors()->assertRedirect(self::V.'/es/domains/thanks');
        $this->get(self::V.'/es/domains/thanks')->assertOk()->assertSee('Pedido recibido');
        $c = CommandeDomaine::sole();
        $this->assertSame(['voadix', 'es'], [$c->marque, $c->langue]);

        $admin = User::create(['name' => 'Équipe', 'email' => 'equipe@govibeht.com', 'password' => 'MotDePasse2026', 'is_admin' => true]);
        app(PaiementService::class)->approuverManuel($c->paiement, $admin->id);
        $this->assertSame('livree', $c->refresh()->statut);
        $mail = OutboundMessage::where('context_type', 'commande_domaine')->sole();
        $this->assertStringContainsString('está activo', $mail->subject);
        $this->assertStringContainsString('VOADIX', $mail->body);
        $this->assertStringNotContainsString('GOVIBE', $mail->body);

        $this->assertStringContainsString(self::V.'/es/account/domains', $mail->body);

        // Des mois plus tard, sans requête ouverte : même marque, même langue.
        Domaine::sole()->update(['expire_le' => now()->addDays(7)]);
        $this->artisan('domaines:rappels');
        $this->assertStringContainsString('vence el', OutboundMessage::where('context_type', 'domaine')->where('channel', 'email')->sole()->subject);
    }

    public function test_le_retour_de_paiement_parle_la_langue_de_la_commande(): void
    {
        $this->plan();
        $this->post(self::V.'/order/depart', $this->acheteur());
        $retour = '/paiement/retour/'.CommandeAbonnement::sole()->paiement->getRouteKey();
        $this->get(self::V.$retour)->assertOk()->assertSee('Payment being checked')->assertSee('VOADIX');

        $this->post('http://localhost'.route('abonnements.store', 'depart', false), $this->acheteur(['email' => 'b@exemple.ht']));
        $this->get('http://localhost/paiement/retour/'.CommandeAbonnement::latest('id')->first()->paiement->getRouteKey())
            ->assertOk()->assertSee('GOVIBE')->assertDontSee('VOADIX');
    }

    public function test_l_equipe_traduit_une_offre_dans_l_erp(): void
    {
        $admin = User::create(['name' => 'Équipe', 'email' => 'equipe@govibeht.com', 'password' => 'MotDePasse2026', 'is_admin' => true]);
        $plan = $this->plan(['traductions' => null]);
        $this->actingAs($admin)->get(route('erp.abonnements.plans'))->assertOk()->assertSee('à traduire pour VOADIX : EN, ES');
        $envoi = ['nom' => 'Départ', 'service' => 'hebergement', 'devise' => 'USD', 'prix_mensuel' => 10, 'actif' => 1];

        $this->put(route('erp.abonnements.plans.update', $plan), $envoi + ['traductions' => [
            'en' => ['nom' => 'Starter', 'description' => null, 'fonctionnalites' => "One website\n\nOne mailbox"], 'es' => ['nom' => null],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(['en' => ['nom' => 'Starter', 'fonctionnalites' => ['One website', 'One mailbox']]], $plan->refresh()->traductions);
        $this->get(route('erp.abonnements.plans'))->assertSee('à traduire pour VOADIX : ES');

        $this->put(route('erp.abonnements.plans.update', $plan), $envoi + ['traductions' => ['de' => ['nom' => 'X']]])->assertSessionHasErrors('traductions');
    }

    public function test_les_plans_d_hebergement_attendent_l_equipe_puis_se_vendent_en_trois_langues(): void
    {
        $plans = Plan::where('service', 'hebergement')->orderBy('ordre')->get();
        $this->assertSame([['Start', '3.99', '39.90'], ['Business', '7.99', '79.90'], ['Pro', '14.99', '149.90']],
            $plans->map(fn ($p) => [$p->nom, $p->prix_mensuel, $p->prix_annuel])->all());

        // En brouillon, ni le prix ni la commande n'existent pour le public.
        $this->get(self::V.'/web-hosting')->assertOk()->assertDontSee('7.99');
        $this->get('http://localhost/commande/hebergement-start')->assertNotFound();

        Plan::where('service', 'hebergement')->update(['actif' => true]);
        $this->get(self::V.'/web-hosting')->assertSeeInOrder(['Start', '3.99', '1 website', 'Weekly backup', 'Business', '7.99', '5 websites', 'Pro', '14.99', '75 GB SSD storage']);
        $this->get(self::V.'/es/web-hosting')->assertSee('5 sitios web')->assertSee('Copia de seguridad diaria');
        $this->get(self::V.'/fr/web-hosting')->assertSee('30 Go d\'espace SSD');
        $this->get('http://localhost/hebergement')->assertSee('5 adresses e-mail professionnelles');
    }

    public function test_chaque_page_a_son_titre_et_sa_description_pour_les_moteurs_de_recherche(): void
    {
        $vus = [];
        foreach (['en' => '', 'fr' => '/fr', 'es' => '/es'] as $prefixe) {
            foreach ([$prefixe ?: '/', "$prefixe/domains/transfer", ...collect(config('voadix.familles'))->collapse()->keys()->map(fn ($a) => "$prefixe/$a")] as $page) {
                $html = $this->get(self::V.$page)->assertOk()->getContent();
                $this->assertSame(1, preg_match('/<title>(.+) \| VOADIX<\/title>/', $html, $titre), $page);
                $this->assertSame(1, preg_match('/<meta name="description" content="([^"]+)">/', $html, $resume), $page);
                $this->assertStringNotContainsString('voadix.', $titre[1].$resume[1], $page);
                array_push($vus, $titre[1], $resume[1]);
            }
        }

        $this->assertSame($vus, array_values(array_unique($vus)));
        $this->get(self::V.'/fr/web-hosting')->assertSee('<title>Hébergement web en Haïti, paiement MonCash | VOADIX</title>', false);
        $this->get(self::V.'/web-hosting')->assertSee('<title>Web Hosting for Haitian Businesses | VOADIX</title>', false);
    }

    public function test_les_autres_langues_sont_proposees_sans_redirection(): void
    {
        $this->get(self::V.'/web-hosting', ['Accept-Language' => 'fr'])->assertOk()
            ->assertSee('data-langue="fr"', false)->assertSee('data-langue="es"', false)->assertDontSee('data-langue="en"', false)
            ->assertSee('Préférez-vous lire cette page en français ?');

        // Pas de carte par-dessus une connexion ou une commande.
        $this->get(self::V.'/account/login')->assertOk()->assertDontSee('class="proposer"', false);
    }

    public function test_seuls_les_moyens_de_paiement_utilisables_ont_leur_logo(): void
    {
        PasserellePaiement::query()->update(['actif' => false]);
        $this->get(self::V.'/')->assertOk()->assertDontSee('Payment methods accepted');

        $creer = fn (string $nom, string $type, array $plus = []) => PasserellePaiement::create($plus + [
            'nom' => $nom, 'code' => md5($nom), 'type' => $type, 'actif' => true, 'numero_compte' => '123', 'lien_paiement' => 'https://exemple.test/payer',
        ]);
        $creer('Visa / MasterCard', 'lien');
        $creer('Virement Banque X', 'banque');
        $creer('Methode', 'transfert');
        $creer('Ethereum', 'crypto', ['numero_compte' => null]);
        $creer('JCB', 'lien', ['disponible_public' => false]);

        foreach (['/web-hosting' => 'Bank transfer', '/fr' => 'Virement bancaire', '/es/domains' => 'Transferencia bancaria'] as $page => $virement) {
            $this->get(self::V.$page)->assertOk()->assertSee($virement)->assertSee('<span>Methode</span>', false)
                ->assertSee('paiement/visa.webp', false)->assertSee('paiement/mastercard.webp', false)
                ->assertDontSee('paiement/ethereum.webp', false)->assertDontSee('paiement/jcb.webp', false)->assertDontSee('Banque X');
        }

        // Les cartes d'abord, quel que soit l'ordre de création.
        $creer('MonCash X', 'lien');
        $this->assertMatchesRegularExpression('#visa\.webp.*mastercard\.webp.*moncash\.webp#s', $this->get(self::V.'/')->getContent());

        foreach (['moncash', 'natcash', 'visa', 'mastercard', 'amex', 'jcb', 'unionpay', 'paypal', 'bitcoin', 'ethereum', 'virement'] as $logo) {
            $this->assertFileExists(public_path("voadix/paiement/$logo.webp"));
        }
    }
}
