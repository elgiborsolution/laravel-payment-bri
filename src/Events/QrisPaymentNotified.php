<?php

namespace ESolution\BriPayments\Events;

use ESolution\BriPayments\Support\SnapNotification;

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
    ) {
        $this->payload = SnapNotification::withoutSecrets($payload); // queued listeners persist the event
    }

    /** True only for a settled payment (`latestTransactionStatus` '00'); listen to QrisPaymentPaid instead. */
    public function isPaid(): bool
    {
        return ($this->payload['latestTransactionStatus'] ?? null) === '00';
    }
}
