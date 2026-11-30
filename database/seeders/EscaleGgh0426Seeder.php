<?php

namespace Database\Seeders;

use App\Enums\EtapeDossier;
use App\Enums\ModeExploitation;
use App\Enums\SensTrafic;
use App\Enums\StatutNavire;
use App\Enums\StatutValidation;
use App\Models\Armement;
use App\Models\Consignataire;
use App\Models\Escale;
use App\Models\MouvementNavire;
use App\Models\Navire;
use App\Models\Pays;
use App\Models\Port;
use App\Models\TypeNavire;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Le décor d'accueil du manifeste réel `…GA171139MDS…22600472.xml` — GRANDE
 * GHANA, voyage GGH0426.
 *
 * C'est le **troisième cas de figure**, celui que les deux autres seeders ne
 * couvraient pas : un export **entièrement conventionnel**. Aucune boîte, aucun
 * colis déclaré, 19 connaissements de bois posés sur terre-plein — la seule
 * grandeur facturable que le fichier porte est le **cubage**, 3 639,695 m³ pour
 * 3 746 809 kg. WG523R exerce l'export conteneurisé, WG528A l'import de masse ;
 * celui-ci exerce la ligne de vrac et l'assiette au mètre cube.
 *
 * Ce qui doit s'accorder, et pourquoi :
 *
 * - le **navire** `GRANDE GHANA` et le **voyage** `GGH0426`, les deux seules
 *   données qui font refuser le fichier quand elles divergent ;
 * - le **sens export**, que les 19 `Bol_nature` à « 22 » imposent ;
 * - le **consignataire**, dont le sigle doit répondre à « AGL LIBREVILLE ». Ce
 *   manifeste ne porte **pas** de `Shipping_Agent_name` : l'émetteur retombe
 *   alors sur `Carrier_name`, et une société qui ne s'y réduit pas ferait lever
 *   une réserve à chaque import.
 *
 * Ce qui n'est pas dans le fichier n'est pas inventé. Le n° OMI reste nul — le
 * manifeste ne porte aucune immatriculation — et l'ETD aussi : le fichier
 * annonce un départ (2026-08-12) ANTÉRIEUR à son arrivée (2026-08-17), pour une
 * traversée Libreville–Hambourg qui en demande douze. Seule l'arrivée est
 * retenue : c'est la seule des deux que le parseur oppose au dossier.
 *
 * Rejouable : tout passe par la clé naturelle de chaque entité.
 */
final class EscaleGgh0426Seeder extends Seeder
{
    /** Le passage, tel que le `General_segment` du fichier le décrit. */
    private const VOYAGE = 'GGH0426';

    private const NAVIRE = 'GRANDE GHANA';

    /** `Date_of_arrival` — l'accostage, que `reserves()` confrontera au dossier. */
    private const ARRIVEE = '2026-08-17 00:00:00';

    public function run(): void
    {
        // `Customs_office_code` porte « OW110 » : le bureau d'Owendo. Les BL
        // chargent à « GALBV », qui n'est pas un port du référentiel et n'a pas
        // à l'être — le parseur ne confronte jamais les ports au CGC.
        $port = Port::query()->where('code', 'GAOWE')->firstOrFail();

        $armement = $this->armement();
        $societe = $this->consignataire($port, $armement);
        $navire = $this->navire($armement);

        $this->situationPortuaire($port, $navire, $societe);
        $dossier = $this->dossier($port, $navire, $societe);

        $this->command->info("Dossier {$dossier->reference} ouvert — ".self::NAVIRE.' · '.self::VOYAGE.' · export conventionnel.');
    }

    /**
     * L'armateur du navire.
     *
     * Le manifeste ne le nomme pas — il ne connaît qu'`AGL LIBREVILLE`, son
     * agent. Grimaldi est ajouté au référentiel parce que le GRANDE GHANA lui
     * appartient, non parce que le fichier le dirait.
     */
    private function armement(): Armement
    {
        return Armement::updateOrCreate(['sigle' => 'GRI'], [
            'name' => 'Grimaldi Lines',
            'pays_origine_id' => Pays::query()->where('code', 'IT')->value('id'),
            'actif' => true,
        ]);
    }

