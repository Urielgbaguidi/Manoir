<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal des webhooks FeexPay.
 *
 * `delivery_id` est l'identifiant stable d'un envoi (il ne change pas lors des
 * nouvelles tentatives) : la contrainte d'unicite garantit qu'un meme envoi
 * n'est traite qu'une seule fois. Le payload est conserve pour l'audit et le
 * diagnostic, sans jamais etre expose au client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feexpay_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('delivery_id', 100)->unique();
            $table->string('event', 100)->nullable();
            $table->string('reference', 100)->nullable()->index();
            $table->string('status', 30)->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feexpay_webhook_deliveries');
    }
};
