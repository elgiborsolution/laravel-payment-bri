<?php
return [
    // DB connection for package tables; null = default connection (e.g. set to your central connection under tenancy).
    'connection' => env('BRI_DB_CONNECTION'),

    // Required, no default. Production: https://partner.api.bri.co.id
    // Sandbox: https://sandbox.partner.api.bri.co.id
    // API calls throw BriConfigException when this is empty.
    'base_url' => env('BRI_BASE_URL'),

    // Max clock skew (seconds) accepted on inbound X-TIMESTAMP (token requests and notifications).
    'signature_tolerance' => (int) env('BRI_SIGNATURE_TOLERANCE', 300),

    // Reject paid notifications that do not match a stored VA/QR log (amount is checked against it).
    // Set false only if you create bills outside this package; events then fire without an amount check.
    'require_stored_bill' => (bool) env('BRI_REQUIRE_STORED_BILL', true),

    // Sandbox helper that returns symmetric signatures. Never enable in production.
    'signature_helper' => [
        'enabled' => (bool) env('BRI_SIGNATURE_HELPER', false),
        'middleware' => ['api', 'auth.b2b'],
    ],

    'common' => [
        'client_id'     => env('BRI_CLIENT_ID'),
        'client_secret' => env('BRI_CLIENT_SECRET'),
    ],
    'qris' => [
        'partner_id'  => env('BRI_SNAP_PARTNER_ID'),
        'channel_id'  => env('BRI_SNAP_CHANNEL_ID', '95221'),
        'merchant_id' => env('BRI_SNAP_MERCHANT_ID'),
        'terminal_id' => env('BRI_SNAP_TERMINAL_ID'),
        'private_key_path' => env('BRI_SNAP_PRIVATE_KEY_PATH'),
        'public_key_path'  => env('BRI_SNAP_PUBLIC_KEY_PATH'),
        'timeout'     => env('BRI_SNAP_TIMEOUT', 30),
        'notify' => ['enabled' => true, 'uri' => 'bri/qris/notify', 'middleware' => ['api', 'auth.b2b']],
        'notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify', 'middleware' => ['api', 'auth.b2b']],
    ],
    'briva' => [
        'institution_code' => env('BRI_BRIVA_INSTITUTION_CODE'),
        'briva_no'         => env('BRI_BRIVA_NUMBER'),
        'public_key_path'  => env('BRI_BRIVA_SNAP_PUBLIC_KEY_PATH'),
        'timeout'          => env('BRI_BRIVA_TIMEOUT', 30),
        'notify_auth' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/access-token/b2b', 'middleware' => ['api']],
        'notify_tenant_auth' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/access-token/b2b', 'middleware' => ['api']],
        'notify' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/transfer-va/notify-payment-intrabank', 'middleware' => ['api', 'auth.b2b']],
        'notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank', 'middleware' => ['api', 'auth.b2b']],
    ],
];
