<?php

namespace ESolution\BriPayments\Tests;

use ESolution\BriPayments\Briva\BrivaSnapClient;
use ESolution\BriPayments\Models\BriPaymentNotification;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Qris\QrisMultiTenantClient;
use ESolution\BriPayments\Testing\BriCallback;
use ESolution\BriPayments\Testing\BriFake;
use Illuminate\Support\Facades\DB;

/** additionalInfo.passApp is never written to the database; bri:scrub-secrets removes it from older rows. */
class SecretsAtRestTest extends TestCase
{
    private const PASS = 'SECRET-PASS';

    /** Every stored payload column of every package table, raw. */
    private function storedPayloads(): string
    {
        return json_encode([
            DB::table('bri_payment_notifications')->pluck('payload'),
            DB::table('bri_va_payment_logs')->get(['request_payload', 'response_payload', 'callback_payload']),
            DB::table('bri_qris_payment_logs')->get(['request_payload', 'response_payload', 'callback_payload']),
        ]);
    }

    public function test_notifications_and_api_responses_are_stored_without_pass_app(): void
    {
        BriFake::fake([
            'va.create' => ['additionalInfo' => ['passApp' => self::PASS]],
            'qris.generate' => ['additionalInfo' => ['passApp' => self::PASS]],
        ]);
        BriFake::client('t1');

        (new BrivaSnapClient('t1'))->createVa(['virtualAccountName' => 'Budi', 'trxId' => 'INV-1'], '50000.00');
        (new QrisMultiTenantClient('t1'))->generateQr('INV-Q', '10000.00');
        $va = BriVaPaymentLog::where('reff_id', 'INV-1')->firstOrFail();
        $qris = BriQrisPaymentLog::where('reff_id', 'INV-Q')->firstOrFail();

        BriCallback::brivaPaid($va, ['paymentRequestId' => 'PAY-1', 'additionalInfo' => ['paymentAmount' => '50000.00', 'passApp' => self::PASS]])->send($this)->assertOk();
        BriCallback::qrisPaid($qris, ['additionalInfo' => ['passApp' => self::PASS]])->tenant('t1')->send($this)->assertOk();

        $this->assertSame(2, BriPaymentNotification::count());
        $this->assertSame('PAID', $va->fresh()->status);
        $this->assertSame('50000.00', $va->fresh()->callback_payload['additionalInfo']['paymentAmount']);
        $stored = $this->storedPayloads();
        $this->assertStringNotContainsString('passApp', $stored);
        $this->assertStringNotContainsString(self::PASS, $stored);
    }

    public function test_scrub_command_cleans_old_rows_keeps_shapes_and_is_idempotent(): void
    {
        $body = ['virtualAccountNo' => '   7777701', 'additionalInfo' => ['paymentAmount' => '10.00', 'passApp' => self::PASS]];
        $now = now();
        DB::table('bri_payment_notifications')->insert(['channel' => 'briva', 'reference' => 'R1', 'tenant_id' => '', 'payload' => json_encode($body), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('bri_payment_notifications')->insert(['channel' => 'briva', 'reference' => 'R2', 'tenant_id' => '', 'payload' => json_encode(['additionalInfo' => ['paymentAmount' => '5.00']]), 'created_at' => $now, 'updated_at' => $now]);
        DB::table('bri_va_payment_logs')->insert([
            'tenant_id' => '', 'customer_no' => '01', 'bri_va_number' => '   7777701', 'amount' => '10.00', 'status' => 'PAID',
            'request_payload' => json_encode(json_encode($body)), // 4.0 stored request_payload as a JSON-encoded string
            'response_payload' => json_encode($body),
            'callback_payload' => json_encode($body),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->artisan('bri:scrub-secrets', ['--dry-run' => true])
            ->expectsOutputToContain('bri_payment_notifications: 1 row(s) would be scrubbed')
            ->expectsOutputToContain('bri_va_payment_logs: 1 row(s) would be scrubbed')
            ->assertSuccessful();
        $this->assertStringContainsString(self::PASS, $this->storedPayloads());

        $this->artisan('bri:scrub-secrets', ['--chunk' => 1])
            ->expectsOutputToContain('bri_payment_notifications: 1 row(s) scrubbed')
            ->expectsOutputToContain('bri_va_payment_logs: 1 row(s) scrubbed')
            ->assertSuccessful();

        $this->assertStringNotContainsString('passApp', $this->storedPayloads());
        $log = BriVaPaymentLog::firstOrFail();
        $this->assertIsString($log->request_payload); // shape kept
        $this->assertSame('10.00', json_decode($log->request_payload, true)['additionalInfo']['paymentAmount']);
        $this->assertSame('   7777701', $log->callback_payload['virtualAccountNo']);
        $this->assertSame('5.00', BriPaymentNotification::where('reference', 'R2')->value('payload')['additionalInfo']['paymentAmount']);

        $this->artisan('bri:scrub-secrets')
            ->expectsOutputToContain('bri_payment_notifications: 0 row(s) scrubbed')
            ->expectsOutputToContain('bri_va_payment_logs: 0 row(s) scrubbed')
            ->assertSuccessful();
    }
}
