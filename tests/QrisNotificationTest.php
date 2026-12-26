<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Events\QrisPaymentNotified;
use ESolution\BriPayments\Events\QrisPaymentPaid;
use ESolution\BriPayments\Events\QrisPaymentTenantNotified;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class QrisNotificationTest extends TestCase
{
    private const PATH = '/bri/qris/notify';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // Signature check must hold on its own, independent of the B2B token middleware.
        $app['config']->set('bri.qris.notify.middleware', ['api']);
        $app['config']->set('bri.qris.notify_tenant.middleware', ['api']);
    }

    private function payload(string $ref = 'BRI-REF-1', string $amount = '10000.00'): array
    {
        return [
            'originalReferenceNo' => $ref,
            'originalPartnerReferenceNo' => 'INV-1',
            'latestTransactionStatus' => '00',
            'amount' => ['value' => $amount, 'currency' => 'IDR'],
            'additionalInfo' => ['note' => 'x'],
        ];
    }

    private function bill(?string $tenant = null): BriQrisPaymentLog
    {
        return BriQrisPaymentLog::create([
            'tenant_id' => $tenant, 'reff_id' => 'INV-1', 'amount' => '10000.00', 'status' => 'WAITING_PAYMENT',
        ]);
    }

    public function test_valid_notification_marks_bill_paid_and_fires_event_once(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $bill = $this->bill();
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))
            ->assertOk()->assertJson(['responseCode' => '2005200']);

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(QrisPaymentNotified::class, 1);
    }

    public function test_forged_signature_is_rejected_without_event(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $bill = $this->bill();
        $body = $this->payload();
        $headers = $this->snapHeaders(self::PATH, $body, 'tok', 'wrong-secret');

        $this->postJson(self::PATH, $body, $headers)->assertUnauthorized();

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(QrisPaymentNotified::class);
    }

    public function test_tampered_body_is_rejected(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $this->bill();
        $headers = $this->snapHeaders(self::PATH, $this->payload(), 'tok', self::SECRET);

        $this->postJson(self::PATH, $this->payload('BRI-REF-1', '1.00'), $headers)->assertUnauthorized();

        Event::assertNotDispatched(QrisPaymentNotified::class);
    }

    public function test_stale_timestamp_is_rejected_without_event(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $this->bill();
        $body = $this->payload();
        $stale = now()->subMinutes(10)->format('Y-m-d\TH:i:sP');

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET, $stale))
            ->assertUnauthorized();

        Event::assertNotDispatched(QrisPaymentNotified::class);
    }

    public function test_replayed_notification_is_a_no_op(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $this->bill();
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();
        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();

        Event::assertDispatchedTimes(QrisPaymentNotified::class, 1);
        $this->assertSame(1, DB::table('bri_payment_notifications')->count());
    }

    public function test_amount_mismatch_is_rejected_and_can_be_retried(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $bill = $this->bill();
        $body = $this->payload('BRI-REF-1', '9999.99');

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))
            ->assertNotFound()->assertJson(['responseCode' => '4045213']);

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        $this->assertSame(0, DB::table('bri_payment_notifications')->count());
        Event::assertNotDispatched(QrisPaymentNotified::class);
    }

    public function test_unknown_bill_is_rejected(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))
            ->assertNotFound()->assertJson(['responseCode' => '4045212']);

        Event::assertNotDispatched(QrisPaymentNotified::class);
    }

    public function test_tenant_route_uses_tenant_secret(): void
    {
        Event::fake([QrisPaymentTenantNotified::class]);
        $this->issueToken('t1'); // creates bri_clients row for tenant t1 with secret SECRET.'t1'
        $bill = $this->bill('t1');
        $body = $this->payload();
        $path = '/bri/t1/snap/v1.1/qr/qr-mpm-notify';

        $this->postJson($path, $body, $this->snapHeaders($path, $body, 'tok', self::SECRET))->assertUnauthorized();
        $this->postJson($path, $body, $this->snapHeaders('/snap/v1.1/qr/qr-mpm-notify', $body, 'tok', self::SECRET . 't1'))
            ->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(QrisPaymentTenantNotified::class, 1);
    }

    public function test_numeric_json_amount_is_accepted(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $bill = $this->bill();
        // JSON number 10000.00 (decodes to float), sent as raw bytes.
        $raw = str_replace('"10000.00"', '10000.00', json_encode($this->payload()));
        $timestamp = now()->format('Y-m-d\TH:i:sP');
        $signature = base64_encode(hash_hmac('sha512', 'POST:' . self::PATH . ':tok:' . hash('sha256', $raw) . ':' . $timestamp, self::SECRET, true));

        $this->call('POST', self::PATH, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer tok',
            'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $raw)->assertOk();

        $this->assertSame('PAID', $bill->fresh()->status);
        Event::assertDispatchedTimes(QrisPaymentNotified::class, 1);
    }

    public function test_missing_transaction_status_is_not_treated_as_paid(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $bill = $this->bill();
        $body = $this->payload();
        unset($body['latestTransactionStatus']);

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        $this->assertSame(0, DB::table('bri_payment_notifications')->count());
    }

    public function test_single_tenant_route_ignores_tenant_bills(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        $bill = $this->bill('t9');
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertNotFound();

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertNotDispatched(QrisPaymentNotified::class);
    }

    public function test_non_success_status_fires_notified_with_is_paid_false_and_no_paid_event(): void
    {
        Event::fake([QrisPaymentNotified::class, QrisPaymentPaid::class]);
        $bill = $this->bill();
        $body = ['latestTransactionStatus' => '06'] + $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();
        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        Event::assertDispatchedTimes(QrisPaymentNotified::class, 2);
        Event::assertDispatched(QrisPaymentNotified::class, fn ($e) => $e->isPaid() === false);
        Event::assertNotDispatched(QrisPaymentPaid::class);
    }

    public function test_success_fires_paid_event_once_and_notified_is_paid(): void
    {
        Event::fake([QrisPaymentNotified::class, QrisPaymentPaid::class]);
        $this->bill();
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();
        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();

        Event::assertDispatchedTimes(QrisPaymentPaid::class, 1);
        Event::assertDispatched(QrisPaymentPaid::class, fn ($e) => $e->tenant === null && $e->billVerified === true && $e->payload['originalReferenceNo'] === 'BRI-REF-1');
        Event::assertDispatched(QrisPaymentNotified::class, fn ($e) => $e->isPaid() === true);
    }

    public function test_tenant_success_fires_paid_event_with_tenant(): void
    {
        Event::fake([QrisPaymentTenantNotified::class, QrisPaymentPaid::class]);
        $this->issueToken('t1');
        $this->bill('t1');
        $body = $this->payload();
        $path = '/bri/t1/snap/v1.1/qr/qr-mpm-notify';

        $this->postJson($path, $body, $this->snapHeaders('/snap/v1.1/qr/qr-mpm-notify', $body, 'tok', self::SECRET . 't1'))->assertOk();

        Event::assertDispatchedTimes(QrisPaymentPaid::class, 1);
        Event::assertDispatched(QrisPaymentPaid::class, fn ($e) => $e->tenant === 't1');
        Event::assertDispatched(QrisPaymentTenantNotified::class, fn ($e) => $e->isPaid() === true);
    }

    public function test_paid_event_fires_even_if_a_legacy_notified_listener_throws(): void
    {
        $paid = 0;
        Event::listen(QrisPaymentNotified::class, fn () => throw new \RuntimeException('legacy listener failed'));
        Event::listen(QrisPaymentPaid::class, function () use (&$paid) { $paid++; });
        $this->bill();
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertServerError();

        $this->assertSame(1, $paid);
    }

    public function test_paid_event_without_stored_bill_is_not_bill_verified(): void
    {
        config(['bri.require_stored_bill' => false]);
        Event::fake([QrisPaymentNotified::class, QrisPaymentPaid::class]);
        $body = $this->payload();

        $this->postJson(self::PATH, $body, $this->snapHeaders(self::PATH, $body, 'tok', self::SECRET))->assertOk();

        Event::assertDispatchedTimes(QrisPaymentPaid::class, 1);
        Event::assertDispatched(QrisPaymentPaid::class, fn ($e) => $e->billVerified === false);
    }
}
