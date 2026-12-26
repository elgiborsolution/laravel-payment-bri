<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Briva\BrivaSnapClient;
use ESolution\BriPayments\Events\BrivaPaymentPaid;
use ESolution\BriPayments\Models\BriPaymentNotification;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use Illuminate\Support\Facades\Cache;
use ESolution\BriPayments\Http\Middleware\AuthB2BMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class BrivaNotificationTest extends TestCase
{
    private const PATH = '/bri/t1/snap/v1.0/transfer-va/notify-payment-intrabank';
    private const SIGNED_PATH = '/snap/v1.0/transfer-va/notify-payment-intrabank';

    protected function setUp(): void
    {
        parent::setUp();
        // auth.b2b is appended in code; the signature check must hold on its own, so skip the token middleware here.
        $this->withoutMiddleware(AuthB2BMiddleware::class);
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
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();

        $this->send($this->payload())->assertOk()->assertJson(['responseCode' => '2003400']);
        $this->send($this->payload())->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 1);
        Event::assertDispatched(BrivaPaymentPaid::class, fn ($e) => ! array_key_exists('Authorization', $e->headers));
    }

    public function test_forged_signature_is_rejected_without_event(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();

        $response = $this->send($this->payload(), 'wrong-secret');

        Event::assertNotDispatched(BrivaPaymentPaid::class);
        $response->assertUnauthorized();
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
    }

    public function test_stale_timestamp_is_rejected_without_event(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $this->bill();

        // Correctly signed, but outside the freshness window.
        $response = $this->send($this->payload(), self::SECRET . 't1', now()->addMinutes(10)->format('Y-m-d\TH:i:sP'));

        Event::assertNotDispatched(BrivaPaymentPaid::class);
        $response->assertUnauthorized();
    }

    public function test_amount_mismatch_is_rejected(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();

        $this->send($this->payload('PAY-1', '49999.99'))->assertNotFound()->assertJson(['responseCode' => '4043413']);

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(BrivaPaymentPaid::class);
    }

    public function test_repeated_payment_request_has_no_side_effects(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();

        $this->send($this->payload('PAY-1'))->assertOk();
        $paidAt = $bill->fresh()->paid_at;
        $this->travel(5)->seconds();
        $this->send($this->payload('PAY-1'))->assertOk()->assertJson(['responseCode' => '2003400']);

        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 1);
        $this->assertEquals($paidAt, $bill->fresh()->paid_at);
        $this->assertSame(1, BriPaymentNotification::count());
    }

    public function test_new_payment_request_on_paid_bill_is_a_duplicate(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();

        $this->send($this->payload('PAY-1'))->assertOk();
        $paidAt = $bill->fresh()->paid_at;
        $this->travel(5)->seconds();
        $this->send($this->payload('PAY-2'))->assertOk()->assertJson(['responseCode' => '2003400']);

        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 1);
        $this->assertEquals($paidAt, $bill->fresh()->paid_at);
        $this->assertSame('PAY-1', $bill->fresh()->callback_payload['paymentRequestId']);
    }

    public function test_va_reopened_by_update_va_accepts_a_new_payment_request(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        DB::table('bri_clients')->where('tenant_id', 't1')->update([
            'base_url' => 'https://bri.example', 'briva_partner_service_id' => '77777',
            'briva_partner_id' => 'p', 'briva_channel_id' => 'c',
        ]);
        Cache::put('bri_snap_va_token-t1', 'out-token', 600);
        Http::fake(['*' => Http::response(['responseCode' => '2002800'])]);
        $bill = BriVaPaymentLog::create([
            'client_id' => 'client-t1', 'tenant_id' => 't1', 'customer_no' => '0000000000001',
            'bri_va_number' => '   777770000000000001', 'amount' => '50000.00', 'status' => 'WAITING_PAYMENT',
        ]);

        $this->send($this->payload('PAY-1'))->assertOk();
        $this->assertSame('PAID', $bill->fresh()->status);

        (new BrivaSnapClient('t1'))->updateVa('777770000000000001', [
            'virtualAccountName' => 'Reuse', 'trxId' => 'INV-2',
            'expiredDate' => now()->addDay()->format('Y-m-d\TH:i:sP'),
        ], '75000.00');
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);

        $this->send($this->payload('PAY-2', '75000.00'))->assertOk()->assertJson(['responseCode' => '2003400']);

        $this->assertSame('PAID', $bill->fresh()->status);
        $this->assertSame('PAY-2', $bill->fresh()->callback_payload['paymentRequestId']);
        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 2);
    }

    public function test_same_payment_request_id_on_another_va_is_a_separate_payment(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $this->bill();
        $other = BriVaPaymentLog::create([
            'tenant_id' => 't1', 'customer_no' => '0000000000002', 'bri_va_number' => '   777770000000000002',
            'amount' => '50000.00', 'status' => 'WAITING_PAYMENT',
        ]);
        $body = array_merge($this->payload('PAY-1'), ['customerNo' => '0000000000002', 'virtualAccountNo' => '   777770000000000002']);

        $this->send($this->payload('PAY-1'))->assertOk();
        $this->send($body)->assertOk();

        $this->assertSame('PAID', $other->fresh()->status);
        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 2);
    }

    public function test_retry_of_payment_recorded_before_upgrade_is_a_duplicate(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();
        $bill->update(['status' => 'PAID']);
        // Pre-3.0.0 key format: paymentRequestId only.
        BriPaymentNotification::create(['channel' => 'briva', 'reference' => 'PAY-1', 'tenant_id' => 't1', 'payload' => $this->payload('PAY-1')]);

        $this->send($this->payload('PAY-1'))->assertOk();

        Event::assertNotDispatched(BrivaPaymentPaid::class);
        $this->assertSame(1, BriPaymentNotification::count());
    }

    public function test_pre_upgrade_row_with_same_request_id_on_another_va_does_not_drop_the_payment(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();
        $other = array_merge($this->payload('PAY-1'), ['customerNo' => '0000000000002', 'virtualAccountNo' => '   777770000000000002']);
        BriPaymentNotification::create(['channel' => 'briva', 'reference' => 'PAY-1', 'tenant_id' => 't1', 'payload' => $other]);

        $this->send($this->payload('PAY-1'))->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(BrivaPaymentPaid::class, 1);
        $this->assertSame(2, BriPaymentNotification::count());
    }

    public function test_va_lookup_uses_indexed_equality_not_replace(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();
        $this->assertSame('777770000000000001', $bill->fresh()->bri_va_number_clean);

        DB::connection()->enableQueryLog();
        $this->send($this->payload())->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertStringNotContainsStringIgnoringCase('replace(', $sql);
        $this->assertStringContainsString('"bri_va_number_clean" = ?', $sql);
        $this->assertSame('PAID', $bill->fresh()->status);
    }

    public function test_signature_over_raw_body_bytes_is_accepted(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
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
        Event::fake([BrivaPaymentPaid::class]);
        $this->bill();
        $body = $this->payload();
        unset($body['additionalInfo']);

        $this->send($body)->assertStatus(400)->assertJson(['responseCode' => '4003401']);
        Event::assertNotDispatched(BrivaPaymentPaid::class);
    }

    public function test_billed_total_amount_is_not_accepted_as_paid_amount(): void
    {
        Event::fake([BrivaPaymentPaid::class]);
        $bill = $this->bill();
        $body = $this->payload();
        unset($body['additionalInfo']);
        $body['totalAmount'] = ['value' => '50000.00', 'currency' => 'IDR'];
        $body['paidAmount'] = ['value' => '50000.00', 'currency' => 'IDR'];

        $this->send($body)->assertStatus(400);
        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(BrivaPaymentPaid::class);
    }
}
