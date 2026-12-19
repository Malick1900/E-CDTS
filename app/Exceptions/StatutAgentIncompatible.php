<?php

namespace App\Exceptions;

/**
 * Le compte de l'agent n'en est pas au point où ce geste s'applique : on ne
 * valide pas un compte déjà validé, on ne suspend qu'un compte validé, on
 * n'affecte qu'un agent dont l'accès est ouvert.
 *
 * Le cycle du compte est celui d'ADR-0024 ; chaque appelant dit, dans sa
 * phrase, quel état il attendait.
 */
final class StatutAgentIncompatible extends RefusMetier {}
