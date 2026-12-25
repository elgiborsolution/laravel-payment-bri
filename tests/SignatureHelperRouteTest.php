<?php

namespace ESolution\BriPayments\Tests;

use Illuminate\Support\Facades\Route;

class SignatureHelperRouteTest extends TestCase
{
    public function test_private_key_signing_route_is_not_registered(): void
    {
        $this->assertFalse(Route::has('bri.briva.signature-auth'));

        $this->postJson('bri/get-signature-auth', [], [
            'X-CLIENT-KEY' => 'any',
            'X-TIMESTAMP' => now()->format('Y-m-d\TH:i:sP'),
        ])->assertNotFound();
    }

    public function test_symmetric_signature_helper_is_off_by_default(): void
    {
        $this->assertFalse(Route::has('bri.briva.signature'));
        $this->assertFalse(Route::has('bri.briva.signature-tenant'));
    }
}
