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
use Illuminate\Validation\Rule;
use LogicException;

/**
 * Corriger une cellule du tableau de dépouillement (ADR-0055).
 *
 * Tous les champs se corrigent sauf le montant, qui se calcule. Le geste est
 * celui du consignataire, tant que le manifeste est en brouillon : après la
 * transmission, rien ne bouge plus de son côté (WF4).
 */
class ManifesteCorrectionController extends Controller
{
    use GardeLeManifeste;

    public function __construct(private CorrigeLeManifeste $corrige) {}

    public function connaissement(Request $request, Escale $escale, ManifesteBl $connaissement): RedirectResponse
    {
        $this->assureLeDossier($request, $escale);
        $manifeste = $this->manifesteModifiable($escale);
        abort_unless($connaissement->manifeste_id === $manifeste->id, 404);

        $request->validate([
            'champ' => ['required', 'string', Rule::in(array_keys(CorrigeLeManifeste::CHAMPS_DU_CONNAISSEMENT))],
        ]);
        $champ = $request->string('champ')->toString();

        $valeur = $request->validate([
            'valeur' => match ($champ) {
                // Deux fois le même n° dans un manifeste, c'est un doublon :
                // on ne le fabrique pas en corrigeant.
                'reference' => [
                    'required', 'string', 'max:64',
                    Rule::unique('manifeste_bls', 'reference')
                        ->where('manifeste_id', $manifeste->id)
                        ->ignore($connaissement->id),
                ],
                'expediteur', 'destinataire' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:2000'],
                'port_chargement', 'port_dechargement' => ['nullable', 'string', 'max:8'],
                'poids_brut_kg' => ['nullable', 'integer', 'min:0', 'max:99999999999'],
                'volume_m3' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'colis' => ['nullable', 'integer', 'min:0', 'max:999999'],
                'vehicules' => ['nullable', 'integer', 'min:0', 'max:99999'],
                // Le champ vient d'être validé contre la liste : rien d'autre
                // n'arrive ici.
                default => throw new LogicException("Champ non corrigeable : {$champ}"),
            },
        ], [
            'valeur.unique' => __('Ce n° de connaissement figure déjà dans le manifeste.'),
        ])['valeur'] ?? null;

        /** @var User $user */
        $user = $request->user();

        $this->corrige->champDuConnaissement($connaissement, $champ, $this->propre($valeur), $user);

        return back();
    }

    public function boite(Request $request, Escale $escale, ManifesteConteneur $conteneur): RedirectResponse
    {
        $this->assureLeDossier($request, $escale);
        $manifeste = $this->manifesteModifiable($escale);
        abort_unless($conteneur->bl->manifeste_id === $manifeste->id, 404);

        $request->validate([
            'champ' => ['required', 'string', Rule::in(array_keys(CorrigeLeManifeste::CHAMPS_DE_LA_BOITE))],
        ]);
        $champ = $request->string('champ')->toString();

        $valeur = $request->validate([
            'valeur' => match ($champ) {
                'reference' => ['required', 'string', 'max:24'],
                'taille' => ['nullable', 'integer', 'in:20,40,45'],
                default => throw new LogicException("Champ non corrigeable : {$champ}"),
            },
        ])['valeur'] ?? null;

        /** @var User $user */
        $user = $request->user();

        $this->corrige->champDeLaBoite($conteneur, $champ, $this->propre($valeur), $user);

        return back();
    }

    /** Un texte se corrige sans ses blancs de bord ; le reste passe tel quel. */
    private function propre(mixed $valeur): mixed
    {
        return is_string($valeur) ? trim($valeur) : $valeur;
    }
}
