<?php

namespace ESolution\BriPayments\Events;

use DateTimeImmutable;
use ElgiborSolution\Support\Payments\PaymentReceived;
use ESolution\BriPayments\Events\Concerns\SnapshotsPayment;
use ESolution\BriPayments\Support\SnapNotification;

/**
 * A verified, first-time QRIS payment (latestTransactionStatus '00'), fired once, after the idempotency row
 * committed, on single-tenant ($tenant null) and tenant routes, before QrisPaymentNotified.
 * $billVerified: true = a stored bill was found, its amount matched and it is now PAID; false = no stored bill
 * (only possible with require_stored_bill=false), so no amount check was done.
 * It is never fired again for the same payment: if a sync listener throws, the event is lost; use queued listeners.
 */
class QrisPaymentPaid implements PaymentReceived
{
    use SnapshotsPayment;

    public readonly string $channel;

    /** originalReferenceNo, the notification's idempotency reference. */
    public readonly string $reference;

    public readonly string $amount;

    public readonly string $currency;

    public readonly DateTimeImmutable $paidAt;

    /** @var array<string, mixed> verified notification body without additionalInfo.passApp */
    public readonly array $payload;

    public function __construct(
        array $payload,
        public readonly array $headers,
        public readonly ?string $tenant = null,
        public readonly bool $billVerified = true,
    ) {
        $this->payload = SnapNotification::withoutSecrets($payload);
        $this->channel = 'qris';
        $this->reference = (string) ($payload['originalReferenceNo'] ?? '');
        $this->amount = self::normalizeAmount($payload['amount']['value'] ?? null);
        $this->currency = (string) ($payload['amount']['currency'] ?? 'IDR');
        $this->paidAt = self::time($payload['transactionDate'] ?? $payload['additionalInfo']['transactionDate'] ?? null);
    }
}
