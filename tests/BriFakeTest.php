<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Briva\BrivaSnapClient;
use ESolution\BriPayments\Events\BrivaPaymentTenantNotified;
use ESolution\BriPayments\Events\QrisPaymentPaid;
use ESolution\BriPayments\Exceptions\BriApiException;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Qris\QrisMultiTenantClient;
use ESolution\BriPayments\Testing\BriCallback;
use ESolution\BriPayments\Testing\BriFake;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** End-to-end through the real clients, signatures and notification routes, using only the shipped fakes. */
class BriFakeTest extends TestCase
{
    public function test_briva_va_created_then_paid_callback_fires_event_once(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $bri = BriFake::fake();
        BriFake::client('t1');

        $res = (new BrivaSnapClient('t1'))->createVa(['virtualAccountName' => 'Budi', 'trxId' => 'INV-1'], '50000.00');

        $this->assertSame('2002700', $res['responseCode']);
        $bri->assertVaCreated(fn ($body) => $body['totalAmount']['value'] === '50000.00' && $body['trxId'] === 'INV-1');
        $bill = BriVaPaymentLog::where('reff_id', 'INV-1')->firstOrFail();
        $this->assertSame('WAITING_PAYMENT', $bill->status);

        $callback = BriCallback::brivaPaid($bill);
        $callback->send($this)->assertOk()->assertJson(['responseCode' => '2003400']);
        $callback->send($this)->assertOk(); // BRI retry: duplicate, no side effects

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(BrivaPaymentTenantNotified::class, 1);
    }

    public function test_qris_generated_then_paid_callback_fires_qris_payment_paid_once(): void
    {
        Event::fake([QrisPaymentPaid::class]);
        $bri = BriFake::fake();

        $res = (new QrisMultiTenantClient())->generateQr('INV-9', '10000');

        $this->assertSame('2004700', $res['responseCode']);
        $bri->assertQrGenerated(fn ($body) => $body['partnerReferenceNo'] === 'INV-9');
        $bill = BriQrisPaymentLog::where('reff_id', 'INV-9')->firstOrFail();
        $this->assertSame('WAITING_PAYMENT', $bill->status);

        $callback = BriCallback::qrisPaid($bill);
        $callback->send($this)->assertOk();
        $callback->send($this)->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(QrisPaymentPaid::class, 1);
        Event::assertDispatched(QrisPaymentPaid::class, fn ($e) => $e->tenant === null && $e->billVerified);
    }

    public function test_amount_mismatch_is_rejected_via_to_request(): void
    {
        Event::fake([QrisPaymentPaid::class]);
        BriFake::fake();
        $bill = BriQrisPaymentLog::create(['tenant_id' => 'default', 'reff_id' => 'INV-2', 'amount' => '10000.00', 'status' => 'WAITING_PAYMENT']);

        [$method, $uri, $raw, $headers] = BriCallback::qrisPaid($bill, ['amount' => ['value' => '9999.00']])->toRequest();
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $this->call($method, $uri, [], [], [], $server, $raw)->assertNotFound()->assertJson(['responseCode' => '4045213']);
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(QrisPaymentPaid::class);
    }

    public function test_tampered_signature_is_rejected(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        BriFake::fake();
        BriFake::client('t1');
        $bill = BriVaPaymentLog::create(['tenant_id' => 't1', 'customer_no' => '0000000000001', 'bri_va_number' => '   777770000000000001', 'amount' => '50000.00', 'status' => 'WAITING_PAYMENT']);

        [, $uri, $raw, $headers] = BriCallback::brivaPaid($bill)->toRequest();
        $headers['X-SIGNATURE'] = base64_encode(str_repeat('x', 64));

        $this->withHeaders($headers)->postJson($uri, json_decode($raw, true))->assertUnauthorized();
        Event::assertNotDispatched(BrivaPaymentTenantNotified::class);
    }

    public function test_failed_create_va_keeps_bill_unpaid_and_token_failure_throws(): void
    {
        $bri = BriFake::fake()->failNext('va.create', 500);
        BriFake::client('t1');

        $res = (new BrivaSnapClient('t1'))->createVa(['virtualAccountName' => 'Budi', 'trxId' => 'INV-3'], '1000.00');

        $this->assertSame('5002700', $res['responseCode']);
        $this->assertSame('PENDING', BriVaPaymentLog::where('reff_id', 'INV-3')->value('status'));

        $bri->failNext('token', 401);
        $this->expectException(BriApiException::class);
        (new QrisMultiTenantClient())->getToken(true);
    }

    public function test_composes_with_app_fakes_and_nothing_sent(): void
    {
        Http::fake(['https://other.example/*' => Http::response(['ok' => true])]);
        $bri = BriFake::fake();

        Http::get('https://other.example/ping');

        $bri->assertNothingSent();
        $bri->assertNotSent('va.create');
    }
}
