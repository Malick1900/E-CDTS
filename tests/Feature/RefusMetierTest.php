<?php

namespace Tests\Feature;

use App\Exceptions\RefusMetier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Le branchement des refus métier (bootstrap/app.php).
 *
 * Ce que ces tests protègent : un refus se dit à l'utilisateur. Sans ce
 * branchement, il retombe en page d'erreur 500 — ou, pire, ne s'affiche nulle
 * part et l'utilisateur croit que son clic n'a pas porté.
 */
class RefusMetierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->post('/_refus', function (): never {
            throw new class('Ce dossier est déjà clos : il ne se modifie plus.') extends RefusMetier {};
        });
    }

    public function test_un_refus_ramene_sur_la_page_avec_sa_raison_en_notification(): void
    {
        $this->from('/dossiers/7')
            ->post('/_refus')
            ->assertRedirect('/dossiers/7')
            ->assertSessionHas('inertia.flash_data.toast.type', 'error')
            ->assertSessionHas('inertia.flash_data.toast.message', 'Ce dossier est déjà clos : il ne se modifie plus.');
    }

    public function test_un_appel_json_recoit_la_raison_et_le_code_du_refus(): void
    {
        $this->postJson('/_refus')
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Ce dossier est déjà clos : il ne se modifie plus.']);
    }

    public function test_un_refus_se_journalise_en_avertissement_et_non_en_erreur(): void
    {
        Log::spy();

        $this->post('/_refus');

        Log::shouldHaveReceived('warning')->once();
        Log::shouldNotHaveReceived('error');
    }
}
