<?php

namespace App\Http\Controllers;

use App\Actions\Manifeste\CorrigeLeManifeste;
use App\Concerns\GardeLeManifeste;
use App\Models\Escale;
use App\Models\ManifesteBl;
use App\Models\ManifesteConteneur;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Corriger une ligne du tableau de dépouillement depuis sa fiche (ADR-0055).
 *
 * Tous les champs se corrigent sauf le montant, qui se calcule. Le geste est
 * celui du consignataire, tant que le manifeste est en brouillon : après la
 * transmission, rien ne bouge plus de son côté (WF4).
 */
class ManifesteCorrectionController extends Controller
{
    use GardeLeManifeste;

    public function __construct(private CorrigeLeManifeste $corrige) {}

    /**
     * La fiche n'envoie que ce qui a changé : les champs du connaissement, et
     * ceux de la boîte quand la ligne en est une.
     */
    public function ligne(Request $request, Escale $escale, ManifesteBl $connaissement): RedirectResponse
    {
        $this->assureLeDossier($request, $escale);
        $manifeste = $this->manifesteModifiable($escale);
        abort_unless($connaissement->manifeste_id === $manifeste->id, 404);

        $donnees = $request->validate([
            // Un champ hors liste — le montant d'abord — est refusé, pas ignoré.
            'connaissement' => ['sometimes', 'array:'.implode(',', array_keys(CorrigeLeManifeste::CHAMPS_DU_CONNAISSEMENT))],
            // Deux fois le même n° dans un manifeste, c'est un doublon : on ne
            // le fabrique pas en corrigeant.
            'connaissement.reference' => [
                'sometimes', 'required', 'string', 'max:64',
                Rule::unique('manifeste_bls', 'reference')
                    ->where('manifeste_id', $manifeste->id)
                    ->ignore($connaissement->id),
            ],
            'connaissement.expediteur' => ['sometimes', 'nullable', 'string', 'max:255'],
            'connaissement.destinataire' => ['sometimes', 'nullable', 'string', 'max:255'],
            'connaissement.description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'connaissement.port_chargement' => ['sometimes', 'nullable', 'string', 'max:8'],
            'connaissement.port_dechargement' => ['sometimes', 'nullable', 'string', 'max:8'],
            'connaissement.poids_brut_kg' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99999999999'],
            'connaissement.volume_m3' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'connaissement.colis' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999'],
            'connaissement.vehicules' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99999'],
            'conteneur' => ['sometimes', 'array:id,'.implode(',', array_keys(CorrigeLeManifeste::CHAMPS_DE_LA_BOITE))],
            // La boîte doit être de CE connaissement.
            'conteneur.id' => [
                'required_with:conteneur', 'integer',
                Rule::exists('manifeste_conteneurs', 'id')->where('manifeste_bl_id', $connaissement->id),
            ],
            'conteneur.reference' => ['sometimes', 'required', 'string', 'max:24'],
            'conteneur.taille' => ['sometimes', 'nullable', 'integer', 'in:20,40,45'],
        ], [
            'connaissement.array' => __('Ce champ ne se corrige pas : le montant se calcule.'),
            'connaissement.reference.unique' => __('Ce n° de connaissement figure déjà dans le manifeste.'),
            'conteneur.taille.in' => __('Le barème ne connaît que les conteneurs de 20, 40 et 45 pieds.'),
        ]);

        /** @var array<string, mixed> $boite */
        $boite = $donnees['conteneur'] ?? [];

        /** @var User $user */
        $user = $request->user();

        $this->corrige->ligne(
            $connaissement,
            $this->propres($donnees['connaissement'] ?? []),
            $boite === [] ? null : ManifesteConteneur::query()->findOrFail($request->integer('conteneur.id')),
            $this->propres(Arr::except($boite, 'id')),
            $user,
        );

        return back();
    }

    /**
     * Un texte se corrige sans ses blancs de bord ; le reste passe tel quel.
     *
     * @param  array<string, mixed>  $champs
     * @return array<string, mixed>
     */
    private function propres(array $champs): array
    {
        return array_map(static fn (mixed $v): mixed => is_string($v) ? trim($v) : $v, $champs);
    }
}
