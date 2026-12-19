<?php

namespace App\Exceptions;

/**
 * Le dossier porte déjà un manifeste, et il n'en a qu'un (ADR-0008).
 *
 * Arrive quand deux onglets déposent pour le même dossier, ou qu'un ancien
 * écran resté ouvert propose encore l'import après un dépôt.
 */
final class ManifesteDejaDepose extends RefusMetier
{
    public function __construct()
    {
        parent::__construct(__("Ce dossier a déjà son manifeste : un dossier n'en porte qu'un. Tant qu'il n'est pas transmis, « Reprendre à zéro » permet d'en déposer un autre."));
    }
}
