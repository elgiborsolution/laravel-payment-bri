<?php

namespace ESolution\BriPayments;

use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
use ESolution\BriPayments\Qris\QrisClient;
use ESolution\BriPayments\Briva\BrivaClient;
use ESolution\BriPayments\Http\Controllers\AuthTokenB2BController;
use ESolution\BriPayments\Http\Controllers\QrisNotificationController;
use ESolution\BriPayments\Http\Controllers\BrivaNotificationController;
use ESolution\BriPayments\Http\Controllers\BrivaNotificationMultipleTenantController;
use ESolution\BriPayments\Http\Controllers\QrisNotificationMultipleTenantController;
use ESolution\BriPayments\Http\Middleware\AuthB2BMiddleware;

class BriPaymentsServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/bri.php', 'bri');
        LegacyConfig::installCommand('bri', 'bri:install');

        $this->app->singleton(QrisClient::class, fn ($app) =>
            new QrisClient($app['config']->get('bri'))
        );

        $this->app->singleton(BrivaClient::class, fn ($app) =>
            new BrivaClient($app['config']->get('bri'))
        );
    }

    public function boot()
    {
        LegacyConfig::assertAbsent('elgibor-solution/laravel-payment-bri', 'bri', [
            'qris.notify' => ['moved to routes.endpoints.qris_notify (uri/enabled; middleware = routes.webhook_middleware + auth.b2b)', ['enabled' => true, 'uri' => 'bri/qris/notify', 'middleware' => ['api', 'auth.b2b']]],
            'qris.notify_tenant' => ['moved to routes.endpoints.qris_notify_tenant', ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify', 'middleware' => ['api', 'auth.b2b']]],
            'briva.notify_auth' => ['moved to routes.endpoints.briva_token (middleware = routes.webhook_middleware)', ['enabled' => true, 'uri' => 'bri/snap/v1.0/access-token/b2b', 'middleware' => ['api']]],
            'briva.notify_tenant_auth' => ['moved to routes.endpoints.briva_token_tenant', ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/access-token/b2b', 'middleware' => ['api']]],
            'briva.notify' => ['moved to routes.endpoints.briva_notify', ['enabled' => true, 'uri' => 'bri/snap/v1.0/transfer-va/notify-payment-intrabank', 'middleware' => ['api', 'auth.b2b']]],
            'briva.notify_tenant' => ['moved to routes.endpoints.briva_notify_tenant', ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank', 'middleware' => ['api', 'auth.b2b']]],
            // `enabled` is not compared: it came from BRI_SIGNATURE_HELPER, which routes.endpoints.signature_helper still reads.
            'signature_helper.middleware' => ['moved: the helper uses routes.webhook_middleware + auth.b2b; enable it with routes.endpoints.signature_helper.enabled', ['api', 'auth.b2b']],
            'qris.private_key_path' => 'unused (outbound SNAP signs with common.private_key / common.private_key_path, or bri_clients.private_key); delete',
        ], [
            'BRI_SNAP_PRIVATE_KEY_PATH' => 'unused (feeds the removed qris.private_key_path); delete it',
        ]);

        $this->app['router']->aliasMiddleware('auth.b2b', AuthB2BMiddleware::class);

        $config = [__DIR__ . '/../config/bri.php' => config_path('bri.php')];
        $this->publishes($config, 'bri-config');

        // Migrations are publish-only (not auto-loaded).
        $this->publishes([__DIR__ . '/../database/migrations/' => database_path('migrations')], 'bri-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([Console\InstallCommand::class, Console\ScrubSecretsCommand::class]);
        }

        $this->registerRoutes();
    }

    /** Provider callbacks only: webhooks() groups (SNAP formats, never the envelope); auth.b2b is not configurable. */
    private function registerRoutes(): void
    {
        // An enabled endpoint without a uri registers nothing (never a catch-all on the bare prefix).
        $endpoint = fn (string $name, string $key = 'uri'): ?string => config("bri.routes.endpoints.{$name}.enabled", false)
            && is_string($uri = config("bri.routes.endpoints.{$name}.{$key}")) && trim($uri, '/') !== ''
            ? $uri
            : null;

        PackageRoutes::webhooks('bri', function () use ($endpoint) {
            if ($uri = $endpoint('briva_token')) {
                Route::post($uri, [AuthTokenB2BController::class, 'handle'])->name('bri.briva.notify_auth');
            }
            if ($uri = $endpoint('briva_token_tenant')) {
                Route::post($uri, [AuthTokenB2BController::class, 'handle'])->name('bri.briva.notify_tenant_auth');
            }

            Route::middleware('auth.b2b')->group(function () use ($endpoint) {
                if ($uri = $endpoint('signature_helper')) {
                    Route::post($uri, [AuthTokenB2BController::class, 'getSignature'])->name('bri.briva.signature');
                }
                if ($uri = $endpoint('signature_helper', 'tenant_uri')) {
                    Route::post($uri, [AuthTokenB2BController::class, 'getSignature'])->name('bri.briva.signature-tenant');
                }
                if ($uri = $endpoint('qris_notify')) {
                    Route::post($uri, [QrisNotificationController::class, 'handle'])->name('bri.qris.notify');
                }
                if ($uri = $endpoint('briva_notify')) {
                    Route::post($uri, [BrivaNotificationController::class, 'handle'])->name('bri.briva.notify');
                }
                if ($uri = $endpoint('briva_notify_tenant')) {
                    Route::post($uri, [BrivaNotificationMultipleTenantController::class, 'handle'])->name('bri.briva.notify_tenant');
                }
                if ($uri = $endpoint('qris_notify_tenant')) {
                    Route::post($uri, [QrisNotificationMultipleTenantController::class, 'handle'])->name('bri.qris.notify_tenant');
                }
            });
        });
    }
}
