<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rerun-safe: never drop or recreate a table that already holds data.
        if (Schema::hasTable('bri_payment_notifications')) {
            return;
        }

        Schema::create('bri_payment_notifications', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('channel', 20)->comment('qris | briva');
            $table->string('reference', 191)->comment('BRI payment reference (originalReferenceNo / paymentRequestId)');
            $table->string('tenant_id', 100)->default('')->comment('Empty for single-tenant');
            $table->json('payload')->nullable();
            $table->timestamps();

            // A repeated callback for the same payment is a no-op.
            $table->unique(['channel', 'tenant_id', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bri_payment_notifications');
    }
};