    /**
     * La société qui consigne, et son titulaire.
     *
     * Le sigle **AGL** n'est pas décoratif : `memePrefixe` compare l'émetteur du
     * fichier au nom OU au sigle de la société, et « AGLLIBREVILLE » commence
     * par « AGL ». C'est ce qui fait passer la lecture sans réserve d'émetteur.
     *
     * Le compte est **vérifié et actif** : sans quoi le middleware `verified`
     * le retiendrait à la porte.
     */
    private function consignataire(Port $port, Armement $armement): Consignataire
    {
        $societe = Consignataire::updateOrCreate(['name' => 'AGL Gabon'], [
            'sigle' => 'AGL',
            'rccm_nif' => 'RCCM LBV 2003 B 00512',
            'pays_immatriculation_id' => Pays::query()->where('code', 'GA')->value('id'),
            'email' => 'consignation@agl-gabon.ga',
            'actif' => true,
        ]);

        $societe->armements()->syncWithoutDetaching([$armement->id]);
        $societe->ports()->syncWithoutDetaching([$port->id]);

        $titulaire = User::updateOrCreate(['email' => 'sylvie.ondo@agl-gabon.ga'], [
            'name' => 'Sylvie Ondo',
            'first_name' => 'Sylvie',
            'last_name' => 'Ondo',
            'job_title' => 'Responsable escale',
            'phone' => '+241 06 41 22 85',
            'password' => 'password',
            'consignataire_id' => $societe->id,
            'statut_validation' => StatutValidation::Valide,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $titulaire->armements()->syncWithoutDetaching([$armement->id]);

        $societe->forceFill(['titulaire_user_id' => $titulaire->id])->save();

        // Le rôle se déduit de la position — titulaire ici, puisque la société
        // vient de le désigner (ADR-0031).
        Artisan::call('clients:synchroniser-roles');

        return $societe->refresh();
    }

    /**
     * Le navire du manifeste.
     *
     * Le pavillon suit `Nationality_of_transporter_code` — « IT », l'Italie.
     * Le type ne se déduit PAS du chargement : 3 640 m³ de bois scié voyagent
     * couramment sur un roulier Grimaldi, et le GRANDE GHANA en est un.
     *
     * Le mode d'exploitation compte : l'escale en hérite faute du sien, et la
     * facturation du bois le lit sur l'escale.
     */
    private function navire(Armement $armement): Navire
    {
        return Navire::updateOrCreate(['name' => self::NAVIRE], [
            'imo' => null,
            'pays_id' => Pays::query()->where('code', 'IT')->value('id'),
            'type_navire_id' => TypeNavire::query()->where('name', 'Roulier (Ro-Ro)')->value('id'),
            'armement_id' => $armement->id,
            'mode_exploitation_defaut' => ModeExploitation::LigneReguliere->value,
            'actif' => true,
        ]);
    }

    /**
     * La ligne de situation portuaire du passage.
     *
     * Elle est **sortie et publiée** : c'est le jalon qu'un dossier export
     * attend pour transmettre (`StatutNavire::jalonDeVerrou`). Sans elle, le
     * manifeste s'importerait mais resterait bloqué à la transmission.
     */
    private function situationPortuaire(Port $port, Navire $navire, Consignataire $societe): void
    {
        MouvementNavire::updateOrCreate(
            ['port_id' => $port->id, 'navire_id' => $navire->id, 'voyage' => self::VOYAGE],
            [
                'sens' => SensTrafic::Export,
                'statut' => StatutNavire::Sorti,
                'poste_quai_id' => null,
                'eta' => CarbonImmutable::parse(self::ARRIVEE),
                'etd' => null,
                'consignataire_id' => $societe->id,
                'publiee_at' => now(),
            ],
        );
    }

    /**
     * Le dossier d'accueil, ouvert et vide — prêt à recevoir le fichier.
     *
     * Il naît après la situation portuaire pour que le crochet `created` le
     * rapproche seul de sa ligne (ADR-0042) : c'est de là qu'il tiendra
     * l'accostage auquel le fichier sera confronté.
     */
    private function dossier(Port $port, Navire $navire, Consignataire $societe): Escale
    {
        $existant = Escale::query()
            ->where('consignataire_id', $societe->id)
            ->where('navire_id', $navire->id)
            ->where('voyage_normalise', Escale::normaliserVoyage(self::VOYAGE))
            ->where('sens', SensTrafic::Export)
            ->first();

        if ($existant !== null) {
            return $existant;
        }

        $escale = new Escale([
            'consignataire_id' => $societe->id,
            'navire_id' => $navire->id,
            'armement_id' => $navire->armement_id,
            'voyage' => self::VOYAGE,
            'sens' => SensTrafic::Export,
            'port_id' => $port->id,
            'eta_prevue' => CarbonImmutable::parse(self::ARRIVEE),
        ]);

        $escale->ouvert_par = $societe->titulaire_user_id;
        $escale->etape = EtapeDossier::Ouvert;
        $escale->ouvert_le = now();
        $escale->reference = Escale::referenceSuivante($port);
        $escale->save();

        return $escale;
    }
}
