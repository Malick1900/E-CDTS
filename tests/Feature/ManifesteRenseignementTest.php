<?php

namespace Tests\Feature;

use App\Actions\Liquidation\LiquideLeManifeste;
use App\Enums\EtapeDossier;
use App\Enums\EtatManifeste;
use App\Enums\ModeSaisieManifeste;
use App\Enums\Profil;
use App\Enums\RoleClient;
use App\Enums\SensTrafic;
use App\Enums\TypeMarchandise;
use App\Models\Consignataire;
use App\Models\Escale;
use App\Models\Manifeste;
use App\Models\ManifesteBl;
use App\Models\ManifesteConteneur;
use App\Models\ManifesteCorrection;
use App\Models\MouvementNavire;
use App\Models\Navire;
use App\Models\Port;
use App\Models\User;
use Database\Seeders\BaremeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/**
 * Renseigner puis transmettre un manifeste (WF4, phases 4 à 6).
 *
 * Ce que ces tests protègent :
 *
 * 1. **le figement du libellé** — au premier rattachement, le n° de manifeste
 *    devient celui du dossier et ne bouge plus (ADR-0008). Le laisser suivre un
 *    redépôt ferait changer de nom un dossier qui a déjà circulé ;
 * 2. **la pièce probante** — elle vaut preuve de ce qui a été déclaré, et le
 *    CGC rejoue le dépouillement dessus (WF5). Sans elle, la saisie manuelle
 *    n'est opposable à personne ;
 * 3. **les quatre verrous de la transmission**, dont un ne dépend pas du
 *    consignataire : la situation portuaire doit avoir constaté le jalon de son
 *    sens sur une ligne PUBLIÉE (ADR-0009/0013) ;
 * 4. **le sens sans retour** — après transmission, plus rien ne bouge côté
 *    consignataire, sans quoi le dossier changerait sous les yeux de l'agent
 *    qui le dépouille ;
 * 5. **la maille de saisie** — on saisit un connaissement, jamais une ligne de
 *    tableau : poids et volume appartiennent au BL (MANIFESTE-XML.md).
 */
class ManifesteRenseignementTest extends TestCase
{
    use RefreshDatabase;

    private Port $port;

