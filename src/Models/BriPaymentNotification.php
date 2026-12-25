<?php

namespace ESolution\BriPayments\Models;

class BriPaymentNotification extends BriBaseModel
{
    protected $table = 'bri_payment_notifications';

    protected $fillable = ['channel', 'reference', 'tenant_id', 'payload'];

    protected $casts = ['payload' => 'array'];
}
