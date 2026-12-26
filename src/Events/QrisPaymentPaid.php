<?php

namespace ESolution\BriPayments\Events;

/**
 * A verified, first-time QRIS payment (latestTransactionStatus '00'), fired once, after the idempotency row
 * committed, on single-tenant ($tenant null) and tenant routes, before QrisPaymentNotified/TenantNotified.
 * $billVerified: true = a stored bill was found, its amount matched and it is now PAID; false = no stored bill
 * (only possible with require_stored_bill=false), so no amount check was done.
 * It is never fired again for the same payment: if a sync listener throws, the event is lost; use queued listeners.
 */
class QrisPaymentPaid
{
    public function __construct(
        public array $payload,
        public array $headers,
        public ?string $tenant = null,
        public bool $billVerified = true,
    ){}
}
