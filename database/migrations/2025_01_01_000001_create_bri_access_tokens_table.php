<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rerun-safe: never drop or recreate a table that already holds data.
        if (Schema::hasTable('bri_access_tokens')) {
            return;
        }

        Schema::create('bri_access_tokens', function (Blueprint $table) {
            $table->id();

            // Hubungkan ke clients (jadi bisa multi-tenant otomatis)
            $table->unsignedBigInteger('client_id');
            $table->foreign('client_id')->references('id')->on('bri_clients')->onDelete('cascade');

            $table->string('token')->unique();
            $table->timestamp('expires_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bri_access_tokens');
    }
};
