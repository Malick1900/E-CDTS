<?php

namespace App\Exceptions;

/**
 * Le geste demandé ne s'applique pas à ce manifeste, vu où il en est ou d'où
 * il vient.
 *
 * - **Transmis** : le consignataire a remis son manifeste au CGC, plus rien ne
 *   bouge de son côté (ADR-0055 §7).
 * - **Importé** : le fichier XML fait foi. Un connaissement importé se corrige
 *   ligne par ligne, chaque correction tracée face au fichier ; la pièce
 *   probante est le fichier lui-même (ADR-0055).
 */
final class ManifesteVerrouille extends RefusMetier
{
    public static function dejaTransmis(): self
    {
        return new self(__('Ce manifeste a déjà été transmis au CGC : il ne se modifie plus.'));
    }

    public static function connaissementImporte(): self
    {
        return new self(__('Ce connaissement vient du fichier XML : il se corrige depuis la fiche de sa ligne, pour que chaque correction reste tracée face au fichier.'));
    }

    public static function pieceDeLImport(): self
    {
        return new self(__('En import XML, la pièce probante est le fichier lui-même : elle ne se remplace ni ne se retire. Pour changer de fichier, reprenez le manifeste à zéro.'));
    }
}
