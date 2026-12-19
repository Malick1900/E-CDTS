<?php

namespace App\Exceptions;

/**
 * Le manifeste ne part pas au CGC : au moins un verrou de la transmission
 * reste fermé (`Manifeste::obstaclesALaTransmission()`).
 *
 * L'écran affiche déjà la liste des obstacles en permanence ; la notification
 * la répète au moment du clic, pour que le refus ne passe pas pour un bouton
 * qui ne répond pas.
 */
final class TransmissionRefusee extends RefusMetier
{
    /** @param  non-empty-list<string>  $obstacles */
    public function __construct(public readonly array $obstacles)
    {
        parent::__construct(__('Transmission impossible : :obstacles', ['obstacles' => implode(' ', $obstacles)]));
    }
}
