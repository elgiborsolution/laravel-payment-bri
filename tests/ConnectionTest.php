<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Models\BriVaPaymentLog;

class ConnectionTest extends TestCase
{
    public function test_models_use_default_connection_when_not_configured(): void
    {
        putenv('DB_CONNECTION=mysql'); // must be ignored
        $this->app['config']->set('database.default', 'testing');

        $this->assertSame('testing', (new BriVaPaymentLog())->getConnection()->getName());
        putenv('DB_CONNECTION=testing');
    }

    public function test_models_follow_runtime_default_switch(): void
    {
        $this->app['config']->set('database.connections.tenant', $this->app['config']->get('database.connections.testing'));
        $this->app['config']->set('database.default', 'tenant');

        $this->assertSame('tenant', (new BriVaPaymentLog())->getConnection()->getName());
        $this->app['config']->set('database.default', 'testing'); // restore for migration teardown
    }

    public function test_package_connection_override(): void
    {
        $this->app['config']->set('bri.connection', 'central');

        $this->assertSame('central', (new BriVaPaymentLog())->getConnectionName());
    }
}
