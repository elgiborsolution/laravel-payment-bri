<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Events\BrivaPaymentTenantNotified;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use Illuminate\Support\Facades\Event;

class BrivaNotificationTest extends TestCase
{
    private const PATH = '/bri/t1/snap/v1.0/transfer-va/notify-payment-intrabank';
    private const SIGNED_PATH = '/snap/v1.0/transfer-va/notify-payment-intrabank';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('bri.briva.notify_tenant.middleware', ['api']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->issueToken('t1');
    }

    private function payload(string $requestId = 'PAY-1', string $amount = '50000.00'): array
    {
        return [
            'partnerServiceId' => '   77777',
            'customerNo' => '0000000000001',
            'virtualAccountNo' => '   777770000000000001',
            'paymentRequestId' => $requestId,
            'trxDateTime' => now()->format('Y-m-d\TH:i:sP'),
            'additionalInfo' => ['paymentAmount' => $amount],
        ];
    }

    private function bill(): BriVaPaymentLog
    {
        return BriVaPaymentLog::create([
            'tenant_id' => 't1', 'customer_no' => '0000000000001', 'bri_va_number' => '   777770000000000001',
            'amount' => '50000.00', 'status' => 'WAITING_PAYMENT',
        ]);
    }

    private function send(array $body, string $secret = self::SECRET . 't1', ?string $timestamp = null)
    {
        return $this->postJson(self::PATH, $body, $this->snapHeaders(self::SIGNED_PATH, $body, 'tok', $secret, $timestamp));
    }

    public function test_valid_payment_is_settled_once(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $bill = $this->bill();

        $this->send($this->payload())->assertOk()->assertJson(['responseCode' => '2003400']);
        $this->send($this->payload())->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(BrivaPaymentTenantNotified::class, 1);
        Event::assertDispatched(BrivaPaymentTenantNotified::class, fn ($e) => ! array_key_exists('Authorization', $e->headers));
    }

    public function test_forged_signature_is_rejected_without_event(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $bill = $this->bill();

        $response = $this->send($this->payload(), 'wrong-secret');

        Event::assertNotDispatched(BrivaPaymentTenantNotified::class);
        $response->assertUnauthorized();
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
    }

    public function test_stale_timestamp_is_rejected_without_event(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $this->bill();

        // Correctly signed, but outside the freshness window.
        $response = $this->send($this->payload(), self::SECRET . 't1', now()->addMinutes(10)->format('Y-m-d\TH:i:sP'));

        Event::assertNotDispatched(BrivaPaymentTenantNotified::class);
        $response->assertUnauthorized();
    }

    public function test_amount_mismatch_is_rejected(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $bill = $this->bill();

        $this->send($this->payload('PAY-1', '49999.99'))->assertNotFound()->assertJson(['responseCode' => '4043413']);

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(BrivaPaymentTenantNotified::class);
    }

    public function test_second_payment_on_already_paid_bill_fires_no_event(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $this->bill();

        $this->send($this->payload('PAY-1'))->assertOk();
        $this->send($this->payload('PAY-2'))->assertOk();

        Event::assertDispatchedTimes(BrivaPaymentTenantNotified::class, 1);
    }

    public function test_signature_over_raw_body_bytes_is_accepted(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $bill = $this->bill();
        // Unpadded partnerServiceId/virtualAccountNo, pretty-printed: signed exactly as sent.
        $body = $this->payload();
        $body['partnerServiceId'] = '77777';
        $body['virtualAccountNo'] = '777770000000000001';
        $raw = json_encode($body, JSON_PRETTY_PRINT);
        $timestamp = now()->format('Y-m-d\TH:i:sP');
        $signature = base64_encode(hash_hmac('sha512', 'POST:' . self::SIGNED_PATH . ':tok:' . hash('sha256', $raw) . ':' . $timestamp, self::SECRET . 't1', true));

        $this->call('POST', self::PATH, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer tok',
            'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $raw)->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
    }

    public function test_missing_amount_is_a_format_error_not_a_permanent_reject(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $this->bill();
        $body = $this->payload();
        unset($body['additionalInfo']);

        $this->send($body)->assertStatus(400)->assertJson(['responseCode' => '4003401']);
        Event::assertNotDispatched(BrivaPaymentTenantNotified::class);
    }

    public function test_billed_total_amount_is_not_accepted_as_paid_amount(): void
    {
        Event::fake([BrivaPaymentTenantNotified::class]);
        $bill = $this->bill();
        $body = $this->payload();
        unset($body['additionalInfo']);
        $body['totalAmount'] = ['value' => '50000.00', 'currency' => 'IDR'];
        $body['paidAmount'] = ['value' => '50000.00', 'currency' => 'IDR'];

        $this->send($body)->assertStatus(400);
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(BrivaPaymentTenantNotified::class);
    }
}
