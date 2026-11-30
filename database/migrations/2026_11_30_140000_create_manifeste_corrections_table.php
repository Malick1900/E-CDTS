<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'historique des corrections d'un manifeste importé (ADR-0055).
 *
 * Le XML déposé est la pièce probante : l'agent CGC rejoue le dépouillement
 * dessus. Corriger une cellule ne doit donc jamais effacer ce que le fichier
 * disait — chaque correction garde la valeur lue, la nouvelle, son auteur et
 * son heure. L'ajout et la suppression d'un connaissement s'y consignent aussi
 * (`champ` = « ajout » / « suppression »), la suppression avec une copie de ce
 * qu'elle retire.
 *
 * Les clés vers le connaissement et la boîte deviennent nulles quand la ligne
 * disparaît : la trace survit à ce qu'elle décrit, d'où `bl_reference`.
 *
 * Le marqueur `volume_saisi` d'ADR-0054 se fond dans cet historique : un
 * volume saisi est une correction comme une autre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manifeste_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manifeste_id')->constrained('manifestes')->cascadeOnDelete();
            $table->foreignId('manifeste_bl_id')->nullable()->constrained('manifeste_bls')->nullOnDelete();
            $table->foreignId('manifeste_conteneur_id')->nullable()->constrained('manifeste_conteneurs')->nullOnDelete();
            $table->string('bl_reference', 64);
            $table->string('champ', 40);
            $table->text('valeur_lue')->nullable();
            $table->text('valeur_corrigee')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['manifeste_id', 'manifeste_bl_id']);
        });

        $maintenant = now();

        DB::table('manifeste_bls')
            ->where('volume_saisi', true)
            ->orderBy('id')
            ->get(['id', 'manifeste_id', 'reference', 'volume_m3', 'updated_at'])
            ->each(static function (object $bl) use ($maintenant): void {
                DB::table('manifeste_corrections')->insert([
                    'manifeste_id' => $bl->manifeste_id,
                    'manifeste_bl_id' => $bl->id,
                    'bl_reference' => $bl->reference,
                    'champ' => 'volume_m3',
                    'valeur_lue' => null,
                    'valeur_corrigee' => $bl->volume_m3,
                    'created_at' => $bl->updated_at ?? $maintenant,
                    'updated_at' => $bl->updated_at ?? $maintenant,
                ]);
            });

        Schema::table('manifeste_bls', function (Blueprint $table) {
            $table->dropColumn('volume_saisi');
        });
    }

    public function down(): void
    {
        Schema::table('manifeste_bls', function (Blueprint $table) {
            $table->boolean('volume_saisi')->default(false)->after('volume_m3');
        });

        Schema::dropIfExists('manifeste_corrections');
    }
};
