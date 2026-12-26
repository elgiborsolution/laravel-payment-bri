<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\BriPaymentsServiceProvider;
use Illuminate\Support\ServiceProvider;

class PublishTagsTest extends TestCase
{
    public function test_standard_tags_publish_and_the_3x_aliases_are_gone(): void
    {
        foreach (['config', 'migrations'] as $kind) {
            $this->assertNotEmpty(ServiceProvider::pathsToPublish(BriPaymentsServiceProvider::class, "bri-{$kind}"), "bri-{$kind} publishes nothing");
            $this->assertSame([], ServiceProvider::pathsToPublish(BriPaymentsServiceProvider::class, "bri-payments-{$kind}"));
        }
    }
}
