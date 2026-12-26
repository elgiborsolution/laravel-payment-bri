<?php

namespace ESolution\BriPayments\Events;

use DateTimeImmutable;
use ElgiborSolution\Support\Payments\PaymentReceived;
use ESolution\BriPayments\Events\Concerns\SnapshotsPayment;
use ESolution\BriPayments\Support\SnapNotification;

/**
 * A verified, first-time BRIVA payment, fired once after the idempotency row committed, on single-tenant
 * ($tenant null) and tenant routes. Replaces BrivaPaymentNotified / BrivaPaymentTenantNotified (3.x).
 * $billVerified: true = a stored VA bill matched the amount and is now PAID; false = no stored bill
 * (only with require_stored_bill=false), so no amount check was done.
 * Never fired again for the same payment: if a sync listener throws, the event is lost; use queued listeners.
 */
class BrivaPaymentPaid implements PaymentReceived
{
    use SnapshotsPayment;

    public readonly string $channel;

    public readonly string $amount;

    public readonly string $currency;

    public readonly DateTimeImmutable $paidAt;

    /**
     * @param  string  $reference  idempotency reference "{virtualAccountNo without spaces}:{paymentRequestId or X-EXTERNAL-ID}"
     */
    /** @var array<string, mixed> verified notification body without additionalInfo.passApp */
    public readonly array $payload;

    public function __construct(
        array $payload,
        public readonly array $headers,
        public readonly string $reference,
        public readonly ?string $tenant = null,
        public readonly bool $billVerified = true,
    ) {
        $this->payload = SnapNotification::withoutSecrets($payload);
        $this->channel = 'va';
        // BRI notify-payment-intrabank: the paid amount is additionalInfo.paymentAmount; the payload has no currency.
        $this->amount = self::normalizeAmount($payload['additionalInfo']['paymentAmount'] ?? null);
        $this->currency = 'IDR';
        $this->paidAt = self::time($payload['trxDateTime'] ?? null);
    }
}
