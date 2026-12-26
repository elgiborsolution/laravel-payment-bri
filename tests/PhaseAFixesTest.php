<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Exceptions\BriApiException;
use ESolution\BriPayments\Exceptions\BriConfigException;
use ESolution\BriPayments\Exceptions\BriException;
use ESolution\BriPayments\Support\BriConfig;
use ESolution\BriPayments\Support\HttpClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class PhaseAFixesTest extends TestCase
{
    public function test_base_url_has_no_default(): void
    {
        $this->assertNull((require __DIR__ . '/../config/bri.php')['base_url']);
    }

    public function test_api_call_without_base_url_throws_config_exception(): void
    {
        Http::fake();

        try {
            (new HttpClient(['base_url' => null]))->post('/snap/v1.0/access-token/b2b', ['grantType' => 'client_credentials']);
            $this->fail('Expected BriConfigException');
        } catch (BriConfigException $e) {
            $this->assertStringContainsString('BRI_BASE_URL', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_api_call_uses_configured_base_url(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        (new HttpClient(['base_url' => 'https://bri.example/']))->post('/x', ['a' => 1]);

        Http::assertSent(fn ($r) => $r->url() === 'https://bri.example/x');
    }

    public function test_tenant_without_base_url_falls_back_to_config_not_sandbox(): void
    {
        config(['bri.base_url' => null]);
        DB::table('bri_clients')->insert(['tenant_id' => 'tx', 'client_id' => 'c', 'client_secret' => 's', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertNull(BriConfig::for('tx')['base_url']);

        config(['bri.base_url' => 'https://partner.api.bri.co.id']);
        cache()->forget('bri_client_tx');
        $this->assertSame('https://partner.api.bri.co.id', BriConfig::for('tx')['base_url']);
    }

    public function test_failed_delete_throws_api_exception(): void
    {
        Http::fake(['*' => Http::response('nope', 500)]);

        $this->expectException(BriApiException::class);
        $this->expectExceptionMessage('BRI request failed: 500');
        (new HttpClient(['base_url' => 'https://bri.example']))->delete('/x');
    }

    public function test_exceptions_share_package_base(): void
    {
        $this->assertInstanceOf(BriException::class, new BriApiException('x'));
        $this->assertInstanceOf(BriException::class, new BriConfigException('x'));
        $this->assertInstanceOf(\RuntimeException::class, new BriException('x'));
    }

    public function test_migration_backfills_normalized_va_column(): void
    {
        $migration = require __DIR__ . '/../database/migrations/2026_12_26_000005_add_bri_va_number_clean_to_bri_va_payment_logs_table.php';
        $migration->down();
        $this->assertFalse(Schema::hasColumn('bri_va_payment_logs', 'bri_va_number_clean'));
        DB::table('bri_va_payment_logs')->insert(['bri_va_number' => '   77777 0001', 'amount' => '1.00', 'status' => 'PENDING']);
        DB::table('bri_va_payment_logs')->insert(['bri_va_number' => null, 'amount' => '1.00', 'status' => 'PENDING']);

        $migration->up();
        $migration->up(); // guarded: safe to re-run

        $this->assertSame(['777770001', null], DB::table('bri_va_payment_logs')->orderBy('id')->pluck('bri_va_number_clean')->all());
        $this->assertTrue(Schema::hasIndex('bri_va_payment_logs', ['bri_va_number_clean']));
    }
}
