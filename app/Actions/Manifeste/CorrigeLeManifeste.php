<?php

namespace App\Actions\Manifeste;

use App\Enums\ModeSaisieManifeste;
use App\Enums\TypeMarchandise;
use App\Models\Manifeste;
use App\Models\ManifesteBl;
use App\Models\ManifesteConteneur;
use App\Models\ManifesteCorrection;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Corriger un manifeste importé, ligne par ligne depuis sa fiche — et en
 * garder la trace (ADR-0055).
 *
 * Tous les champs se corrigent, sauf le montant, qui se calcule. Trois
 * principes :
 *
 * 1. **La trace avant tout.** En import XML, le fichier est la pièce probante :
 *    chaque correction consigne la valeur lue, la nouvelle, l'auteur et
 *    l'heure. En saisie manuelle, il n'y a pas de fichier à confronter — la
 *    correction d'un brouillon n'a rien à tracer.
 * 2. **Le classement suit la correction, sauf choix humain.** Corriger la
 *    désignation, le poids ou la taille peut changer ce que le système
 *    propose. On rejoue la proposition avant et après : là où le type en
 *    place est la proposition d'avant, il prend la nouvelle ; là où quelqu'un
 *    a choisi autre chose — y compris « à qualifier » —, on n'y touche pas.
 * 3. **Une correction vise le connaissement** quand le champ lui appartient
 *    (poids, volume, désignation…), même saisie depuis la ligne d'une boîte.
 */
final class CorrigeLeManifeste
{
    /** Les champs du connaissement qui se corrigent, et leur forme. */
    public const CHAMPS_DU_CONNAISSEMENT = [
        'reference' => 'texte',
        'expediteur' => 'texte',
        'destinataire' => 'texte',
        'description' => 'texte',
        'port_chargement' => 'texte',
        'port_dechargement' => 'texte',
        'poids_brut_kg' => 'entier',
        'volume_m3' => 'decimal',
        'colis' => 'entier',
        'vehicules' => 'entier',
    ];

    /** Les champs de la boîte qui se corrigent. */
    public const CHAMPS_DE_LA_BOITE = [
        'reference' => 'texte',
        'taille' => 'entier',
    ];

    /**
     * Enregistrer la fiche d'une ligne : les champs du connaissement, et ceux
     * de la boîte quand la ligne en est une. Un seul reclassement pour le
     * tout ; une trace par champ qui a réellement bougé.
     *
     * @param  array<string, mixed>  $champs  les champs du connaissement qui changent
     * @param  array<string, mixed>  $champsDeLaBoite
     */
    public function ligne(
        ManifesteBl $bl,
        array $champs,
        ?ManifesteConteneur $boite,
        array $champsDeLaBoite,
        User $par,
    ): void {
        DB::transaction(function () use ($bl, $champs, $boite, $champsDeLaBoite, $par): void {
            $avant = $this->propositions($bl);
            $traces = [];

            foreach ($champs as $champ => $valeur) {
                $lue = $this->enTexte($bl->getAttribute($champ));
                $bl->setAttribute($champ, $valeur);

                if ($bl->isDirty($champ)) {
                    $traces[] = [null, $champ, $champ, $lue];

                    // Un code de port corrigé ne garde pas le nom de l'ancien.
                    if (in_array($champ, ['port_chargement', 'port_dechargement'], true)) {
                        $bl->setAttribute($champ.'_nom', null);
                    }
                }
            }

            foreach ($boite === null ? [] : $champsDeLaBoite as $champ => $valeur) {
                $lue = $this->enTexte($boite->getAttribute($champ));
                $boite->setAttribute($champ, $valeur);

                if ($boite->isDirty($champ)) {
                    $traces[] = [$boite, $champ, ManifesteCorrection::BOITE.$champ, $lue];
                }
            }

            if ($traces === []) {
                return;
            }

            // Les colis du connaissement disent s'il reste de la marchandise à
            // côté des boîtes : la règle de l'import se rejoue, sans quoi un BL
            // corrigé garderait une part hors conteneur fantôme. En saisie
            // manuelle, c'est la case cochée par le consignataire qui fait foi.
            if ($bl->isDirty('colis') && $bl->manifeste->mode_saisie === ModeSaisieManifeste::Xml) {
                $bl->hors_conteneur = LitUnManifesteAwmds::porteUnResidu(
                    $bl->conteneurs->count(),
                    $bl->colis,
                    (int) $bl->conteneurs->sum('colis'),
                );
            }

            $bl->save();
            $boite?->save();
            $this->suivreLeClassement($bl->fresh(['conteneurs', 'manifeste.escale']) ?? $bl, $avant);

            foreach ($traces as [$porteur, $champ, $libelle, $lue]) {
                $this->consigner($bl, $porteur, $libelle, $lue, $this->enTexte(($porteur ?? $bl)->getAttribute($champ)), $par);
            }
        });
    }

