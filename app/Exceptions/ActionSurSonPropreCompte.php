<?php

namespace App\Exceptions;

/**
 * Le geste viserait le compte de celui qui le fait : se désactiver, se
 * suspendre, se supprimer. Il se retirerait l'accès dont il a besoin pour le
 * rétablir (ADR-0012).
 */
final class ActionSurSonPropreCompte extends RefusMetier
{
    public function httpStatus(): int
    {
        return 403;
    }
}
