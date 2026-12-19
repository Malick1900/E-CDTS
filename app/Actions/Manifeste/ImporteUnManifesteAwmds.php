<?php

namespace App\Actions\Manifeste;

use App\DataTransferObjects\BlLu;
use App\DataTransferObjects\ConteneurLu;
use App\Enums\ModeSaisieManifeste;
use App\Enums\SensTrafic;
use App\Enums\TypeMarchandise;
use App\Exceptions\PieceNonEnregistree;
use App\Models\Escale;
use App\Models\Manifeste;
use App\Models\ManifesteBl;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Rattache un manifeste AWMDS à un dossier d'escale (WF4).
 *
 * Le fichier est lu d'abord, écrit ensuite : rien ne part en base tant que les
 * contrôles de comptage n'ont pas passé. L'écriture elle-même est atomique —
 * un manifeste à moitié importé serait pire qu'un import refusé, parce qu'il
 * aurait l'air complet.
 *
 * **Le fichier déposé reste la pièce probante.** En mode XML il joue le rôle
 * que le PDF joue en saisie manuelle : c'est sur lui que l'agent CGC rejouera
 * le dépouillement (WF5). Il ne s'efface pas avec le dossier.
 *
 * **Le numéro est attribué ici**, pas saisi : aucune balise AWMDS ne le porte
 * (ADR-0046). L'import étant un geste unique et complet, le dossier cesse
 * d'être provisoire dès qu'il aboutit — à la différence de la saisie manuelle,
 * qui attend sa transmission.
 *
 * @see docs/WORKFLOWS-METIER.md WF4
 */
final class ImporteUnManifesteAwmds
{
    /** Où vivent les pièces probantes — hors du disque public, sans exception. */
    public const DISQUE = 'local';

    public function __construct(private LitUnManifesteAwmds $lit) {}

    /**
     * @return array{manifeste: Manifeste, anomalies: list<string>}
     */
    public function handle(Escale $escale, UploadedFile $fichier, User $par): array
    {
        $lu = $this->lit->handle((string) $fichier->get(), $escale);

        // Le fichier n'est déposé qu'une fois la lecture acquise : un import
        // refusé ne laisse pas de trace sur le disque.
        $chemin = $fichier->store('manifestes/'.$escale->id, self::DISQUE);

        // Sans sa pièce, un manifeste importé ne se transmettrait jamais, et
        // l'écran n'offre pas d'en joindre une en mode XML : on n'ouvre rien.
        if ($chemin === false) {
            throw new PieceNonEnregistree($escale->id, $fichier->getClientOriginalName());
        }

        return DB::transaction(function () use ($escale, $fichier, $par, $lu, $chemin): array {
            $manifeste = Manifeste::query()->create([
                'escale_id' => $escale->id,
                'mode_saisie' => ModeSaisieManifeste::Xml,
                'piece_jointe_chemin' => $chemin,
                'piece_jointe_nom' => $fichier->getClientOriginalName(),
                'piece_jointe_octets' => $fichier->getSize(),
                'depose_par' => $par->id,
            ]);

            foreach ($lu->bls as $blLu) {
                $this->ecrireLeBl($manifeste, $blLu, $escale->sens);
            }

            // Le manifeste est acquis d'un coup : il reçoit son numéro tout de
            // suite, et le dossier cesse d'être provisoire (ADR-0046).
            $manifeste->numeroter();

            return ['manifeste' => $manifeste, 'anomalies' => $lu->anomalies];
        });
    }

    /**
     * Un connaissement et ses boîtes.
     *
     * Les boîtes s'insèrent en lot : un manifeste de porte-conteneurs en porte
     * quelques centaines, et une requête par boîte ferait de l'import une
     * attente. Le lot impose de poser les horodatages à la main — `insert` ne
     * passe pas par le modèle.
     */
    private function ecrireLeBl(Manifeste $manifeste, BlLu $lu, SensTrafic $sens): void
    {
        // Le bois l'emporte sur la boîte (ADR-0047) : un connaissement de
        // grumes se paie au mètre cube, jamais au forfait conteneur — et
        // seulement à l'export, le bois est mono-sens.
        //
        // **Un seul type de bois par connaissement.** Un BL qui porte des
        // boîtes ET un résidu hors conteneur les qualifie tous deux
        // « conteneurisé » : deux types réclamant la même assiette ne
        // factureraient rien du tout, et les deux lignes de barème portent de
        // toute façon le même tarif. Les propositions vivent dans l'enum : la
        // correction d'une cellule les rejoue à l'identique (ADR-0055).
        $bl = ManifesteBl::query()->create([
            'manifeste_id' => $manifeste->id,
            'reference' => $lu->reference,
            'ligne_numero' => $lu->ligneNumero,
            'master_reference' => $lu->masterReference,
            'port_chargement' => $lu->portChargement,
            'port_dechargement' => $lu->portDechargement,
            'expediteur' => $lu->expediteur,
            'destinataire' => $lu->destinataire,
            'description' => $lu->description,
            'poids_brut_kg' => $lu->poidsBrutKg,
            'volume_m3' => $lu->volumeM3,
            'colis' => $lu->colis,
            'vehicules' => $lu->vehicules,
            'conteneurs_annonces' => $lu->conteneursAnnonces,
            'hors_conteneur' => $lu->horsConteneur,
            // La part hors conteneur passe par l'arbitre commun (ADR-0052) :
            // bois, véhicule, vrac liquide — ou rien, et l'humain tranche.
            'type_marchandise' => TypeMarchandise::pourLeConnaissement(
                $lu->description,
                $sens,
                $lu->conteneurs !== [],
                $lu->horsConteneur,
                $lu->poidsBrutKg,
                $lu->vehicules,
            )?->value,
        ]);

        if ($lu->conteneurs === []) {
            return;
        }

        $maintenant = now();

        $bl->conteneurs()->insert(array_map(
            static fn (ConteneurLu $c): array => [
                'manifeste_bl_id' => $bl->id,
                'reference' => $c->reference,
                'taille' => $c->taille,
                'colis' => $c->colis,
                'plein' => $c->plein,
                'tare_kg' => $c->tareKg,
                // Toute la pré-qualification automatique tient là : le bois
                // aux mots de la description, sinon la taille du fichier et le
                // froid de ces mêmes mots. Une boîte de bois ne porte pas de
                // type conteneur — la liquidation la bascule alors sur
                // l'assiette du connaissement. Une taille absente laisse la
                // ligne à qualifier plutôt que devinée.
                'type_marchandise' => TypeMarchandise::pourLaBoite($lu->description, $sens, $c->taille)?->value,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ],
            $lu->conteneurs,
        ));
    }
}
