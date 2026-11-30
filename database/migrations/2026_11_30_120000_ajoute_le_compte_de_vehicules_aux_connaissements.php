<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le nombre de véhicules d'un connaissement, lu dans ses numéros de châssis
 * (ADR-0052).
 *
 * Un roulier annonce `Number_of_packages = 0` sur tous ses BL : le véhicule de
 * tourisme, facturé à l'unité, n'avait pas d'assiette. Les châssis, eux, sont
 * listés dans la désignation. Le compte vit dans sa propre colonne plutôt
 * que dans `colis` : ce que le déclarant a écrit reste intact, et l'écart
 * entre les deux se lit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifeste_bls', function (Blueprint $table) {
            $table->unsignedInteger('vehicules')->nullable()->after('colis');
        });
    }

    public function down(): void
    {
        Schema::table('manifeste_bls', function (Blueprint $table) {
            $table->dropColumn('vehicules');
        });
    }
};
