<?php

use App\Exceptions\PieceNonEnregistree;
use App\Exceptions\RefusMetier;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * Un refus métier n'est pas une panne : il se journalise en
         * avertissement, et l'utilisateur revient sur sa page avec la raison
         * sous les yeux, dans la notification que toutes les pages affichent.
         */
        $exceptions->level(RefusMetier::class, LogLevel::WARNING);

        $expliquer = function (string $message, int $statut, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], $statut);
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            return back();
        };

        $exceptions->render(
            fn (RefusMetier $refus, Request $request) => $expliquer($refus->getMessage(), $refus->httpStatus(), $request),
        );

        /*
         * Une pièce probante que le disque refuse est une panne : elle garde le
         * journal en erreur de Laravel, mais l'utilisateur lit, comme pour un
         * refus, ce qui s'est passé — et non une page 500.
         */
        $exceptions->render(
            fn (PieceNonEnregistree $echec, Request $request) => $expliquer($echec->getMessage(), 500, $request),
        );

        /*
         * Un refus d'autorisation doit s'expliquer, pas seulement se constater :
         * la page blanche « 403 Forbidden » de Laravel laisse l'agent CGC croire
         * à une panne alors qu'il rencontre une règle (ADR-0025).
         *
         * Écarté en test pour que les assertions portent sur le statut brut.
         */
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if ($response->getStatusCode() !== 403 || app()->runningUnitTests() || $request->expectsJson()) {
                return $response;
            }

            return Inertia::render('errors/403')
                ->toResponse($request)
                ->setStatusCode(403);
        });
    })->create();
