<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\BriPaymentsServiceProvider;
use Illuminate\Support\ServiceProvider;

class PublishTagsTest extends TestCase
{
    public function test_standard_tags_publish_the_same_paths_as_the_deprecated_ones(): void
    {
        foreach (['config', 'migrations'] as $kind) {
            $standard = ServiceProvider::pathsToPublish(BriPaymentsServiceProvider::class, "bri-{$kind}");
            $legacy = ServiceProvider::pathsToPublish(BriPaymentsServiceProvider::class, "bri-payments-{$kind}");

            $this->assertNotEmpty($standard, "bri-{$kind} publishes nothing");
            $this->assertSame($legacy, $standard);
        }
    }
}