    private Consignataire $consignataire;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BaremeSeeder::class);

        $this->port = Port::factory()->create([
            'code' => 'GAOWE',
            'name' => 'Owendo',
            'prefixe_numerotation' => 'OWD',
        ]);

        $this->consignataire = Consignataire::factory()->create();
        $this->agent = User::factory()->create([
            'consignataire_id' => $this->consignataire->id,
        ]);
        $this->agent->syncRoles([RoleClient::Agent->value]);
    }

    private function interne(Profil $profil): User
    {
        $user = User::factory()->create();
        $user->assignRole($profil->value);

        return $user;
    }

    /**
     * Un dossier ouvert. `$verrouOuvert` inscrit d'abord le navire à la
     * situation portuaire : le rapprochement se fait au crochet `created` de
     * l'escale, donc la ligne doit exister avant elle (ADR-0042).
     */
    private function dossier(
        SensTrafic $sens = SensTrafic::Import,
        bool $verrouOuvert = false,
        string $nomDuNavire = 'MSC LIPSIA III',
    ): Escale {
        $navire = Navire::factory()->create(['name' => $nomDuNavire]);
        $voyage = '26-'.fake()->unique()->numerify('###').'S';

        if ($verrouOuvert) {
            MouvementNavire::factory()
                ->{$sens === SensTrafic::Import ? 'aQuai' : 'sorti'}()
                ->create([
                    'port_id' => $this->port->id,
                    'navire_id' => $navire->id,
                    'voyage' => $voyage,
                    'sens' => $sens,
                    'publiee_at' => now()->subHour(),
                ]);
        }

        return Escale::factory()->create([
            'consignataire_id' => $this->consignataire->id,
            'navire_id' => $navire->id,
            'port_id' => $this->port->id,
            'voyage' => $voyage,
            'sens' => $sens,
            'etape' => EtapeDossier::Ouvert,
        ]);
    }

    /**
     * La fixture, calee sur le voyage du dossier.
     *
     * Le navire ne bouge pas — les dossiers de ce test portent tous le MSC
     * LIPSIA III —, mais le voyage est tire a chaque ouverture, et l'import
     * refuse desormais un fichier qui ne correspond pas (ADR-0046).
     */
    private function fichierXml(Escale $escale): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'GA110438MDS.xml',
            str_replace(
                '<Voyage_number>26-114S</Voyage_number>',
                '<Voyage_number>'.$escale->voyage.'</Voyage_number>',
                (string) file_get_contents(base_path('tests/Fixtures/manifestes/import-mixte.xml')),
            ),
        );
    }

    /**
     * La fixture d'export de bois conventionnel (GRANDE GHANA · GGH0426),
     * calée sur le voyage du dossier comme la précédente.
     */
    private function fichierBois(Escale $escale): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'GGH0426MDS.xml',
            str_replace(
                '<Voyage_number>GGH0426</Voyage_number>',
                '<Voyage_number>'.$escale->voyage.'</Voyage_number>',
                (string) file_get_contents(base_path('tests/Fixtures/manifestes/export-bois-conventionnel.xml')),
            ),
        );
    }

    /**
     * La fixture du roulier GRANDE ARGENTINA · GAR0526 — 67 connaissements
     * d'import, tous hors conteneur, calée sur le voyage du dossier.
     */
    private function fichierRoulier(Escale $escale): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'GAR0526MDS.xml',
            str_replace(
                '<Voyage_number>GAR0526</Voyage_number>',
                '<Voyage_number>'.$escale->voyage.'</Voyage_number>',
                (string) file_get_contents(base_path('tests/Fixtures/manifestes/import-roulier.xml')),
            ),
        );
    }

    /** Un connaissement saisi à la main, dans sa forme minimale valable. */
    private function connaissement(array $ecarts = []): array
    {
        return array_replace([
            'reference' => 'MSCUAB999888',
            'expediteur' => 'ANVERS TRADING NV',
            'destinataire' => 'ETS NDONG',
            'description' => 'RIZ EN SACS',
            'poids_brut_kg' => 24000,
            'volume_m3' => null,
            'colis' => 480,
            'hors_conteneur' => false,
            'conteneurs' => [
                ['reference' => 'MSCU1112223', 'taille' => 40, 'colis' => 480, 'tare_kg' => 3800],
            ],
        ], $ecarts);
    }

    /*
     * ── Phase 5 — l'import XML AWMDS ─────────────────────────────────────
     */

    public function test_l_apercu_resume_le_segment_general_sans_rien_ecrire(): void
    {
        // Regarder n'est pas déposer. L'aperçu lit le fichier, le confronte au
        // dossier et rend le segment général — mais il ne crée pas de
        // manifeste et ne laisse rien sur le disque : le navigateur garde le
        // fichier jusqu'à la confirmation.
        $escale = $this->dossier();
        $cle = 'inertia.flash_data.apercuManifeste';

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml/apercu", [
                'fichier' => $this->fichierXml($escale),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas($cle.'.enTete.navire', 'MSC LIPSIA III')
            ->assertSessionHas($cle.'.enTete.bureau', 'OW100')
            ->assertSessionHas($cle.'.enTete.dateArrivee', '2026-08-20')
            ->assertSessionHas($cle.'.enTete.portDestination', 'GAOWE')
            ->assertSessionHas($cle.'.contenu.bls', 4)
            ->assertSessionHas($cle.'.contenu.conteneurs', 3)
            // La fixture porte un conteneur groupé — 4 lignes pour 3 boîtes.
            // Le fichier est conforme ; le groupage se dit quand même, parce
            // qu'il change ce qui sera facturé (ADR-0049). Son bitume pèse
            // une tonne : invraisemblable pour du vrac, et dit aussi (ADR-0054).
            ->assertSessionHas(
                $cle.'.reserves',
                fn (array $reserves): bool => count($reserves) === 2
                    && str_contains($reserves[0], 'groupé')
                    && str_contains($reserves[1], 'moins de 100 t'),
            );

        $this->assertNull($escale->fresh()->manifeste);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_l_apercu_refuse_ce_que_l_import_refuserait(): void
    {
        // L'aperçu n'assouplit aucun contrôle, il les avance : un fichier
        // déposé sur le mauvais dossier est renvoyé ici, avant que le
        // consignataire n'ait rien engagé.
        $escale = $this->dossier();

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml/apercu", [
                'fichier' => $this->fichierXml($this->dossier()),
            ])
            ->assertSessionHasErrors('fichier')
            ->assertSessionMissing('inertia.flash_data.apercuManifeste');
    }

    public function test_l_apercu_signale_un_ecart_de_conformite_sans_fermer_la_porte(): void
    {
        // `Date_of_arrival` est la date RÉELLE d'arrivée (CGC, 2026-08-27) :
        // elle se confronte à l'accostage constaté par la conférence. L'écart
        // se dit — et l'import reste possible, parce que le référentiel n'est
        // pas toujours à jour et qu'on ne punit pas le déclarant pour cela.
        $escale = $this->dossier(verrouOuvert: true);
        $escale->mouvementNavire?->update(['eta' => '2026-08-22 08:00:00']);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml/apercu", [
                'fichier' => $this->fichierXml($escale),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas(
                'inertia.flash_data.apercuManifeste.reserves',
                // Trois réserves : le groupage et le bitume trop léger que la
                // fixture porte, et l'écart d'arrivée que ce test examine.
                fn (array $reserves): bool => count($reserves) === 3
                    && str_contains(implode(' ', $reserves), '22/08/2026'),
            );
    }

    public function test_l_import_xml_deplie_le_manifeste_et_fige_le_libelle_du_dossier(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierXml($escale),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $manifeste = $escale->fresh()->manifeste;

        $this->assertNotNull($manifeste);
        $this->assertSame(ModeSaisieManifeste::Xml, $manifeste->mode_saisie);
        $this->assertSame(4, $manifeste->bls()->count());

        // Le numéro n'est pas saisi : e-CDTS l'attribue, dans la forme des
        // manifestes gabonais réels (ADR-0046).
        $this->assertMatchesRegularExpression('/^\\d{4} M \\d{5}$/', (string) $manifeste->numero);

        // Un import est acquis d'un coup : le libellé du dossier cesse d'être
        // provisoire aussitôt, et l'étape avance.
        $escale->refresh();
        $this->assertSame($manifeste->numero, $escale->numero_affiche);
        $this->assertNotNull($escale->numero_fige_le);
        $this->assertSame(EtapeDossier::Manifeste, $escale->etape);
    }

    /**
     * Un manifeste de bois d'export part qualifié, sans qu'on y touche.
     *
     * C'était le dépouillement le plus coûteux du lot : dix-neuf
     * connaissements hors conteneur, donc dix-neuf qualifications à la main,
     * alors que chacun nomme son essence en toutes lettres. Le lexique les lit
     * (ADR-0047) et ne laisse que ce que le fichier tait vraiment.
     */
    public function test_l_import_xml_qualifie_seul_le_bois_a_l_export(): void
    {
        $escale = $this->dossier(SensTrafic::Export, nomDuNavire: 'GRANDE GHANA');

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierBois($escale),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $bls = $escale->fresh()->manifeste->bls;
        $this->assertCount(19, $bls);

        // Dix-huit nomment leur essence ou la forme du produit. Le
        // dix-neuvième n'a pas de description du tout : le fichier ne dit pas
        // ce que c'est, et on ne le devine pas.
        $qualifies = $bls->whereNotNull('type_marchandise');
        $this->assertCount(18, $qualifies);
        $this->assertTrue(
            $qualifies->every(
                fn (ManifesteBl $bl): bool => $bl->type_marchandise === TypeMarchandise::BoisConventionnel,
            ),
            'Un connaissement de bois conventionnel a reçu un autre type.',
        );
    }

    /**
     * Un roulier part qualifié, et ses véhicules comptés (ADR-0052).
     *
     * Le fichier annonce zéro colis partout : le tourisme, facturé à l'unité,
     * n'avait pas d'assiette. Les châssis listés en tiennent lieu. Ne reste
     * à la main que ce que le fichier tait : un BL de véhicules sans liste de
     * châssis.
     */
    public function test_l_import_xml_qualifie_et_compte_les_vehicules_d_un_roulier(): void
    {
        $escale = $this->dossier(nomDuNavire: 'GRANDE ARGENTINA');

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierRoulier($escale),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $bls = $escale->fresh()->manifeste->bls;
        $this->assertCount(67, $bls);

        $tourisme = $bls->where('type_marchandise', TypeMarchandise::VehiculeTourisme);
        $utilitaires = $bls->where('type_marchandise', TypeMarchandise::VehiculeUtilitaire);
        $this->assertCount(54, $tourisme);
        $this->assertCount(10, $utilitaires);
        // Les deux lots qui ne sont pas des véhicules entrent dans le
        // conventionnel ; seul reste le BL de véhicules sans châssis.
        $this->assertSame(
            ['S329762319', 'S330082413'],
            $bls->where('type_marchandise', TypeMarchandise::Conventionnel)->pluck('reference')->sort()->values()->all(),
        );
        $this->assertSame(['S329856487'], $bls->whereNull('type_marchandise')->pluck('reference')->all());

        // Le colis déclaré reste ce qu'il est ; le compte vit à côté.
        $this->assertSame(366, (int) $bls->sum('vehicules'));
        $this->assertSame(0, (int) $bls->sum('colis'));
    }

    /**
     * Le volume que le fichier tait se saisit — une correction comme une
     * autre, tracée face à la pièce (ADR-0054, ADR-0055).
     *
     * Le bois se facture au mètre cube : sans volume, la ligne ne se chiffre
     * jamais, et la transmission reste fermée tant qu'il manque.
     */
    public function test_le_consignataire_complete_le_volume_que_le_fichier_tait(): void
    {
        $escale = $this->dossier(SensTrafic::Export, nomDuNavire: 'GRANDE GHANA');
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierBois($escale),
        ]);

        [$muet] = $escale->fresh()->manifeste->bls->whereNotNull('type_marchandise')->values()->all();
        // Le profil SAGA du GFS RHEA : du bois, et pas de volume.
        $muet->update(['volume_m3' => 0]);

        // Typé bois, mais sans volume : la ligne reste à qualifier, et la
        // transmission est bloquée. Le bois ne se facture jamais au poids.
        // (L'autre ligne à qualifier est le BL sans désignation de la fixture.)
        $avant = app(LiquideLeManifeste::class)->handle($escale->fresh()->manifeste);
        $this->assertSame(2, $avant['totaux']->aQualifier);
        $this->assertNotEmpty($escale->fresh()->manifeste->obstaclesALaTransmission(
            $avant['totaux']->aQualifier,
            $avant['totaux']->lignes,
        ));

        $this->corriger($escale, $muet, 'volume_m3', 'beaucoup')->assertSessionHasErrors('connaissement.volume_m3');
        $this->corriger($escale, $muet, 'volume_m3', 46.1)->assertSessionHasNoErrors();

        $this->assertSame('46.100', $muet->fresh()->volume_m3);
        $this->assertSame(1, app(LiquideLeManifeste::class)->handle($escale->fresh()->manifeste)['totaux']->aQualifier);
        $this->assertDatabaseHas('manifeste_corrections', [
            'manifeste_bl_id' => $muet->id,
            'champ' => 'volume_m3',
            'valeur_lue' => '0.000',
            'valeur_corrigee' => '46.100',
            'user_id' => $this->agent->id,
        ]);
    }

    /**
     * Corriger la désignation relance le classement — sauf là où quelqu'un a
     * choisi la catégorie à la main (ADR-0055).
     */
    public function test_corriger_la_designation_relance_le_classement_sauf_choix_humain(): void
    {
        $escale = $this->dossier(SensTrafic::Export, nomDuNavire: 'GRANDE GHANA');
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierBois($escale),
        ]);
        [$auto, $choisi] = $escale->fresh()->manifeste->bls->whereNotNull('type_marchandise')->values()->all();
        $lue = $auto->description;

        // Proposé bois par le système : la correction le reclasse.
        $this->corriger($escale, $auto, 'description', 'STEEL BEAMS')->assertSessionHasNoErrors();
        $this->assertSame(TypeMarchandise::Conventionnel, $auto->fresh()->type_marchandise);
        $this->assertDatabaseHas('manifeste_corrections', [
            'manifeste_bl_id' => $auto->id,
            'champ' => 'description',
            'valeur_lue' => $lue,
            'valeur_corrigee' => 'STEEL BEAMS',
        ]);

        // Choisi à la main : la correction n'y touche pas.
        $this->actingAs($this->agent)->patch("/dossiers/{$escale->id}/manifeste/qualification", [
            'cle' => 'v:'.$choisi->id,
            'type' => TypeMarchandise::VracSolide->value,
        ]);
        $this->corriger($escale, $choisi, 'description', 'STEEL BEAMS')->assertSessionHasNoErrors();
        $this->assertSame(TypeMarchandise::VracSolide, $choisi->fresh()->type_marchandise);
    }

    /**
     * Tout se corrige sauf le montant ; et un n° de BL ne se corrige pas en un
     * n° déjà pris — ce serait fabriquer un doublon.
     */
    public function test_le_montant_ne_se_corrige_pas_ni_un_n_de_bl_deja_pris(): void
    {
        $escale = $this->dossier(SensTrafic::Export, nomDuNavire: 'GRANDE GHANA');
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierBois($escale),
        ]);
        [$premier, $second] = $escale->fresh()->manifeste->bls->values()->all();
        $origine = $premier->reference;

        $this->corriger($escale, $premier, 'montant', 1)->assertSessionHasErrors('connaissement');
        $this->corriger($escale, $premier, 'reference', $second->reference)->assertSessionHasErrors('connaissement.reference');

        // Deux corrections du même champ : la valeur du fichier reste celle de
        // la première.
        $this->corriger($escale, $premier, 'reference', 'S000000001')->assertSessionHasNoErrors();
        $this->corriger($escale, $premier, 'reference', 'S000000002')->assertSessionHasNoErrors();

        $this->assertSame('S000000002', $premier->fresh()->reference);
        $this->assertSame(
            [$origine, 'S000000001'],
            ManifesteCorrection::query()->where('manifeste_bl_id', $premier->id)->orderBy('id')->pluck('valeur_lue')->all(),
        );
    }

    /** La taille corrigée d'une boîte change sa catégorie proposée — le froid reste. */
    public function test_corriger_la_taille_d_une_boite_la_reclasse(): void
    {
        $escale = $this->dossier();
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);
        $boite = ManifesteConteneur::query()->where('reference', 'MSCU1234567')->firstOrFail();
        $this->assertSame(TypeMarchandise::Conteneur40F, $boite->type_marchandise);

        $this->actingAs($this->agent)
            ->patch("/dossiers/{$escale->id}/manifeste/connaissements/{$boite->manifeste_bl_id}/ligne", [
                'conteneur' => ['id' => $boite->id, 'taille' => 20],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(TypeMarchandise::Conteneur20F, $boite->fresh()->type_marchandise);
        $this->assertDatabaseHas('manifeste_corrections', [
            'manifeste_conteneur_id' => $boite->id,
            'champ' => 'conteneur.taille',
            'valeur_lue' => '40',
            'valeur_corrigee' => '20',
        ]);
    }

    /**
     * La fiche d'une ligne enregistre tout d'un coup — connaissement et boîte —,
     * une trace par champ qui a bougé ; la boîte d'un autre connaissement lui
     * est fermée.
     */
    public function test_la_fiche_d_une_ligne_enregistre_plusieurs_champs_d_un_coup(): void
    {
        $escale = $this->dossier();
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);
        $boite = ManifesteConteneur::query()->where('reference', 'MSCU1234567')->firstOrFail();
        $bl = $boite->bl;
        $etrangere = ManifesteConteneur::query()->where('manifeste_bl_id', '!=', $bl->id)->firstOrFail();
        $url = "/dossiers/{$escale->id}/manifeste/connaissements/{$bl->id}/ligne";

        $this->actingAs($this->agent)
            ->patch($url, ['conteneur' => ['id' => $etrangere->id, 'taille' => 20]])
            ->assertSessionHasErrors('conteneur.id');

        $this->actingAs($this->agent)->patch($url, [
            'connaissement' => ['expediteur' => '  SOCIETE CORRIGEE  ', 'poids_brut_kg' => 12345, 'destinataire' => $bl->destinataire],
            'conteneur' => ['id' => $boite->id, 'reference' => 'MSCU7654321'],
        ])->assertSessionHasNoErrors();

        $this->assertSame('SOCIETE CORRIGEE', $bl->fresh()->expediteur);
        $this->assertSame(12345, $bl->fresh()->poids_brut_kg);
        $this->assertSame('MSCU7654321', $boite->fresh()->reference);
        // Le destinataire renvoyé tel quel n'a pas bougé : pas de trace.
        $this->assertEqualsCanonicalizing(
            ['expediteur', 'poids_brut_kg', 'conteneur.reference'],
            ManifesteCorrection::query()->where('manifeste_bl_id', $bl->id)->pluck('champ')->all(),
        );
    }

    /**
     * Un manifeste importé gagne ou perd un connaissement, et la trace le dit ;
     * le formulaire qui réécrit tout sans trace lui reste fermé.
     */
    public function test_ajouter_ou_supprimer_un_connaissement_importe_se_consigne(): void
    {
        $escale = $this->dossier();
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);
        $url = "/dossiers/{$escale->id}/manifeste/connaissements";
        $doublon = $escale->fresh()->manifeste->bls->first();

        $this->actingAs($this->agent)->put("{$url}/{$doublon->id}", $this->connaissement())
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame($doublon->poids_brut_kg, $doublon->fresh()->poids_brut_kg);

        $this->actingAs($this->agent)->delete("{$url}/{$doublon->id}")->assertRedirect();
        $suppression = ManifesteCorrection::query()->where('champ', ManifesteCorrection::SUPPRESSION)->sole();
        $this->assertSame($doublon->reference, $suppression->bl_reference);
        $this->assertSame($doublon->reference, json_decode((string) $suppression->valeur_lue, true)['reference']);

        $this->actingAs($this->agent)->post($url, $this->connaissement())->assertRedirect();
        $this->assertDatabaseHas('manifeste_corrections', [
            'champ' => ManifesteCorrection::AJOUT,
            'valeur_corrigee' => 'MSCUAB999888',
        ]);
    }

    /** En saisie manuelle, il n'y a pas de fichier à confronter : rien à tracer. */
    public function test_corriger_une_saisie_manuelle_ne_laisse_pas_de_trace(): void
    {
        $escale = $this->dossier();
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/saisie");
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement());
        $bl = $escale->fresh()->manifeste->bls->sole();

        $this->corriger($escale, $bl, 'poids_brut_kg', 25000)->assertSessionHasNoErrors();

        $this->assertSame(25000, $bl->fresh()->poids_brut_kg);
        $this->assertSame(0, ManifesteCorrection::query()->count());
    }

    /**
     * Le même n° de BL deux fois : doublon certain, signalé dès l'aperçu et
     * marqué dans le tableau, que l'on filtre.
     */
    public function test_un_doublon_se_signale_a_l_apercu_et_dans_le_tableau(): void
    {
        $escale = $this->dossier();
        $xml = (string) $this->fichierXml($escale)->get();
        $premier = substr($xml, strpos($xml, '<Bol_segment>'), strpos($xml, '</Bol_segment>') + 14 - strpos($xml, '<Bol_segment>'));
        $avecDoublon = UploadedFile::fake()->createWithContent(
            'doublon.xml',
            str_replace(
                ['<Total_number_of_bols>4</Total_number_of_bols>', $premier],
                ['<Total_number_of_bols>5</Total_number_of_bols>', $premier.$premier],
                $xml,
            ),
        );

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml/apercu", ['fichier' => $avecDoublon])
            ->assertSessionHas(
                'inertia.flash_data.apercuManifeste.reserves',
                fn (array $reserves): bool => str_contains(implode(' ', $reserves), 'doublon certain'),
            );

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", ['fichier' => $avecDoublon]);

        $this->actingAs($this->agent)
            ->get("/dossiers/{$escale->id}/manifeste?type=doublons")
            ->assertInertia(fn ($page) => $page
                ->where('manifeste.filtres.type', 'doublons')
                ->where('manifeste.lignes.0.doublon', 'certain'));
    }

    /**
     * Les colis du connaissement disent s'il reste de la marchandise à côté
     * des boîtes : la correction rejoue la règle de l'import. MSCUAB123456
     * déclare 800 colis, tous dans ses deux boîtes.
     */
    public function test_corriger_les_colis_recalcule_la_part_hors_conteneur(): void
    {
        $escale = $this->dossier();
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);
        $manifeste = $escale->fresh()->manifeste;
        $bl = $manifeste->bls()->where('reference', 'MSCUAB123456')->sole();
        $aQualifier = fn (): int => app(LiquideLeManifeste::class)->handle($manifeste->fresh())['totaux']->aQualifier;
        $avant = $aQualifier();
        $this->assertFalse($bl->hors_conteneur);

        // 100 colis de plus que les boîtes : une part voyage à côté, à qualifier.
        $this->corriger($escale, $bl, 'colis', 900)->assertSessionHasNoErrors();
        $this->assertTrue($bl->fresh()->hors_conteneur);
        $this->assertSame($avant + 1, $aQualifier());

        // Ramenés au compte des boîtes : la part fantôme disparaît.
        $this->corriger($escale, $bl, 'colis', 800)->assertSessionHasNoErrors();
        $this->assertFalse($bl->fresh()->hors_conteneur);
        $this->assertSame($avant, $aQualifier());

        // Sans boîte, tout le connaissement reste hors conteneur.
        $vrac = $manifeste->bls()->whereDoesntHave('conteneurs')->firstOrFail();
        $this->corriger($escale, $vrac, 'colis', 1)->assertSessionHasNoErrors();
        $this->assertTrue($vrac->fresh()->hors_conteneur);
    }

    /** Corriger un champ d'un connaissement depuis la fiche de sa ligne — la route de l'écran. */
    private function corriger(Escale $escale, ManifesteBl $bl, string $champ, mixed $valeur): TestResponse
    {
        return $this->actingAs($this->agent)->patch(
            "/dossiers/{$escale->id}/manifeste/connaissements/{$bl->id}/ligne",
            ['connaissement' => [$champ => $valeur]],
        );
    }

    /**
     * Le bois est mono-sens : le lexique ne doit jamais courir à l'import.
     *
     * Un contreplaqué importé tombe en « autres marchandises en
     * conventionnel » (BAREME-CDTS §Règles de la liste) — le qualifier « bois »
     * le rattacherait à des lignes qui n'existent pas dans ce sens.
     */
    public function test_l_import_ne_qualifie_jamais_de_bois_a_l_entree(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        // Le bitume en vrac de la fixture se qualifie (ADR-0053) ; aucune
        // ligne, en revanche, ne doit recevoir un type de bois.
        foreach ($escale->fresh()->manifeste->bls as $bl) {
            $this->assertNotContains(
                $bl->type_marchandise,
                [TypeMarchandise::BoisConventionnel, TypeMarchandise::BoisConteneurise],
            );
        }
    }

    public function test_l_import_conserve_le_fichier_comme_piece_probante(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        $manifeste = $escale->fresh()->manifeste;

        $this->assertSame('GA110438MDS.xml', $manifeste->piece_jointe_nom);
        $this->assertTrue($manifeste->pieceProbantePresente());
        Storage::disk('local')->assertExists($manifeste->piece_jointe_chemin);
    }

    public function test_l_import_prequalifie_les_boites_dont_la_taille_est_lisible(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        $premier = $escale->fresh()->manifeste->bls()->orderBy('ligne_numero')->first();
        $boites = $premier->conteneurs()->orderBy('id')->get();

        // « FROZEN CHICKEN QUARTERS -18C » : la description dit le froid, la
        // taille dit le forfait. C'est toute la pré-qualification.
        $this->assertSame(TypeMarchandise::Conteneur40F, $boites[0]->type_marchandise);
        $this->assertSame(TypeMarchandise::Conteneur20F, $boites[1]->type_marchandise);
    }

    public function test_l_import_refuse_un_fichier_dont_le_sens_n_est_pas_celui_du_dossier(): void
    {
        $escale = $this->dossier(SensTrafic::Export);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierXml($escale),
            ])
            ->assertSessionHasErrors('fichier');

        $this->assertNull($escale->fresh()->manifeste);
    }

    public function test_un_import_refuse_ne_laisse_aucune_trace_sur_le_disque(): void
    {
        $escale = $this->dossier(SensTrafic::Export);

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_l_import_refuse_un_fichier_ouvert_sur_un_autre_voyage(): void
    {
        $escale = $this->dossier();

        // Le fichier annonce 26-114S ; le dossier a tiré un autre voyage.
        $fichier = UploadedFile::fake()->createWithContent(
            'GA110438MDS.xml',
            (string) file_get_contents(base_path('tests/Fixtures/manifestes/import-mixte.xml')),
        );

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml", ['fichier' => $fichier])
            ->assertSessionHasErrors('fichier');

        $this->assertNull($escale->fresh()->manifeste);
    }

    public function test_l_import_refuse_un_fichier_ouvert_sur_un_autre_navire(): void
    {
        $escale = $this->dossier();
        $fichier = $this->fichierXml($escale);
        $escale->navire->update(['name' => 'ATLANTIC HARRIER']);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/xml", ['fichier' => $fichier])
            ->assertSessionHasErrors('fichier');

        $this->assertNull($escale->fresh()->manifeste);
    }

    public function test_un_dossier_ne_recoit_qu_un_manifeste(): void
    {
        $escale = $this->dossier();
        Manifeste::factory()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)
            ->from("/dossiers/{$escale->id}/manifeste")
            ->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierXml($escale),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas('inertia.flash_data.toast.type', 'error')
            ->assertSessionHas(
                'inertia.flash_data.toast.message',
                "Ce dossier a déjà son manifeste : un dossier n'en porte qu'un. Tant qu'il n'est pas transmis, « Reprendre à zéro » permet d'en déposer un autre.",
            );

        $this->assertSame(1, Manifeste::query()->where('escale_id', $escale->id)->count());
    }

    public function test_un_interne_cgc_ne_depose_pas_de_manifeste(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->interne(Profil::AgentDepouilleur))
            ->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierXml($escale),
            ])
            ->assertForbidden();
    }

    /*
     * ── Phase 4 — la saisie manuelle et son PDF probant ──────────────────
     */

    public function test_la_saisie_manuelle_ouvre_un_manifeste_vide_et_sans_numero(): void
    {
        $escale = $this->dossier();

        // Rien n'est demandé au consignataire : le numéro n'est pas à lui de
        // le fournir, et il n'est pas encore dû (ADR-0046).
        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/saisie")
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $escale->refresh();

        $this->assertSame(ModeSaisieManifeste::Manuel, $escale->manifeste->mode_saisie);
        $this->assertSame(0, $escale->manifeste->bls()->count());
        $this->assertNull($escale->manifeste->numero);

        // Le dossier reste sous son numéro provisoire — la saisie n'est pas
        // close —, mais son étape avance : il a bien reçu un manifeste.
        $this->assertTrue($escale->numeroProvisoire());
        $this->assertSame(EtapeDossier::Manifeste, $escale->etape);
    }

    public function test_un_connaissement_se_saisit_avec_ses_boites(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement())
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $bl = $manifeste->bls()->first();

        $this->assertSame('MSCUAB999888', $bl->reference);
        // Les assiettes vivent au connaissement, jamais par boîte.
        $this->assertSame(24000, $bl->poids_brut_kg);
        $this->assertSame(480, $bl->colis);
        $this->assertSame(1, $bl->conteneurs()->count());
        $this->assertSame(40, $bl->conteneurs()->first()->taille);
    }

    public function test_un_connaissement_sans_boite_ni_part_hors_conteneur_est_refuse(): void
    {
        $escale = $this->dossier();
        Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        // Il ne produirait aucune ligne : rien à qualifier, rien à facturer.
        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement([
                'conteneurs' => [],
                'hors_conteneur' => false,
            ]))
            ->assertSessionHasErrors('conteneurs');
    }

    public function test_un_connaissement_de_vrac_se_saisit_sans_aucune_boite(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement([
            'conteneurs' => [],
            'hors_conteneur' => true,
        ]));

        $bl = $manifeste->bls()->first();

        $this->assertTrue($bl->hors_conteneur);
        $this->assertSame(0, $bl->conteneurs()->count());
    }

    /**
     * La saisie manuelle n'est qu'une autre voie d'entrée : la règle est celle
     * de l'import. Une boîte de grumes à l'export se pré-qualifie en bois, et
     * non au forfait de sa taille (ADR-0047).
     */
    public function test_la_saisie_manuelle_qualifie_le_bois_comme_l_import(): void
    {
        $escale = $this->dossier(SensTrafic::Export);
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement([
                'description' => 'GRUMES OKOUME',
            ]))
            ->assertSessionHasNoErrors();

        $bl = $manifeste->bls()->with('conteneurs')->sole();

        $this->assertSame(TypeMarchandise::BoisConteneurise, $bl->conteneurs->sole()->type_marchandise);
        $this->assertSame(TypeMarchandise::BoisConteneurise, $bl->type_marchandise);
    }

    /** La part hors conteneur saisie à la main reçoit la proposition de l'import (ADR-0052). */
    public function test_la_saisie_manuelle_propose_la_part_hors_conteneur_comme_l_import(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement([
                'conteneurs' => [],
                'hors_conteneur' => true,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(TypeMarchandise::Sacherie, $manifeste->bls()->sole()->type_marchandise);
    }

    public function test_corriger_un_connaissement_preserve_les_qualifications_deja_posees(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)->post(
            "/dossiers/{$escale->id}/manifeste/connaissements",
            $this->connaissement(),
        );

        $bl = $manifeste->bls()->first();
        $boite = $bl->conteneurs()->first();
        $boite->update(['type_marchandise' => TypeMarchandise::Conteneur40S]);

        // Corriger le tonnage du BL ne doit pas faire retomber sa boîte en
        // « à qualifier » : ce serait perdre un travail déjà fait.
        $this->actingAs($this->agent)->put(
            "/dossiers/{$escale->id}/manifeste/connaissements/{$bl->id}",
            $this->connaissement(['poids_brut_kg' => 25500]),
        );

        $bl->refresh();

        $this->assertSame(25500, $bl->poids_brut_kg);
        $this->assertSame(
            TypeMarchandise::Conteneur40S,
            $bl->conteneurs()->first()->type_marchandise,
        );
    }

    public function test_retirer_un_connaissement_emporte_ses_boites(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $this->actingAs($this->agent)->post(
            "/dossiers/{$escale->id}/manifeste/connaissements",
            $this->connaissement(),
        );

        $bl = $manifeste->bls()->first();

        $this->actingAs($this->agent)
            ->delete("/dossiers/{$escale->id}/manifeste/connaissements/{$bl->id}")
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $this->assertDatabaseMissing('manifeste_bls', ['id' => $bl->id]);
        $this->assertDatabaseMissing('manifeste_conteneurs', ['manifeste_bl_id' => $bl->id]);
    }

    public function test_un_connaissement_d_un_autre_manifeste_n_existe_pas(): void
    {
        $mien = $this->dossier();
        Manifeste::factory()->manuel()->create(['escale_id' => $mien->id]);

        $autre = Manifeste::factory()->manuel()->create();
        $etranger = ManifesteBl::factory()->create(['manifeste_id' => $autre->id]);

        $this->actingAs($this->agent)
            ->delete("/dossiers/{$mien->id}/manifeste/connaissements/{$etranger->id}")
            ->assertNotFound();
    }

    public function test_le_pdf_probant_se_joint_puis_se_telecharge(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->create([
            'escale_id' => $escale->id,
            'mode_saisie' => ModeSaisieManifeste::Manuel,
        ]);

        $this->assertFalse($manifeste->pieceProbantePresente());

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/piece", [
                'fichier' => UploadedFile::fake()->create('Manifeste.pdf', 300, 'application/pdf'),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $manifeste->refresh();

        $this->assertSame('Manifeste.pdf', $manifeste->piece_jointe_nom);
        Storage::disk('local')->assertExists($manifeste->piece_jointe_chemin);

        $this->actingAs($this->agent)
            ->get("/dossiers/{$escale->id}/manifeste/piece")
            ->assertOk()
            ->assertDownload('Manifeste.pdf');
    }

    public function test_l_agent_cgc_telecharge_la_piece_pour_controler_sur_piece(): void
    {
        $escale = $this->dossier();
        Manifeste::factory()->create([
            'escale_id' => $escale->id,
            'mode_saisie' => ModeSaisieManifeste::Manuel,
        ]);

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/piece", [
            'fichier' => UploadedFile::fake()->create('Manifeste.pdf', 120, 'application/pdf'),
        ]);

        // Le contrôle sur pièce est le geste du CGC (WF5) : il doit pouvoir
        // ouvrir le PDF depuis l'écran de dépouillement.
        $this->actingAs($this->interne(Profil::AgentDepouilleur))
            ->get("/dossiers/{$escale->id}/manifeste/piece")
            ->assertOk();
    }

    public function test_la_piece_d_un_import_xml_ne_se_retire_pas(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        // Elle EST le fichier qui a produit le tableau : la retirer laisserait
        // un manifeste déplié sans rien qui l'atteste.
        $this->actingAs($this->agent)
            ->from("/dossiers/{$escale->id}/manifeste")
            ->delete("/dossiers/{$escale->id}/manifeste/piece")
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertNotNull($escale->fresh()->manifeste->piece_jointe_chemin);
    }

    /**
     * Ce que le retrait interdit, le remplacement ne doit pas le permettre :
     * l'écran cache le bouton en mode XML, mais le serveur, lui, doit refuser.
     * Sans quoi un PDF quelconque prend la place du fichier qui fait foi.
     */
    public function test_la_piece_d_un_import_xml_ne_se_remplace_pas(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);
        $xml = $escale->fresh()->manifeste->piece_jointe_chemin;

        $this->actingAs($this->agent)
            ->from("/dossiers/{$escale->id}/manifeste")
            ->post("/dossiers/{$escale->id}/manifeste/piece", [
                'fichier' => UploadedFile::fake()->create('Autre.pdf', 300, 'application/pdf'),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertSame($xml, $escale->fresh()->manifeste->piece_jointe_chemin);
        Storage::disk('local')->assertExists($xml);
    }

    /**
     * Le disque qui refuse d'écrire ne doit rien laisser croire : ni « joint
     * au dossier », ni une pièce précédente dont la référence s'efface alors
     * que le fichier reste sur le disque.
     */
    public function test_un_pdf_que_le_disque_refuse_ne_remplace_rien(): void
    {
        $escale = $this->dossier();
        $disque = Storage::disk('local');
        $disque->put('manifestes/ancienne.pdf', '%PDF-1.4');
        $manifeste = Manifeste::factory()->create([
            'escale_id' => $escale->id,
            'mode_saisie' => ModeSaisieManifeste::Manuel,
            'piece_jointe_chemin' => 'manifestes/ancienne.pdf',
            'piece_jointe_nom' => 'Ancienne.pdf',
            'piece_jointe_octets' => 8,
        ]);
        $this->leDisqueRefuseDEcrire();

        $this->actingAs($this->agent)
            ->from("/dossiers/{$escale->id}/manifeste")
            ->post("/dossiers/{$escale->id}/manifeste/piece", [
                'fichier' => UploadedFile::fake()->create('Nouvelle.pdf', 300, 'application/pdf'),
            ])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas('inertia.flash_data.toast.type', 'error')
            ->assertSessionHas(
                'inertia.flash_data.toast.message',
                '« Nouvelle.pdf » n’a pas pu être enregistré : rien n’a été modifié. Réessayez dans un instant ; si l’échec persiste, signalez-le à l’administrateur.',
            );

        $manifeste->refresh();
        $this->assertSame('manifestes/ancienne.pdf', $manifeste->piece_jointe_chemin);
        $this->assertSame('Ancienne.pdf', $manifeste->piece_jointe_nom);
        $disque->assertExists('manifestes/ancienne.pdf');
    }

    /**
     * Sans le fichier qui fait foi, un manifeste importé ne pourrait plus
     * jamais être transmis — et l'écran n'offre pas de joindre une pièce en
     * mode XML. Mieux vaut ne pas l'ouvrir.
     */
    public function test_un_xml_que_le_disque_refuse_n_ouvre_pas_de_manifeste(): void
    {
        $escale = $this->dossier();
        $this->leDisqueRefuseDEcrire();

        $this->actingAs($this->agent)
            ->from("/dossiers/{$escale->id}/manifeste")
            ->post("/dossiers/{$escale->id}/manifeste/xml", ['fichier' => $this->fichierXml($escale)])
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertNull($escale->fresh()->manifeste);
    }

    /** `store()` rend `false` quand le disque refuse : le disque `local` ne lève pas. */
    private function leDisqueRefuseDEcrire(): void
    {
        $refuse = Mockery::mock(FilesystemAdapter::class);
        $refuse->shouldReceive('putFileAs')->andReturnFalse();

        Storage::set('local', $refuse);
    }

    /*
     * ── Phase 6 — la transmission au CGC ─────────────────────────────────
     */

    /** Un manifeste prêt à partir : une ligne, qualifiée, avec sa pièce. */
    private function manifestePret(Escale $escale): Manifeste
    {
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);

        $bl = ManifesteBl::factory()->create([
            'manifeste_id' => $manifeste->id,
            'hors_conteneur' => true,
            'conteneurs_annonces' => 0,
            'poids_brut_kg' => 32000,
            'type_marchandise' => TypeMarchandise::Sacherie,
        ]);

        $bl->conteneurs()->delete();

        return $manifeste;
    }

    public function test_la_transmission_verrouille_le_manifeste_et_avance_le_dossier(): void
    {
        $escale = $this->dossier(verrouOuvert: true);
        $manifeste = $this->manifestePret($escale);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $manifeste->refresh();
        $escale->refresh();

        $this->assertSame(EtatManifeste::Transmis, $manifeste->etat);
        $this->assertNotNull($manifeste->transmis_le);
        $this->assertFalse($manifeste->modifiable());
        $this->assertSame(EtapeDossier::Depouillement, $escale->etape);
    }

    public function test_la_transmission_numerote_une_saisie_manuelle_restee_provisoire(): void
    {
        $escale = $this->dossier(verrouOuvert: true);
        $manifeste = $this->manifestePret($escale);

        // Tant que la saisie court, le dossier n'a pas de numéro (ADR-0046).
        $this->assertNull($manifeste->numero);
        $this->assertTrue($escale->numeroProvisoire());

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/transmission");

        $manifeste->refresh();
        $escale->refresh();

        // La saisie est close, donc acquise : elle reçoit son numéro, et le
        // dossier cesse d'être provisoire.
        $this->assertMatchesRegularExpression('/^\\d{4} M \\d{5}$/', (string) $manifeste->numero);
        $this->assertSame($manifeste->numero, $escale->numero_affiche);
        $this->assertNotNull($escale->numero_fige_le);
    }

    public function test_les_numeros_attribues_se_suivent_sans_trou(): void
    {
        $premier = $this->dossier();
        $second = $this->dossier();

        foreach ([$premier, $second] as $escale) {
            $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
                'fichier' => $this->fichierXml($escale),
            ]);
        }

        $numeros = [
            $premier->fresh()->manifeste->numero,
            $second->fresh()->manifeste->numero,
        ];

        $racine = now()->format('Y').' M ';

        $this->assertSame($racine.'00001', $numeros[0]);
        $this->assertSame($racine.'00002', $numeros[1]);
    }

    public function test_la_transmission_est_fermee_tant_qu_une_ligne_reste_a_qualifier(): void
    {
        $escale = $this->dossier(verrouOuvert: true);
        $manifeste = $this->manifestePret($escale);
        $manifeste->bls()->update(['type_marchandise' => null]);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertSessionHas('inertia.flash_data.toast.message', 'Transmission impossible : Une ligne reste à qualifier.');

        $this->assertSame(EtatManifeste::Brouillon, $manifeste->fresh()->etat);
    }

    public function test_la_transmission_est_fermee_sans_piece_probante(): void
    {
        $escale = $this->dossier(verrouOuvert: true);
        $manifeste = $this->manifestePret($escale);
        $manifeste->update([
            'piece_jointe_chemin' => null,
            'piece_jointe_nom' => null,
            'piece_jointe_octets' => null,
        ]);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertSessionHas('inertia.flash_data.toast.message', 'Transmission impossible : Le manifeste PDF justificatif n’est pas joint.');
    }

    public function test_la_transmission_est_fermee_tant_que_la_situation_portuaire_n_a_rien_constate(): void
    {
        // Le quatrième verrou, le seul qui ne dépende pas du consignataire :
        // sans ligne rapprochée et publiée, rien ne part (ADR-0009).
        $escale = $this->dossier();
        $this->manifestePret($escale);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertSessionHas('inertia.flash_data.toast.message', 'Transmission impossible : La situation portuaire n’a pas encore publié l’accostage du navire.');

        $this->assertSame(EtapeDossier::Manifeste, $escale->fresh()->etape);
    }

    public function test_une_ligne_de_situation_non_publiee_n_ouvre_pas_la_transmission(): void
    {
        $navire = Navire::factory()->create();
        $voyage = '26-501S';

        // Rapprochée mais en brouillon : identifier n'est pas opposer (ADR-0042).
        MouvementNavire::factory()->aQuai()->create([
            'port_id' => $this->port->id,
            'navire_id' => $navire->id,
            'voyage' => $voyage,
            'sens' => SensTrafic::Import,
            'publiee_at' => null,
        ]);

        $escale = Escale::factory()->create([
            'consignataire_id' => $this->consignataire->id,
            'navire_id' => $navire->id,
            'port_id' => $this->port->id,
            'voyage' => $voyage,
            'sens' => SensTrafic::Import,
            'etape' => EtapeDossier::Ouvert,
        ]);

        $this->assertNotNull($escale->mouvement_navire_id);
        $this->manifestePret($escale);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertSessionHas('inertia.flash_data.toast.message', 'Transmission impossible : La situation portuaire n’a pas encore publié l’accostage du navire.');
    }

    public function test_le_verrou_est_directionnel(): void
    {
        // Un dossier export n'attend pas l'accostage mais la SORTIE du navire.
        $navire = Navire::factory()->create();
        $voyage = '26-502N';

        MouvementNavire::factory()->aQuai()->create([
            'port_id' => $this->port->id,
            'navire_id' => $navire->id,
            'voyage' => $voyage,
            'sens' => SensTrafic::Export,
            'publiee_at' => now(),
        ]);

        $escale = Escale::factory()->create([
            'consignataire_id' => $this->consignataire->id,
            'navire_id' => $navire->id,
            'port_id' => $this->port->id,
            'voyage' => $voyage,
            'sens' => SensTrafic::Export,
            'etape' => EtapeDossier::Ouvert,
        ]);

        $this->manifestePret($escale);

        $this->actingAs($this->agent)
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertSessionHas('inertia.flash_data.toast.message', 'Transmission impossible : La situation portuaire n’a pas encore publié la sortie du navire.');
    }

    public function test_un_manifeste_transmis_ne_se_corrige_plus(): void
    {
        $escale = $this->dossier(verrouOuvert: true);
        $manifeste = $this->manifestePret($escale);
        $manifeste->update(['etat' => EtatManifeste::Transmis, 'transmis_le' => now()]);
        $escale->update(['etape' => EtapeDossier::Depouillement]);

        $blsAvant = $manifeste->bls()->count();

        $this->actingAs($this->agent)
            ->from("/dossiers/{$escale->id}/manifeste")
            ->post("/dossiers/{$escale->id}/manifeste/connaissements", $this->connaissement())
            ->assertRedirect("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas(
                'inertia.flash_data.toast.message',
                'Ce manifeste a déjà été transmis au CGC : il ne se modifie plus.',
            );

        $this->actingAs($this->agent)
            ->delete("/dossiers/{$escale->id}/manifeste")
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertSame($blsAvant, $manifeste->bls()->count());
        $this->assertNotNull($escale->fresh()->manifeste);
    }

    public function test_un_interne_cgc_ne_transmet_pas_a_la_place_du_consignataire(): void
    {
        $escale = $this->dossier(verrouOuvert: true);
        $this->manifestePret($escale);

        $this->actingAs($this->interne(Profil::AgentDepouilleur))
            ->post("/dossiers/{$escale->id}/manifeste/transmission")
            ->assertForbidden();
    }

    /**
     * La main est au consignataire tant que le manifeste est en brouillon
     * (ADR-0055 §7). Corriger une ligne et supprimer un connaissement
     * n'étaient gardés que par le périmètre, qui laisse passer tout interne.
     */
    public function test_un_interne_cgc_ne_corrige_ni_ne_supprime_dans_le_brouillon(): void
    {
        $escale = $this->dossier();
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);
        $bl = $escale->fresh()->manifeste->bls->first();
        $interne = $this->interne(Profil::AgentDepouilleur);

        $this->actingAs($interne)
            ->patch("/dossiers/{$escale->id}/manifeste/connaissements/{$bl->id}/ligne", [
                'connaissement' => ['expediteur' => 'MAIN DU CGC'],
            ])
            ->assertForbidden();

        $this->actingAs($interne)
            ->delete("/dossiers/{$escale->id}/manifeste/connaissements/{$bl->id}")
            ->assertForbidden();

        $this->assertNotNull($bl->fresh());
        $this->assertNotSame('MAIN DU CGC', $bl->fresh()->expediteur);
        $this->assertSame(0, ManifesteCorrection::query()->count());
    }

    /** Le CGC télécharge la pièce probante (WF5), il ne la retire pas. */
    public function test_un_interne_cgc_ne_retire_pas_la_piece_probante(): void
    {
        $escale = $this->dossier();
        $manifeste = Manifeste::factory()->manuel()->create(['escale_id' => $escale->id]);
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/piece", [
            'fichier' => UploadedFile::fake()->create('Manifeste.pdf', 120, 'application/pdf'),
        ]);
        $chemin = $manifeste->fresh()->piece_jointe_chemin;
        $this->assertNotNull($chemin);

        $this->actingAs($this->interne(Profil::AgentDepouilleur))
            ->delete("/dossiers/{$escale->id}/manifeste/piece")
            ->assertForbidden();

        $this->assertSame($chemin, $manifeste->fresh()->piece_jointe_chemin);
        Storage::disk('local')->assertExists($chemin);
    }

    /*
     * ── La reprise à zéro ────────────────────────────────────────────────
     */

    public function test_reprendre_a_zero_efface_tout_mais_garde_le_libelle_du_dossier(): void
    {
        $escale = $this->dossier();

        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        $manifeste = $escale->fresh()->manifeste;
        $chemin = $manifeste->piece_jointe_chemin;

        $this->actingAs($this->agent)
            ->delete("/dossiers/{$escale->id}/manifeste")
            ->assertRedirect("/dossiers/{$escale->id}/manifeste");

        $escale->refresh();

        $this->assertNull($escale->manifeste);
        $this->assertDatabaseCount('manifeste_bls', 0);
        Storage::disk('local')->assertMissing($chemin);

        // Le dossier a circulé sous ce numéro : il ne le perd pas (ADR-0008).
        $this->assertSame($manifeste->numero, $escale->numero_affiche);
        $this->assertSame(EtapeDossier::Manifeste, $escale->etape);
    }

    public function test_un_redepot_ne_change_pas_le_libelle_deja_fige(): void
    {
        $escale = $this->dossier();

        // Premier import : le dossier reçoit son libellé définitif.
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        $fige = $escale->fresh()->numero_affiche;
        $this->assertNotNull($fige);

        // Reprise à zéro, puis redépôt : le nouveau manifeste reçoit son
        // propre numéro, mais le dossier garde celui sous lequel il a circulé.
        $this->actingAs($this->agent)->delete("/dossiers/{$escale->id}/manifeste");
        $this->actingAs($this->agent)->post("/dossiers/{$escale->id}/manifeste/xml", [
            'fichier' => $this->fichierXml($escale),
        ]);

        $escale->refresh();

        // Le numéro gravé sur le dossier ne revient pas à la séquence, même si
        // le manifeste qui le portait a disparu.
        $this->assertNotSame($fige, $escale->manifeste->numero);
        $this->assertSame($fige, $escale->numero_affiche);
    }
}
