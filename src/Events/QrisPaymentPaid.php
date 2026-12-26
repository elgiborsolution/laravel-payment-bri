<?php

namespace ESolution\BriPayments\Events;

/**
 * A verified, first-time, amount-matching QRIS payment (latestTransactionStatus '00', bill marked PAID).
 * Fired once per payment, after commit, on both single-tenant ($tenant null) and tenant routes.
 */
class QrisPaymentPaid
{
    public function __construct(
        public array $payload,
        public array $headers,
        public ?string $tenant = null,
    ){}
}
