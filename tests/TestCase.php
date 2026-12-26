<?php

namespace ESolution\BriPayments\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\BriPayments\BriPaymentsServiceProvider;
use ESolution\BriPayments\Support\SnapSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const SECRET = 'test-client-secret';

    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class, BriPaymentsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('bri.common.client_id', 'single-client');
        $app['config']->set('bri.common.client_secret', self::SECRET);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }

    /** Creates a bri_clients row + a valid B2B bearer token for it; returns the plain token. */
    protected function issueToken(?string $tenant = null): string
    {
        $id = DB::table('bri_clients')->insertGetId([
            'tenant_id' => $tenant,
            'client_id' => 'client-' . ($tenant ?? 'single'),
            'client_secret' => self::SECRET . ($tenant ?? ''),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = Str::random(64);
        DB::table('bri_access_tokens')->insert([
            'client_id' => $id,
            'token' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    protected function snapHeaders(string $path, array $body, string $token, string $secret, ?string $timestamp = null): array
    {
        $timestamp ??= now()->format('Y-m-d\TH:i:sP');
        $signature = (new SnapSignature(['common' => []]))
            ->generateSignature($path, 'POST', $token, $secret, json_encode($body), $timestamp);

        return [
            'Authorization' => 'Bearer ' . $token,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => $signature,
            'X-EXTERNAL-ID' => '123456789',
            'Content-Type' => 'application/json',
        ];
    }
}
