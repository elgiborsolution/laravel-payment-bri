<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Events\QrisPaymentNotified;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Uses the default route middleware (auth.b2b on notifications). */
class B2BAuthTest extends TestCase
{
    private $privateKey;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $app['config']->set('bri.qris.public_key', openssl_pkey_get_details($this->privateKey)['key']);
    }

    private function requestToken(string $timestamp, string $uri = 'bri/snap/v1.0/access-token/b2b', string $clientKey = 'client-single')
    {
        openssl_sign($clientKey . '|' . $timestamp, $sig, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $this->postJson($uri, ['grantType' => 'client_credentials'], [
            'X-CLIENT-KEY' => $clientKey,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => base64_encode($sig),
        ]);
    }

    public function test_token_is_issued_and_stored_hashed_and_authorizes_notifications(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $this->issueToken(); // client row "client-single"

        $token = $this->requestToken(now()->format('Y-m-d\TH:i:sP'))->assertOk()->json('accessToken');

        $this->assertFalse(DB::table('bri_access_tokens')->where('token', $token)->exists());
        $this->assertTrue(DB::table('bri_access_tokens')->where('token', hash('sha256', $token))->exists());

        BriQrisPaymentLog::create(['reff_id' => 'INV-1', 'amount' => '10.00', 'status' => 'WAITING_PAYMENT']);
        $body = [
            'originalReferenceNo' => 'R1', 'originalPartnerReferenceNo' => 'INV-1', 'latestTransactionStatus' => '00',
            'amount' => ['value' => '10.00', 'currency' => 'IDR'],
        ];
        $this->postJson('/bri/qris/notify', $body, $this->snapHeaders('/bri/qris/notify', $body, $token, self::SECRET . ''))
            ->assertOk();

        Event::assertDispatched(QrisPaymentNotified::class, fn ($e) => ! array_key_exists('client', $e->payload));
    }

    public function test_stale_token_request_is_rejected(): void
    {
        $this->issueToken('t1');
        DB::table('bri_clients')->update(['qris_public_key' => openssl_pkey_get_details($this->privateKey)['key']]);

        $this->requestToken(now()->subHour()->format('Y-m-d\TH:i:sP'), 'bri/t1/snap/v1.0/access-token/b2b', 'client-t1')
            ->assertStatus(400);
        $this->assertSame(1, DB::table('bri_access_tokens')->count()); // only the fixture token
    }

    public function test_notification_without_token_is_rejected(): void
    {
        $this->postJson('/bri/qris/notify', [])->assertStatus(400);
    }

    public function test_tenant_token_cannot_use_single_tenant_route(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $token = $this->issueToken('t1');
        BriQrisPaymentLog::create(['reff_id' => 'INV-1', 'amount' => '10.00', 'status' => 'WAITING_PAYMENT']);
        $body = [
            'originalReferenceNo' => 'R1', 'originalPartnerReferenceNo' => 'INV-1', 'latestTransactionStatus' => '00',
            'amount' => ['value' => '10.00', 'currency' => 'IDR'],
        ];

        // Correctly signed with tenant t1's own secret, but t1 does not own the single-tenant route.
        $this->postJson('/bri/qris/notify', $body, $this->snapHeaders('/bri/qris/notify', $body, $token, self::SECRET . 't1'))
            ->assertUnauthorized();

        Event::assertNotDispatched(QrisPaymentNotified::class);
    }
}