    /** Un connaissement ajouté à la main dans un manifeste importé. */
    public function ajout(ManifesteBl $bl, User $par): void
    {
        $this->consigner($bl, null, ManifesteCorrection::AJOUT, null, $bl->reference, $par);
    }

    /**
     * Un connaissement retiré — sa copie part dans la trace, puisque la ligne,
     * elle, disparaît.
     */
    public function suppression(ManifesteBl $bl, User $par): void
    {
        $copie = [
            ...$bl->only([
                'reference', 'expediteur', 'destinataire', 'description',
                'port_chargement', 'port_dechargement', 'poids_brut_kg',
                'volume_m3', 'colis', 'vehicules',
            ]),
            'type' => $bl->type_marchandise?->value,
            'conteneurs' => $bl->conteneurs->map(static fn (ManifesteConteneur $c): array => [
                'reference' => $c->reference,
                'taille' => $c->taille,
                'type' => $c->type_marchandise?->value,
            ])->all(),
        ];

        $this->consigner($bl, null, ManifesteCorrection::SUPPRESSION, (string) json_encode($copie, JSON_UNESCAPED_UNICODE), null, $par);
    }

    /**
     * Ce que le système proposerait aujourd'hui pour le connaissement et pour
     * chacune de ses boîtes.
     *
     * @return array{bl: ?TypeMarchandise, boites: array<int, ?TypeMarchandise>}
     */
    private function propositions(ManifesteBl $bl): array
    {
        $bl->loadMissing(['conteneurs', 'manifeste.escale']);
        $sens = $bl->manifeste->escale->sens;

        return [
            'bl' => TypeMarchandise::pourLeConnaissement(
                $bl->description,
                $sens,
                $bl->conteneurs->isNotEmpty(),
                $bl->hors_conteneur,
                $bl->poids_brut_kg,
                $bl->vehicules,
            ),
            'boites' => $bl->conteneurs
                ->mapWithKeys(fn (ManifesteConteneur $c): array => [
                    $c->id => TypeMarchandise::pourLaBoite($bl->description, $sens, $c->taille),
                ])
                ->all(),
        ];
    }

    /**
     * Rejouer la proposition là où le type en place est encore celle d'avant.
     *
     * @param  array{bl: ?TypeMarchandise, boites: array<int, ?TypeMarchandise>}  $avant
     */
    private function suivreLeClassement(ManifesteBl $bl, array $avant): void
    {
        $apres = $this->propositions($bl);

        if ($bl->type_marchandise === $avant['bl'] && $apres['bl'] !== $avant['bl']) {
            $bl->type_marchandise = $apres['bl'];
            $bl->save();
        }

        foreach ($bl->conteneurs as $boite) {
            $ancienne = $avant['boites'][$boite->id] ?? null;
            $nouvelle = $apres['boites'][$boite->id] ?? null;

            if ($boite->type_marchandise === $ancienne && $nouvelle !== $ancienne) {
                $boite->type_marchandise = $nouvelle;
                $boite->save();
            }
        }
    }

    private function consigner(
        ManifesteBl $bl,
        ?ManifesteConteneur $boite,
        string $champ,
        ?string $lue,
        ?string $corrigee,
        User $par,
    ): void {
        $manifeste = $bl->manifeste;

        if ($manifeste->mode_saisie !== ModeSaisieManifeste::Xml) {
            return;
        }

        ManifesteCorrection::query()->create([
            'manifeste_id' => $manifeste->id,
            'manifeste_bl_id' => $bl->id,
            'manifeste_conteneur_id' => $boite?->id,
            'bl_reference' => $bl->reference,
            'champ' => $champ,
            'valeur_lue' => $lue,
            'valeur_corrigee' => $corrigee,
            'user_id' => $par->id,
        ]);
    }

    private function enTexte(mixed $valeur): ?string
    {
        return $valeur === null || $valeur === '' ? null : (string) $valeur;
    }
}
