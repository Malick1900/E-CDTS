<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Le disque a refusé d'écrire la pièce probante — PDF joint ou XML importé.
 *
 * Ce n'est pas un refus métier mais une panne : elle se journalise en erreur,
 * avec le dossier et le fichier en cause. L'utilisateur, lui, apprend que rien
 * n'a été modifié et qu'il peut réessayer — au lieu du « joint au dossier »
 * qu'il recevait alors que la référence de sa pièce était perdue.
 *
 * Le disque `local` est réglé `'throw' => false` : `store()` rend `false` au
 * lieu de lever. C'est ce `false` que les appelants convertissent ici.
 */
final class PieceNonEnregistree extends RuntimeException
{
    public function __construct(public readonly int $escaleId, public readonly string $fichier)
    {
        parent::__construct(__('« :fichier » n’a pas pu être enregistré : rien n’a été modifié. Réessayez dans un instant ; si l’échec persiste, signalez-le à l’administrateur.', [
            'fichier' => $fichier,
        ]));
    }

    /** @return array<string, int|string> */
    public function context(): array
    {
        return ['escale_id' => $this->escaleId, 'fichier' => $this->fichier];
    }
}
