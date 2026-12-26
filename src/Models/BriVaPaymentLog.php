<?php

namespace ESolution\BriPayments\Models;

class BriVaPaymentLog extends BriBaseModel
{
    protected $table = 'bri_va_payment_logs';

    protected $fillable = [
        'client_id',
        'tenant_id',
        'reff_id',
        'customer_no',
        'customer_name',
        'bri_va_number',
        'amount',
        'status',
        'external_id',
        'expired_at',
        'request_payload',
        'response_payload',
        'callback_payload',
        'paid_at',
    ];

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
        'callback_payload' => 'array',
        'expired_at' => 'datetime',
        'paid_at' => 'datetime',
        'amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // Keep the indexed lookup column in sync; bri_va_number itself stays padded as sent to BRI.
        static::saving(function (self $log) {
            $log->bri_va_number_clean = $log->bri_va_number === null ? null : str_replace(' ', '', $log->bri_va_number);
        });
    }
}
