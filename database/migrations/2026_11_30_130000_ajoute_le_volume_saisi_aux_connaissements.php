<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le volume complété par le consignataire quand le fichier n'en donne pas
 * (ADR-0054).
 *
 * Le XML déposé est la pièce probante (ADR-0045) : l'agent CGC rejoue le
 * dépouillement dessus. Un volume qui n'y figure pas doit donc se distinguer
 * d'un volume lu — sans quoi le contrôle sur pièce tomberait sur un chiffre
 * introuvable dans le fichier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifeste_bls', function (Blueprint $table) {
            $table->boolean('volume_saisi')->default(false)->after('volume_m3');
        });
    }

    public function down(): void
    {
        Schema::table('manifeste_bls', function (Blueprint $table) {
            $table->dropColumn('volume_saisi');
        });
    }
};
