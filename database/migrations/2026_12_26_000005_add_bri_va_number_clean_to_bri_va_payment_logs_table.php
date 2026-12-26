<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('bri_va_payment_logs', 'bri_va_number_clean')) {
            Schema::table('bri_va_payment_logs', function (Blueprint $table) {
                // bri_va_number without spaces (BRI pads partnerServiceId); notify lookups match on this, indexed.
                $table->string('bri_va_number_clean', 50)->nullable()->after('bri_va_number');
                $table->index('bri_va_number_clean');
            });
        }

        DB::table('bri_va_payment_logs')
            ->whereNotNull('bri_va_number')
            ->whereNull('bri_va_number_clean')
            ->update(['bri_va_number_clean' => DB::raw("REPLACE(bri_va_number, ' ', '')")]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('bri_va_payment_logs', 'bri_va_number_clean')) {
            Schema::table('bri_va_payment_logs', function (Blueprint $table) {
                $table->dropIndex(['bri_va_number_clean']);
                $table->dropColumn('bri_va_number_clean');
            });
        }
    }
};
