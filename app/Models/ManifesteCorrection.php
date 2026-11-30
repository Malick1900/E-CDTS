<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une correction d'un manifeste importé : ce que le fichier disait, ce qu'on
 * y a mis, qui et quand (ADR-0055). Jamais modifiée, jamais supprimée — sauf
 * avec le manifeste lui-même.
 *
 * @property int $id
 * @property int $manifeste_id
 * @property int|null $manifeste_bl_id
 * @property int|null $manifeste_conteneur_id
 * @property string $bl_reference
 * @property string $champ
 * @property string|null $valeur_lue
 * @property string|null $valeur_corrigee
 * @property int|null $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
#[Fillable([
    'manifeste_id',
    'manifeste_bl_id',
    'manifeste_conteneur_id',
    'bl_reference',
    'champ',
    'valeur_lue',
    'valeur_corrigee',
    'user_id',
])]
class ManifesteCorrection extends Model
{
    /** Le connaissement ajouté à la main dans un manifeste importé. */
    public const AJOUT = 'ajout';

    /** Le connaissement retiré — `valeur_lue` en garde la copie. */
    public const SUPPRESSION = 'suppression';

    /** Le préfixe des champs de la boîte, pour ne pas les confondre avec ceux du BL. */
    public const BOITE = 'conteneur.';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
