<?php

namespace App\Actions\Manifeste;

/**
 * Les doublons d'un manifeste — repérés, jamais supprimés d'office (ADR-0055).
 *
 * - **Certain** : le même n° de connaissement figure plusieurs fois. Un n° de
 *   BL désigne un contrat de transport ; deux fois le même, c'est une ligne en
 *   trop.
 * - **Possible** : deux n° différents pour un contenu identique — mêmes
 *   parties, même désignation, même poids, même volume, mêmes boîtes. Ce
 *   n'est qu'un soupçon : le MT DOLPHIN 19 porte trois lots d'huile de palme
 *   identiques sous AGRICPO/A, /B et /C, et ce sont trois lots bien réels.
 *   L'humain tranche.
 *
 * Une boîte partagée entre plusieurs BL n'est pas un doublon : c'est un
 * groupage (ADR-0049), facturé une fois.
 */
final class RepereLesDoublons
{
    public const CERTAIN = 'certain';

    public const POSSIBLE = 'possible';

    /**
     * @param  array<int|string, array{reference: string, expediteur: ?string, destinataire: ?string, description: ?string, poids: int|float|string|null, volume: int|float|string|null, conteneurs: array<int, string>}>  $connaissements
     * @return array<int|string, string> la clé du connaissement → certain | possible
     */
    public static function parmi(array $connaissements): array
    {
        $parReference = [];
        $parContenu = [];

        foreach ($connaissements as $cle => $c) {
            $parReference[mb_strtoupper(trim($c['reference']))][] = $cle;

            // Un BL vide ne ressemble à rien : sans désignation ni poids, la
            // ressemblance ne prouve rien.
            if (trim((string) $c['description']) === '' && (float) $c['poids'] <= 0) {
                continue;
            }

            $boites = $c['conteneurs'];
            sort($boites);

            $parContenu[mb_strtoupper(implode('|', [
                trim((string) $c['expediteur']),
                trim((string) $c['destinataire']),
                trim((string) $c['description']),
                (string) (float) $c['poids'],
                (string) (float) $c['volume'],
                implode(',', $boites),
            ]))][] = $cle;
        }

        $doublons = [];

        foreach ($parContenu as $cles) {
            if (count($cles) > 1) {
                foreach ($cles as $cle) {
                    $doublons[$cle] = self::POSSIBLE;
                }
            }
        }

        // Le certain l'emporte sur le possible.
        foreach ($parReference as $cles) {
            if (count($cles) > 1) {
                foreach ($cles as $cle) {
                    $doublons[$cle] = self::CERTAIN;
                }
            }
        }

        return $doublons;
    }
}
