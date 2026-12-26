<?php

namespace ESolution\BriPayments\Tests;

use Illuminate\Support\Facades\DB;

class MigrationRerunTest extends TestCase
{
    public function test_rerunning_create_migrations_keeps_existing_rows(): void
    {
        $this->issueToken('t1');
        DB::table('bri_payment_notifications')->insert(['channel' => 'qris', 'reference' => 'R1', 'tenant_id' => '']);
        DB::table('bri_va_payment_logs')->insert(['reff_id' => 'VA-1', 'amount' => '1.00']);
        DB::table('bri_qris_payment_logs')->insert(['reff_id' => 'QR-1', 'amount' => '1.00']);

        foreach (glob(__DIR__ . '/../database/migrations/*_create_*.php') as $file) {
            (require $file)->up();
        }

        foreach (['bri_clients', 'bri_access_tokens', 'bri_payment_notifications', 'bri_va_payment_logs', 'bri_qris_payment_logs'] as $table) {
            $this->assertSame(1, DB::table($table)->count(), "$table lost its rows on re-run");
        }
    }

    public function test_rerunning_client_and_token_migrations_keeps_credentials(): void
    {
        $this->issueToken('t1');

        foreach (['000000_create_bri_clients_table', '000001_create_bri_access_tokens_table'] as $name) {
            (require __DIR__ . "/../database/migrations/2025_01_01_{$name}.php")->up();
        }

        $this->assertSame(1, DB::table('bri_clients')->count(), 'bri_clients lost its rows on re-run');
        $this->assertSame(1, DB::table('bri_access_tokens')->count(), 'bri_access_tokens lost its rows on re-run');
    }
}
