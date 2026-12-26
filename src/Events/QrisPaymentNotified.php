<?php

namespace ESolution\BriPayments\Events;

/**
 * Every verified QRIS notification (any status; for '00' only the first time, after QrisPaymentPaid), on
 * single-tenant ($tenant null) and tenant routes. Replaces QrisPaymentTenantNotified (3.x).
 * Mark invoices paid on QrisPaymentPaid / PaymentReceived, not here.
 */
class QrisPaymentNotified
{
    public function __construct(
        public array $payload,
        public array $headers,
        public ?string $tenant = null,
    ){}

    /** True only for a settled payment (`latestTransactionStatus` '00'); listen to QrisPaymentPaid instead. */
    public function isPaid(): bool
    {
        return ($this->payload['latestTransactionStatus'] ?? null) === '00';
    }
}
