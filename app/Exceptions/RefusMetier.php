<?php

namespace App\Exceptions;

use DomainException;

/**
 * Un refus métier : la demande est comprise et l'utilisateur a le droit de la
 * faire, mais l'état du dossier ou du compte l'empêche — un manifeste déjà
 * transmis, un agent dont le statut ne s'y prête pas.
 *
 * Trois familles d'échec, trois traitements (ARCHITECTURE.md, « Gestion des
 * exceptions ») :
 *
 * - une **saisie** fautive reste une `ValidationException`, affichée sous le
 *   champ qu'elle concerne ;
 * - un **accès** interdit reste un 403 ou un 404 ;
 * - un **refus métier** lève une sous-classe de celle-ci, qui porte la phrase
 *   à montrer. `bootstrap/app.php` la journalise en avertissement, puis ramène
 *   l'utilisateur sur sa page avec une notification rouge — ou répond en JSON
 *   avec le code de `httpStatus()`.
 */
abstract class RefusMetier extends DomainException
{
    /**
     * Le code HTTP d'un appel JSON. Par défaut 409 : la demande entre en
     * conflit avec l'état de ce qu'elle vise.
     */
    public function httpStatus(): int
    {
        return 409;
    }
}
