<?php

namespace ESolution\BriPayments\Events;

class QrisPaymentNotified
{
    public function __construct(
        public array $payload,
        public array $headers,
        public bool $validSignature
    ){}

    /** True only for a settled payment (`latestTransactionStatus` '00'); listen to QrisPaymentPaid instead. */
    public function isPaid(): bool
    {
        return ($this->payload['latestTransactionStatus'] ?? null) === '00';
    }
}
