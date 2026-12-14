<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avis des clients sur un appartement.
 *
 * Un avis par sejour (contrainte d'unicite sur la reservation) : seul un
 * client ayant reellement sejourne peut noter l'appartement. `hidden_at`
 * permet a l'administration de retirer un avis de la page publique sans le
 * supprimer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('room_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment');
            $table->timestamp('hidden_at')->nullable();
            $table->timestamps();

            $table->index(['room_id', 'hidden_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
