<?php

namespace ESolution\BriPayments\Tests;

use ElgiborSolution\Support\Payments\PaymentReceived;
use ESolution\BriPayments\Events\BrivaPaymentPaid;
use ESolution\BriPayments\Events\QrisPaymentNotified;
use ESolution\BriPayments\Events\QrisPaymentPaid;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Testing\BriCallback;
use ESolution\BriPayments\Testing\BriFake;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/** BRIVA and QRIS paid events implement laravel-support's PaymentReceived with plain, normalized values. */
class PaymentReceivedTest extends TestCase
{
    /** @var list<PaymentReceived> */
    private array $received = [];

    protected function setUp(): void
    {
        parent::setUp();
        BriFake::fake();
        Event::listen(PaymentReceived::class, function (PaymentReceived $payment) {
            $this->received[] = $payment;
        });
    }

    public function test_briva_payment_fires_payment_received_once(): void
    {
        BriFake::client('t1');
        $bill = BriVaPaymentLog::create(['tenant_id' => 't1', 'customer_no' => '0000000000001', 'bri_va_number' => '   777770000000000001', 'amount' => '50000', 'status' => 'WAITING_PAYMENT']);
        $paid = BriCallback::brivaPaid($bill, ['paymentRequestId' => 'PAY-1', 'trxDateTime' => '2026-12-25T10:00:00+07:00']);

        $paid->send($this)->assertOk();
        $paid->send($this)->assertOk(); // BRI retry

        $this->assertCount(1, $this->received);
        $event = $this->received[0];
        $this->assertInstanceOf(BrivaPaymentPaid::class, $event);
        $this->assertSame('bri', $event->provider());
        $this->assertSame('va', $event->channel());
        $this->assertSame('777770000000000001:PAY-1', $event->reference());
        $this->assertSame('50000.00', $event->amount());
        $this->assertSame('IDR', $event->currency());
        $this->assertTrue($event->verified());
        $this->assertSame('t1', $event->tenant());
        $this->assertSame('2026-12-25T10:00:00+07:00', $event->paidAt()->format('Y-m-d\TH:i:sP'));
        $this->assertSame('PAY-1', $event->raw()['paymentRequestId']);
        $this->assertSame('bri:va:t1:777770000000000001%3APAY-1', $event->idempotencyKey());
        $this->assertSame($event->idempotencyKey(), unserialize(serialize($event))->idempotencyKey());
    }

    public function test_briva_single_tenant_route_and_unbilled_payment(): void
    {
        config(['bri.require_stored_bill' => false]);
        BriFake::client();
        $bill = new BriVaPaymentLog(['customer_no' => '0000000000009', 'bri_va_number' => '   777770000000000009', 'amount' => '10.00']);

        BriCallback::brivaPaid($bill, ['paymentRequestId' => 'PAY-9', 'trxDateTime' => 'not a date'])->send($this)->assertOk();

        $event = $this->received[0];
        $this->assertNull($event->tenant());
        $this->assertFalse($event->verified());
        $this->assertSame('bri:va::777770000000000009%3APAY-9', $event->idempotencyKey());
        $this->assertEqualsWithDelta(time(), $event->paidAt()->getTimestamp(), 5); // unparseable time -> settle time
    }

    public function test_qris_payment_uses_original_reference_no_and_normalized_tenant(): void
    {
        Event::fake([QrisPaymentNotified::class]);
        BriFake::client('t1');
        $bill = BriQrisPaymentLog::create(['tenant_id' => 't1', 'reff_id' => 'INV-1', 'amount' => '10000', 'status' => 'WAITING_PAYMENT']);

        $paid = BriCallback::qrisPaid($bill, ['originalReferenceNo' => 'REF-1', 'amount' => ['value' => '10000.0']]);
        $paid->send($this)->assertOk();
        $paid->send($this)->assertOk();

        $this->assertCount(1, $this->received);
        $event = $this->received[0];
        $this->assertInstanceOf(QrisPaymentPaid::class, $event);
        $this->assertSame('qris', $event->channel());
        $this->assertSame('REF-1', $event->reference());
        $this->assertSame('10000.00', $event->amount());
        $this->assertSame('t1', $event->tenant());
        $this->assertTrue($event->verified());
        $this->assertSame('bri:qris:t1:REF-1', $event->idempotencyKey());
        Event::assertDispatched(QrisPaymentNotified::class, fn ($e) => $e->tenant === 't1');
    }

    public function test_placeholder_tenants_become_null(): void
    {
        foreach (['', 'default', null] as $tenant) {
            $event = new QrisPaymentPaid(['originalReferenceNo' => 'R', 'amount' => ['value' => '1', 'currency' => 'IDR']], [], $tenant);
            $this->assertNull($event->tenant());
            $this->assertSame('bri:qris::R', $event->idempotencyKey());
        }
    }

    public function test_amount_with_more_than_two_decimals_is_rejected_before_settling(): void
    {
        BriFake::client();
        Log::spy();
        $bill = BriQrisPaymentLog::create(['reff_id' => 'INV-2', 'amount' => '10000.00', 'status' => 'WAITING_PAYMENT']);

        BriCallback::qrisPaid($bill, ['amount' => ['value' => '10000.001']])->send($this)
            ->assertStatus(400)->assertJson(['responseCode' => '4005201']);

        $this->assertSame('WAITING_PAYMENT', $bill->fresh()->status);
        $this->assertCount(0, $this->received);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => str_contains($message, 'more than 2 decimals') && $context['amount'] === '10000.001')->once();
    }

    public function test_events_never_carry_pass_app_not_even_serialized_for_queued_listeners(): void
    {
        BriFake::client('t1');
        $notified = [];
        Event::listen(QrisPaymentNotified::class, function (QrisPaymentNotified $e) use (&$notified) {
            $notified[] = $e;
        });
        $va = BriVaPaymentLog::create(['tenant_id' => 't1', 'customer_no' => '0000000000001', 'bri_va_number' => '   777770000000000001', 'amount' => '50000', 'status' => 'WAITING_PAYMENT']);
        $qris = BriQrisPaymentLog::create(['reff_id' => 'INV-P', 'amount' => '10000.00', 'status' => 'WAITING_PAYMENT']);

        BriCallback::brivaPaid($va, ['paymentRequestId' => 'PAY-1', 'additionalInfo' => ['paymentAmount' => '50000.00', 'passApp' => 'SECRET-PASS']])->send($this)->assertOk();
        BriCallback::qrisPaid($qris, ['additionalInfo' => ['passApp' => 'SECRET-PASS']])->send($this)->assertOk();

        $this->assertCount(2, $this->received);
        $this->assertCount(1, $notified);
        $this->assertSame('50000.00', $this->received[0]->raw()['additionalInfo']['paymentAmount']);
        foreach ([...$this->received, ...$notified] as $event) {
            $serialized = serialize($event); // what a ShouldQueue listener stores in the jobs table / Redis
            $this->assertStringNotContainsString('passApp', $serialized, $event::class);
            $this->assertStringNotContainsString('SECRET-PASS', $serialized, $event::class);
            $this->assertStringNotContainsString('passApp', json_encode($event->payload), $event::class);
        }
    }

    public function test_removed_events_are_gone(): void
    {
        foreach (['BrivaPaymentNotified', 'BrivaPaymentTenantNotified', 'QrisPaymentTenantNotified'] as $class) {
            $this->assertFalse(class_exists("ESolution\\BriPayments\\Events\\{$class}"), $class);
        }
    }
}
