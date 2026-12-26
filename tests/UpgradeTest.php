<?php

namespace ESolution\BriPayments\Tests;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\BriPayments\BriPaymentsServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 4.0 breaks: removed keys fail loudly, routes config shape, install command. */
class UpgradeTest extends TestCase
{
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new BriPaymentsServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    /** The 3.x shipped endpoint arrays. */
    private function oldDefaults(): array
    {
        return [
            'bri.qris.notify' => ['enabled' => true, 'uri' => 'bri/qris/notify', 'middleware' => ['api', 'auth.b2b']],
            'bri.qris.notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify', 'middleware' => ['api', 'auth.b2b']],
            'bri.briva.notify_auth' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/access-token/b2b', 'middleware' => ['api']],
            'bri.briva.notify_tenant_auth' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/access-token/b2b', 'middleware' => ['api']],
            'bri.briva.notify' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/transfer-va/notify-payment-intrabank', 'middleware' => ['api', 'auth.b2b']],
            'bri.briva.notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank', 'middleware' => ['api', 'auth.b2b']],
            'bri.signature_helper' => ['enabled' => true, 'middleware' => ['api', 'auth.b2b']], // enabled via BRI_SIGNATURE_HELPER
        ];
    }

    public function test_untouched_3x_published_config_is_inert(): void
    {
        config($this->oldDefaults());

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'bri.qris.notify' => ['enabled' => true, 'uri' => 'payments/bri/qris', 'middleware' => ['api', 'auth.b2b']],
            'bri.briva.notify_auth.enabled' => false,
            'bri.signature_helper.middleware' => ['api'],
            'bri.qris.private_key_path' => 'keys/bri.pem',
            'bri.removed_env' => ['BRI_SNAP_PRIVATE_KEY_PATH' => true],
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            foreach (['bri.qris.notify: moved to routes.endpoints.qris_notify', 'bri.briva.notify_auth', 'bri.signature_helper.middleware', 'bri.qris.private_key_path', 'env BRI_SNAP_PRIVATE_KEY_PATH'] as $needle) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        }

        foreach (['route:cache', 'queue:work'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'bri:install');
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_only_this_packages_install_command_warns_on_old_config(): void
    {
        config(['bri.qris.private_key_path' => 'keys/bri.pem']);

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'bri:install'); // declared in register() via LegacyConfig::installCommand
        Log::shouldHaveReceived('warning')->once();

        foreach (['bni:install', 'passport:install', 'migrate'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }
    }

    public function test_routes_block_without_prefix_fails_route_cache(): void
    {
        config(['bri.routes' => ['endpoints' => []]]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: true, command: 'route:cache');
    }

    public function test_endpoints_prefix_and_middleware_come_from_config_and_auth_b2b_is_always_appended(): void
    {
        config([
            'bri.routes.prefix' => 'hooks',
            'bri.routes.webhook_middleware' => ['api', 'throttle:bri'],
            'bri.routes.endpoints.qris_notify.uri' => 'bank/qris',
            'bri.routes.endpoints.signature_helper.enabled' => true,
        ]);
        $this->bootProviderAgain(console: true);

        $routes = collect(Route::getRoutes()->getRoutes())->keyBy->uri();
        $this->assertSame(['api', 'throttle:bri', 'auth.b2b'], $routes['hooks/bank/qris']->gatherMiddleware());
        $this->assertSame('bri.qris.notify', $routes['hooks/bank/qris']->getName());
        $this->assertSame(['api', 'throttle:bri'], $routes['hooks/bri/snap/v1.0/access-token/b2b']->gatherMiddleware());
        $this->assertSame(['api', 'throttle:bri', 'auth.b2b'], $routes['hooks/bri/{tenant}/get-signature']->gatherMiddleware());
    }

    public function test_disabled_routes_and_endpoints_register_nothing(): void
    {
        $before = count(Route::getRoutes());
        config(['bri.routes.enabled' => false]);
        $this->bootProviderAgain(console: true);
        $this->assertSame($before, count(Route::getRoutes()));

        config(['bri.routes.enabled' => true, 'bri.routes.prefix' => 'only']);
        foreach (array_keys(config('bri.routes.endpoints')) as $name) {
            config(["bri.routes.endpoints.{$name}.enabled" => $name === 'briva_token']);
        }
        $this->bootProviderAgain(console: true);
        $this->assertSame(['only/bri/snap/v1.0/access-token/b2b'], collect(Route::getRoutes()->getRoutes())->map->uri()->filter(fn ($u) => str_starts_with($u, 'only/'))->values()->all());
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('bri.php');
        $migrations = fn () => glob(database_path('migrations/*bri_*.php')) ?: [];
        File::delete($target);
        File::delete($migrations());

        try {
            $this->artisan('bri:install')->expectsOutputToContain('bri_clients')->assertSuccessful();
            $this->assertFileExists($target);
            $count = count($migrations());
            $this->assertGreaterThan(0, $count);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('bri:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));
            $this->assertCount($count, $migrations());

            $this->artisan('bri:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
            $this->assertCount($count, $migrations());
        } finally {
            File::delete($target);
            File::delete($migrations());
        }
    }

    public function test_enabled_endpoint_without_uri_registers_nothing(): void
    {
        config(['bri.routes.prefix' => 'nouri', 'bri.routes.endpoints.qris_notify.uri' => null, 'bri.routes.endpoints.signature_helper' => ['enabled' => true, 'uri' => 'nouri-helper']]);
        $this->bootProviderAgain(console: true);

        $uris = collect(Route::getRoutes()->getRoutes())->map->uri();
        $this->assertNotContains('nouri', $uris);
        $this->assertContains('nouri/nouri-helper', $uris);
        $this->assertNotContains('nouri/bri/qris/notify', $uris);
    }
}
