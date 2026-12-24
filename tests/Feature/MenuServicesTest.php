<?php

namespace Tests\Feature;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuServicesTest extends TestCase
{
    use RefreshDatabase;

    private function plan(string $service, array $extra = []): Plan
    {
        return Plan::create($extra + ['slug' => 'offre-'.$service, 'service' => $service, 'nom' => 'Offre '.$service,
            'prix_mensuel' => 10, 'devise' => 'USD', 'actif' => true]);
    }

    public function test_le_menu_propose_les_quatre_choix_et_chaque_lien_ouvre_une_page(): void
    {
        $html = $this->get('/')->assertOk()
            ->assertSeeInOrder(['Site web', 'Hébergement', 'Domaines', 'E-mail pro'])->getContent();

        preg_match_all('#<ul class="sv-menu".*?</ul>#s', $html, $menus);
        preg_match_all('#href="([^"]+)"#', implode('', $menus[0]), $liens);
        $this->assertCount(4, $menus[0]);
        $this->assertCount(18, array_unique($liens[1]));

        foreach ($liens[1] as $lien) {
            $this->get($lien)->assertOk();
        }
    }

    public function test_chaque_entree_est_traduite_et_unique(): void
    {
        foreach (config('services_web.familles') as $famille) {
            foreach ([$famille, ...$famille['liens']] as $e) {
                $this->assertSame(['fr', 'en', 'cr', 'es'], array_keys(array_filter($e['nom'])));
            }
        }

        $this->assertSame(count(Plan::segments()), count(array_unique(Plan::segments())));
        foreach (array_keys(Plan::services()) as $cle) {
            $this->assertLessThanOrEqual(30, strlen($cle), 'La colonne plans.service fait 30 caractères.');
        }
    }

    public function test_les_services_deja_vendus_gardent_leur_nom_et_leur_adresse(): void
    {
        $this->assertSame(['Sites web', 'Hébergement', 'Noms de domaine'],
            [Plan::services()['site_web'], Plan::services()['hebergement'], Plan::services()['domaine']]);
        $this->assertSame(['sites-web', 'hebergement', 'domaines'],
            [Plan::segments()['site_web'], Plan::segments()['hebergement'], Plan::segments()['domaine']]);
    }

    public function test_un_service_en_preparation_ne_se_commande_pas_puis_s_ouvre_avec_sa_premiere_offre(): void
    {
        $this->get('/site-web-ia')->assertSee('Bientôt disponible')->assertDontSee('Commander cette offre');
        $this->assertSame(3, substr_count($this->get('/')->getContent(), 'data-i18n="sv_bientot"'));

        $this->plan('site_ia');
        $this->get('/site-web-ia')->assertDontSee('Bientôt disponible')->assertSee('Commander cette offre');
        $this->assertSame(2, substr_count($this->get('/')->getContent(), 'data-i18n="sv_bientot"'));
    }

    public function test_le_domaine_n_est_demande_que_s_il_est_necessaire(): void
    {
        $ssl = $this->plan('ssl');
        $vps = $this->plan('vps');
        $this->get(route('abonnements.commande', $ssl))->assertOk()->assertSee('Nom de domaine concerné');
        $this->get(route('abonnements.commande', $vps))->assertOk()->assertDontSee('Nom de domaine');
        $this->post(route('abonnements.store', $ssl), [])->assertSessionHasErrors('domaine');
        $this->assertArrayNotHasKey('domaine', $this->post(route('abonnements.store', $vps), [])->getSession()->get('errors')->toArray());
    }

    public function test_les_prix_arretes_attendent_en_brouillon(): void
    {
        $this->assertSame(0, Plan::where('actif', true)->count());
        $this->assertSame('4.99', Plan::where('slug', 'certificat-ssl')->sole()->prix_annuel);
        $this->get('/certificat-ssl')->assertOk()->assertDontSee('4,99')->assertSee('Demander un devis');
        $this->get('/commande/certificat-ssl')->assertNotFound();
    }
}
