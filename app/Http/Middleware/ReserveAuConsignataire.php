<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le manifeste s'écrit du côté du consignataire, et de lui seul (ADR-0007,
 * ADR-0055 §7) : tant qu'il est en brouillon, la main est à la société qui le
 * déclare ; le CGC ne le reprendra qu'au dépouillement, après transmission.
 *
 * Posée une fois sur toutes les routes d'écriture du manifeste plutôt que
 * vérifiée geste par geste : recopiée dans chaque form request et chaque
 * controller, la garde avait été oubliée sur trois d'entre eux.
 *
 * Un middleware et non une Gate : le super-admin passe toutes les Gates
 * (ADR-0012), et n'a pas plus qu'un interne à écrire dans le brouillon d'un
 * client.
 */
final class ReserveAuConsignataire
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        abort_if(
            $user?->consignataire_id === null,
            403,
            "Le manifeste reste entre les mains du consignataire tant qu'il n'est pas transmis : le CGC le reprend au dépouillement.",
        );

        return $next($request);
    }
}
