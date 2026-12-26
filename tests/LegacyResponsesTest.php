<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Testing\BriCallback;
use ESolution\BriPayments\Testing\BriFake;

/**
 * Golden bodies of every callback route, recorded from 3.4.0 (RECORD_LEGACY=1 on the old code).
 * Callbacks answer in BRI's SNAP format: byte-identical with the envelope off AND on.
 */
class LegacyResponsesTest extends TestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/legacy/responses.json';

    protected function setUp(): void
    {
        parent::setUp();
        BriFake::fake();
        BriFake::client();
        BriFake::client('t1');
        BriQrisPaymentLog::create(['reff_id' => 'INV-Q', 'amount' => '10000.00', 'status' => 'WAITING_PAYMENT']);
        BriQrisPaymentLog::create(['tenant_id' => 't1', 'reff_id' => 'INV-QT', 'amount' => '10000.00', 'status' => 'WAITING_PAYMENT']);
        BriVaPaymentLog::create(['customer_no' => '0000000000001', 'bri_va_number' => '   777770000000000001', 'amount' => '50000.00', 'status' => 'WAITING_PAYMENT']);
        BriVaPaymentLog::create(['tenant_id' => 't1', 'customer_no' => '0000000000002', 'bri_va_number' => '   777770000000000002', 'amount' => '50000.00', 'status' => 'WAITING_PAYMENT']);
    }

    /** @return array<string, array{status: int, body: string}> */
    private function scenario(): array
    {
        $qris = BriQrisPaymentLog::where('reff_id', 'INV-Q')->first();
        $qrisTenant = BriQrisPaymentLog::where('reff_id', 'INV-QT')->first();
        $va = BriVaPaymentLog::where('customer_no', '0000000000001')->first();
        $vaTenant = BriVaPaymentLog::where('customer_no', '0000000000002')->first();
        $qrisPaid = BriCallback::qrisPaid($qris, ['originalReferenceNo' => 'REF-1']);
        $brivaPaid = BriCallback::brivaPaid($va, ['paymentRequestId' => 'PAY-1']);

        $cases = [
            'token' => fn () => BriCallback::token()->send($this),
            'token_tenant' => fn () => BriCallback::token('t1')->send($this),
            'token_bad_signature' => fn () => $this->postJson('/bri/snap/v1.0/access-token/b2b', ['grantType' => 'client_credentials'], [
                'X-CLIENT-KEY' => BriFake::client()->client_id, 'X-TIMESTAMP' => now()->format('Y-m-d\TH:i:sP'), 'X-SIGNATURE' => base64_encode('forged'),
            ]),
            'qris_missing_bearer' => fn () => $this->postJson('/bri/qris/notify', []),
            'qris_invalid_token' => fn () => $this->postJson('/bri/qris/notify', [], ['Authorization' => 'Bearer nope']),
            'qris_bad_signature' => function () use ($qris) {
                [$method, $uri, $raw, $headers] = BriCallback::qrisPaid($qris)->toRequest();

                return $this->call($method, $uri, [], [], [], $this->server(['X-SIGNATURE' => base64_encode('x')] + $headers), $raw);
            },
            'qris_invalid_field' => fn () => BriCallback::qrisPaid($qris, ['amount' => ['value' => 'abc']])->send($this),
            'qris_pending_status' => fn () => BriCallback::qrisPaid($qris, ['originalReferenceNo' => 'REF-P', 'latestTransactionStatus' => '03'])->send($this),
            'qris_amount_mismatch' => fn () => BriCallback::qrisPaid($qris, ['originalReferenceNo' => 'REF-M', 'amount' => ['value' => '1.00']])->send($this),
            'qris_unknown_bill' => fn () => BriCallback::qrisPaid($qris, ['originalReferenceNo' => 'REF-U', 'originalPartnerReferenceNo' => 'NOPE'])->send($this),
            'qris_paid' => fn () => $qrisPaid->send($this),
            'qris_redelivery' => fn () => $qrisPaid->send($this),
            'qris_tenant_paid' => fn () => BriCallback::qrisPaid($qrisTenant, ['originalReferenceNo' => 'REF-T'])->send($this),
            'briva_missing_va' => fn () => BriCallback::brivaPaid($va, ['virtualAccountNo' => ''])->send($this),
            'briva_amount_mismatch' => fn () => BriCallback::brivaPaid($va, ['paymentRequestId' => 'PAY-M', 'additionalInfo' => ['paymentAmount' => '1.00']])->send($this),
            'briva_paid' => fn () => $brivaPaid->send($this),
            'briva_redelivery' => fn () => $brivaPaid->send($this),
            'briva_tenant_paid' => fn () => BriCallback::brivaPaid($vaTenant, ['paymentRequestId' => 'PAY-T'])->send($this),
        ];

        $out = [];
        foreach ($cases as $name => $call) {
            $response = $call();
            // issued tokens are random; everything else is deterministic
            $body = preg_replace('/"accessToken":"[^"]+"/', '"accessToken":"<token>"', (string) $response->getContent());
            $out[$name] = ['status' => $response->getStatusCode(), 'body' => $body];
        }

        return $out;
    }

    /** @param  array<string, string>  $headers */
    private function server(array $headers): array
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
        }

        return $server;
    }

    public function test_callbacks_are_byte_identical_to_3_4_with_envelope_off(): void
    {
        if (getenv('RECORD_LEGACY')) {
            if (getenv('CI')) {
                $this->fail('RECORD_LEGACY must never run in CI.');
            }
            file_put_contents(self::FIXTURE, json_encode($this->scenario(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            $this->markTestIncomplete('Recorded legacy responses; rerun without RECORD_LEGACY.');
        }

        config(['elgibor.responses.envelope' => false]);
        $this->assertSame(json_decode(file_get_contents(self::FIXTURE), true), $this->scenario());
    }

    public function test_callbacks_keep_provider_format_with_envelope_on(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $this->assertSame(json_decode(file_get_contents(self::FIXTURE), true), $this->scenario());
    }
}
