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

    // Provider callback routes (all PackageRoutes::webhooks(): BRI's SNAP formats, never the response envelope).
    // `auth.b2b` (B2B bearer token) is always appended in code to the notify and signature-helper routes.
    'routes' => [
        'enabled' => true,                 // false: no routes at all
        'prefix' => '',                    // prepended to every endpoint uri below
        'webhook_middleware' => ['api'],
        'endpoints' => [
            'briva_token' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/access-token/b2b'],
            'briva_token_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/access-token/b2b'],
            'briva_notify' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/transfer-va/notify-payment-intrabank'],
            'briva_notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank'],
            'qris_notify' => ['enabled' => true, 'uri' => 'bri/qris/notify'],
            'qris_notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify'],
            // Sandbox helper that returns symmetric signatures. Never enable in production.
            'signature_helper' => [
                'enabled' => (bool) env('BRI_SIGNATURE_HELPER', false),
                'uri' => 'bri/get-signature',
                'tenant_uri' => 'bri/{tenant}/get-signature',
            ],
        ],
    ],

    // Removed env vars still set in the environment (names only; checked by LegacyConfig at boot).
    'removed_env' => \ElgiborSolution\Support\Config\LegacyConfig::env(['BRI_SNAP_PRIVATE_KEY_PATH']),

    'common' => [
        'client_id'     => env('BRI_CLIENT_ID'),
        'client_secret' => env('BRI_CLIENT_SECRET'),
    ],
    'qris' => [
        'partner_id'  => env('BRI_SNAP_PARTNER_ID'),
        'channel_id'  => env('BRI_SNAP_CHANNEL_ID', '95221'),
        'merchant_id' => env('BRI_SNAP_MERCHANT_ID'),
        'terminal_id' => env('BRI_SNAP_TERMINAL_ID'),
        'public_key_path'  => env('BRI_SNAP_PUBLIC_KEY_PATH'),
        'timeout'     => env('BRI_SNAP_TIMEOUT', 30),
    ],
    'briva' => [
        'institution_code' => env('BRI_BRIVA_INSTITUTION_CODE'),
        'briva_no'         => env('BRI_BRIVA_NUMBER'),
        'public_key_path'  => env('BRI_BRIVA_SNAP_PUBLIC_KEY_PATH'),
        'timeout'          => env('BRI_BRIVA_TIMEOUT', 30),
    ],
];
