
# Laravel BRI Payments (QRIS MPM Dynamic + BRIVA Virtual Account)

**Namespace:** `ESolution\BriPayments`  
**License:** Apache-2.0

This package provides a pragmatic Laravel integration for **Bank BRI** payments:

- **QRIS MPM Dynamic (SNAP)**: B2B access token (RSA-SHA256), generate QR, inquiry, and a ready-to-wire webhook controller.
- **BRIVA (Virtual Account, Non‑SNAP)**: OAuth token, create/get/update/delete VA, get payment status, reports, and a push-notification verifier.

It is designed to be production-friendly, with clear signatures, headers, and timestamps handled for you.

> ⚠️ Always verify the latest BRI docs for any contract changes. This package follows BRI’s official docs for the endpoints and headers.

---

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Environment Variables](#environment-variables)
- [QRIS (SNAP) Usage](#qris-snap-usage)
- [BRIVA (VA, Non-SNAP) Usage](#briva-va-non-snap-usage)
- [Webhooks](#webhooks)
  - [QRIS Notification](#qris-notification)
  - [BRIVA Push Notification](#briva-push-notification)
- [Examples](#examples)
- [Testing](#testing)
- [Testing Tips (Postman/cURL)](#testing-tips-postmancurl)
- [Production Notes & Security](#production-notes--security)
- [Versioning](#versioning)
- [Support & Hiring](#support--hiring)
- [Donations](#donations)
  - [Easiest Ways to Receive Donations](#easiest-ways-to-receive-donations)
- [License](#license)

---

## Requirements

- PHP **8.2+**
- Laravel **12.x or 13.x**
- `ext-openssl`, `ext-bcmath`
- Network access to BRI sandbox/production endpoints

---

## Installation

```bash
composer require elgibor-solution/laravel-payment-bri

php artisan vendor:publish --tag=bri-config
php artisan vendor:publish --tag=bri-migrations
php artisan migrate
```

This publishes `config/bri.php` and the migrations. Migrations are **publish-only** (not auto-loaded), so always run
`vendor:publish --tag=bri-migrations` then `migrate`, also after upgrading to a version that adds a migration.

> The old tags `bri-payments-config` / `bri-payments-migrations` still work but are **deprecated** and will be removed
> in the next major. Use `bri-config` / `bri-migrations`.

See [AGENTS.md](AGENTS.md) for a compact reference (API, routes, events, invariants).

---

## Configuration

`config/bri.php`

```php
return [
    'base_url' => env('BRI_BASE_URL'), // required: https://partner.api.bri.co.id (prod) or https://sandbox.partner.api.bri.co.id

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
        'public_key_path'  => env('BRI_SNAP_PUBLIC_KEY_PATH'), // optional: verify incoming signatures
        'timeout'     => env('BRI_SNAP_TIMEOUT', 30),

        'notify' => [
            'enabled'    => true,
            'uri'        => 'bri/qris/notify',
            'middleware' => ['api'],
        ],
    ],

    'briva' => [
        'institution_code' => env('BRI_BRIVA_INSTITUTION_CODE'),
        'briva_no'         => env('BRI_BRIVA_NUMBER'),
        'timeout'          => env('BRI_BRIVA_TIMEOUT', 30),

        'notify' => [
            'enabled'    => true,
            'uri'        => 'bri/briva/notify',
            'middleware' => ['api'],
        ],
    ],
];
```

---

## Environment Variables

```env
# Common (required, no default): https://partner.api.bri.co.id (production) or https://sandbox.partner.api.bri.co.id
BRI_BASE_URL=https://sandbox.partner.api.bri.co.id
BRI_CLIENT_ID=your_client_id
BRI_CLIENT_SECRET=your_client_secret

# SNAP (QRIS)
BRI_SNAP_PARTNER_ID=your_partner_id
BRI_SNAP_CHANNEL_ID=95221
BRI_SNAP_MERCHANT_ID=00007100010926
BRI_SNAP_TERMINAL_ID=213141251124
BRI_SNAP_PRIVATE_KEY_PATH=storage/keys/bri-snap-private.pem
BRI_SNAP_PUBLIC_KEY_PATH=storage/keys/bri-snap-public.pem
BRI_SNAP_TIMEOUT=30

# BRIVA (Non-SNAP)
BRI_BRIVA_INSTITUTION_CODE=J104408
BRI_BRIVA_NUMBER=77777
BRI_BRIVA_TIMEOUT=30
```

> Keep keys outside your repository; do not commit secrets. Consider using a secret manager or encrypted storage.

---

## QRIS (SNAP) Usage

**Namespaces**  
`ESolution\BriPayments\Qris\QrisClient`  
`ESolution\BriPayments\Support\SnapSignature` (internal)

### 1) Get Token (B2B, RSA-SHA256)
```php
use ESolution\BriPayments\Qris\QrisClient;

/** @var QrisClient $qris */
$qris = app(QrisClient::class);
$token = $qris->getToken();
```

### 2) Generate Dynamic QR
```php
$qr = $qris->generateQr(
    partnerReferenceNo: 'INV-2025-0001',
    amount: '10000.00',
    currency: 'IDR'
);
// $qr->qrContent, $qr->referenceNo
```

### 3) Inquiry Payment
```php
$status = $qris->inquiryPayment(
    originalReferenceNo: $qr->referenceNo,
    terminalId: config('bri.qris.terminal_id')
);
// Use latestTransactionStatus (e.g., "00" for success) according to BRI docs
```

> SNAP business requests sign with **HMAC-SHA512** over canonical string; headers include `Authorization: Bearer <accessToken>`, `X-TIMESTAMP`, `X-SIGNATURE`, `X-PARTNER-ID`, `CHANNEL-ID`, and `X-EXTERNAL-ID` (package also sends `X-EXTRENAL-ID` for compatibility).

---

## BRIVA (VA, Non-SNAP) Usage

**Namespace**  
`ESolution\BriPayments\Briva\BrivaClient`

### 1) Get OAuth Token (Non‑SNAP)
```php
use ESolution\BriPayments\Briva\BrivaClient;

/** @var BrivaClient $briva */
$briva = app(BrivaClient::class);
$token = $briva->getToken();
```

### 2) Create a VA
```php
$res = $briva->createVa([
  'institutionCode' => config('bri.briva.institution_code'),
  'brivaNo'         => config('bri.briva.briva_no'),
  'custCode'        => 'CUST001',
  'nama'            => 'John Doe',
  'amount'          => '25000',                     // string, numbers only
  'keterangan'      => 'Invoice INV-001',
  'expiredDate'     => '2025-12-31 23:59:59',      // YYYY-MM-DD HH:mm:ss
]);
```

### 3) Get VA / Get Payment Status
```php
$va = $briva->getVa(config('bri.briva.institution_code'), config('bri.briva.briva_no'), 'CUST001');

$status = $briva->getStatus(config('bri.briva.institution_code'), config('bri.briva.briva_no'), 'CUST001');
```

### 4) Update VA or Mark as Paid/Unpaid
```php
$update = $briva->updateVa([/* ...payload per BRI docs... */]);

$mark   = $briva->updateStatus(
  config('bri.briva.institution_code'),
  config('bri.briva.briva_no'),
  'CUST001',
  'Y' // Y = paid, N = unpaid (check docs)
);
```

### 5) Delete VA
```php
$del = $briva->deleteVa(
  config('bri.briva.institution_code'),
  config('bri.briva.briva_no'),
  'CUST001'
);
```

### 6) Reports
```php
$report = $briva->getReport(
  config('bri.briva.institution_code'),
  config('bri.briva.briva_no'),
  '2025-01-01', '2025-01-31'
);

$reportTime = $briva->getReportTime(
  config('bri.briva.institution_code'),
  config('bri.briva.briva_no'),
  '2025-01-01', '00:00',
  '2025-01-02', '23:59'
);
```

> Non‑SNAP requests use **`BRI-Signature`** = `base64(HMAC_SHA256(payload, client_secret))` and **`BRI-Timestamp`** (UTC). For `DELETE /v1/briva`, BRI expects `Content-Type: text/plain` with `institutionCode=&brivaNo=&custCode=` body — the package handles this and signs **exactly** that body.

---

## Webhooks

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; paths use the default URIs, routes under disabled flags (e.g. the signature helper) are absent at runtime; each webhook operation lists its signature header in `x-signature-header`).

All inbound routes are public (BRI calls them) but authenticated by signature. Every route path and
middleware is configurable in `config/bri.php`. There are **no app-facing routes**, so no permissions
are required.

| Route (default) | Purpose | Auth |
|---|---|---|
| `POST bri/snap/v1.0/access-token/b2b` | Issue B2B token to BRI (single tenant) | RSA-SHA256 over `X-CLIENT-KEY\|X-TIMESTAMP` (BRI public key) + timestamp window |
| `POST bri/{tenant}/snap/v1.0/access-token/b2b` | Same, per tenant | same |
| `POST bri/qris/notify` | QRIS payment notify (single tenant) | `auth.b2b` token + SNAP HMAC signature |
| `POST bri/{tenant}/snap/v1.1/qr/qr-mpm-notify` | QRIS payment notify (tenant) | same |
| `POST bri/snap/v1.0/transfer-va/notify-payment-intrabank` | BRIVA payment notify (single tenant) | same |
| `POST bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank` | BRIVA payment notify (tenant) | same |

Notification handling, in order:

1. `X-TIMESTAMP` must be within `bri.signature_tolerance` seconds (default 300) of server time.
2. `X-SIGNATURE` must equal `base64(HMAC-SHA512(client_secret, POST:path:accessToken:sha256(minify(body)):X-TIMESTAMP))`
   (compared with `hash_equals`). The body hash is taken over the raw request bytes first; the minified and
   legacy padded forms are only fallbacks. On tenant routes the B2B token's client must belong to
   `{tenant}`; single-tenant routes accept only clients and bills without a tenant (`null`, `''`, `default`).
3. The payment is recorded in `bri_payment_notifications` (unique per channel + tenant + BRI reference);
   a repeat is acknowledged with success and does nothing else.
4. The stored bill (`bri_qris_payment_logs.reff_id` = `originalPartnerReferenceNo`, or
   `bri_va_payment_logs.bri_va_number` = `virtualAccountNo`) must exist and its amount must equal the
   paid amount (bcmath). The bill is then marked `PAID`.
   Paid amount source (per BRI docs): BRIVA = `additionalInfo.paymentAmount`
   ([Notification for Payment (Push Notif)](https://developers.bri.co.id/en/snap-bi/apidocs-virtual-account-notification-payment-push-notif);
   the payload has no `paidAmount`/`totalAmount`/status field, the notification itself is the payment flag);
   QRIS = `amount.value`, and only `latestTransactionStatus` `00` (Success) settles
   ([QRIS MPM Dinamis Notification v1.1](https://developers.bri.co.id/en/docs/qris-merchant-presented-mode-mpm-dinamis-notification-v11),
   which also defines the symmetric signature formula above).
5. Only then, after commit, the event fires — exactly once per payment.

Invalid signature or stale timestamp → `401`, no event, no DB write. Unknown bill → `404xx12`; amount
mismatch → `404xx13` (nothing is recorded, so BRI may retry).

Events (`validSignature` is always `true` now; `headers` never contain the bearer token):

```php
use ESolution\BriPayments\Events\QrisPaymentPaid;            // single-tenant and tenant routes ($event->tenant, null = single)
use ESolution\BriPayments\Events\BrivaPaymentNotified;       // also BrivaPaymentTenantNotified ($event->tenant)

Event::listen(QrisPaymentPaid::class, function ($event) {
    // $event->payload — the bill row is already PAID; fulfil the order here.
});
```

**QRIS: listen to `QrisPaymentPaid`** to fulfil orders. It fires once per payment, only for
`latestTransactionStatus` `00`. `QrisPaymentNotified` / `QrisPaymentTenantNotified` are *notification* events:
they also fire for every verified notification whose status is missing or not `00` (nothing marked paid, not
de-duplicated). If you keep listening to them, check `$event->isPaid()` first. BRIVA notifications carry no
status (the notification itself is the payment), so `BrivaPaymentNotified` / `BrivaPaymentTenantNotified` fire
only for a settled payment.

`QrisPaymentPaid` is dispatched before the legacy QRIS events, so a failing legacy listener cannot suppress it.
`$event->billVerified` is `true` when a stored bill was found, its amount matched and it is now `PAID`; it is
`false` only with `BRI_REQUIRE_STORED_BILL=false` and no stored bill (no amount check: check it yourself).

> Paid events fire once, after the idempotency row is committed. If a synchronous listener throws, the
> event is **not fired again** (BRI's retry is a duplicate). Use queued listeners (`ShouldQueue`) for
> order fulfilment and journals. Amounts may be JSON strings or numbers; numbers must be exact at 2 decimals,
otherwise the request gets `400` (invalid format), never a permanent reject.

## Examples

### Minimal Controller to Create QR (SNAP)
```php
use ESolution\BriPayments\Qris\QrisClient;

class PaymentController
{
    public function createQris(QrisClient $qris)
    {
        $qr = $qris->generateQr('INV-2025-0001', '10000.00');
        return response()->json([
            'referenceNo' => $qr->referenceNo ?? null,
            'qrContent'   => $qr->qrContent ?? null,
        ]);
    }
}
```

### Minimal Controller to Create BRIVA
```php
use ESolution\BriPayments\Briva\BrivaClient;

class VaController
{
    public function create(BrivaClient $briva)
    {
        $res = $briva->createVa([
            'institutionCode' => config('bri.briva.institution_code'),
            'brivaNo'         => config('bri.briva.briva_no'),
            'custCode'        => 'CUST-ABC-001',
            'nama'            => 'Jane Doe',
            'amount'          => '150000',
            'keterangan'      => 'Order #12345',
            'expiredDate'     => now()->addDay()->format('Y-m-d H:i:s'),
        ]);

        return response()->json($res);
    }
}
```

---

## Testing

`ESolution\BriPayments\Testing\BriFake` fakes the BRI API with `Http::fake` (only the `bri.base_url` host;
your own `Http::fake` stubs keep working) and writes generated test keys/secret into `config('bri')`, so the real
clients, signing, logs and events run. `BriCallback` builds BRI's inbound requests signed exactly as the package
verifies them (B2B token request + notification). The fake checks the package's outbound signatures (401 on
mismatch), defaults `bri.base_url` to `https://bri.test` when unset, answers `qris.query` as pending (`03`) until
`$bri->markQrisPaid($referenceNo)`, and refuses to run unless `APP_ENV=testing`.

```php
use ESolution\BriPayments\Testing\{BriFake, BriCallback};

public function test_paid_va_marks_order_paid(): void
{
    $bri = BriFake::fake();                      // or ->failNext('va.create', 500)
    BriFake::client('t1');                       // bri_clients row with the fake keys
    (new BrivaSnapClient('t1'))->createVa(['virtualAccountName' => 'Budi', 'trxId' => 'INV-1'], '50000.00');
    $bri->assertVaCreated(fn ($body) => $body['trxId'] === 'INV-1');

    $bill = BriVaPaymentLog::where('reff_id', 'INV-1')->first();
    BriCallback::brivaPaid($bill)->send($this)->assertOk();   // gets a B2B token, then posts the signed notify
    $this->assertSame('PAID', $bill->fresh()->status);
}
```

- `BriCallback::qrisPaid($qrisLog)`, `->with(['amount' => ['value' => '1.00']])` (mismatch) or
  `->with(['latestTransactionStatus' => '06'])` (not paid); resend the same builder to test a duplicate.
- `->toRequest()` returns `[method, uri, rawBody, headers]` (token inserted into `bri_access_tokens` directly).
- Endpoint names for `failNext()` / `assertSent()`: `token`, `qris.generate`, `qris.query`, `va.create`,
  `va.update`, `va.update-status`, `va.inquiry`, `va.delete`, `va.status`, `va.report`, `briva.token`, `briva`.

---

## Testing Tips (Postman/cURL)

- Use **BRI Sandbox** credentials.
- For SNAP token, ensure your **RSA private key** matches the **client key**.
- For BRIVA, verify `BRI-Timestamp` is **UTC (ISO 8601)**.
- To test BRIVA DELETE, send `text/plain` body exactly as BRI expects.
- For webhooks, expose your local URL using `ngrok` and register it with BRI.

---

## Production Notes & Security

- After upgrading run `php artisan vendor:publish --tag=bri-migrations` then `php artisan migrate` (publish-only migrations): `bri_payment_notifications` is required for idempotency.
- Create migrations are rerun-safe: if the table already exists, `up()` does nothing (it never drops it).
- B2B access tokens issued to BRI are stored as SHA-256 hashes.
- The old `bri/get-signature-auth` helper is removed. The symmetric `bri/get-signature` helper is only
  registered when `BRI_SIGNATURE_HELPER=true` — never enable it in production.
- BRIVA customer numbers are allocated with an atomic `Cache::increment`; use a shared cache store that
  supports atomic increments (redis, memcached, database) when running more than one worker.
- Outbound HTTP uses a 10s connect timeout and the configured request timeout (default 30s).
- `BRI_REQUIRE_STORED_BILL=false` lets notifications for bills created outside this package fire events
  (still signed and de-duplicated) but **without** an amount check — avoid unless you check the amount
  in your listener.
- BRIVA idempotency is per VA + `paymentRequestId`: a repeated notification is a no-op. A bill already
  `PAID` stays paid (later notifications are answered as duplicates, no event); a VA reopened with
  `updateVa()` is back to `WAITING_PAYMENT` and accepts a new `paymentRequestId` (amount checked).
- All package exceptions extend `ESolution\BriPayments\Exceptions\BriException` (a `RuntimeException`):
  `BriApiException` (BRI API errors) and `BriConfigException` (missing base URL, keys, cache support).

---

## Upgrading

### 3.1 → 3.2.0

- QRIS listeners: move from `QrisPaymentNotified` / `QrisPaymentTenantNotified` to `QrisPaymentPaid`, or guard
  the old listener with `if (! $event->isPaid()) return;`. The old events still fire for non-success
  statuses (unchanged), so a listener that treats them as "paid" can mark an unpaid order paid.
- Create migrations no longer drop their table before creating it; re-publishing / re-running them no longer
  wipes `bri_clients` / `bri_access_tokens`. Re-publish to get the safe versions:
  `php artisan vendor:publish --tag=bri-migrations --force` (overwrites local edits to those files; already-run migrations are not executed again).

### 2.x → 3.0.0

- `BRI_BASE_URL` has no default any more (it used to fall back to the sandbox host). Set it explicitly;
  API calls without it throw `BriConfigException`. Tenants without `bri_clients.base_url` use `bri.base_url`.
- Package exceptions changed: `BriApiException` / `BriConfigException` / `BriException` (all extend
  `RuntimeException`, so existing `catch (RuntimeException)` still works).
- Migrations are publish-only. Publish the new one, then migrate:
  ```bash
  php artisan vendor:publish --tag=bri-migrations   # or the deprecated bri-payments-migrations
  php artisan migrate
  ```
  This adds the indexed `bri_va_payment_logs.bri_va_number_clean` column and backfills it.
- VA rows written by the old code between `migrate` and deploying 3.0.0 have a NULL
  `bri_va_number_clean` and would not be found by notifications. After deploying, re-run the backfill
  (safe to repeat, touches only NULL rows):
  ```sql
  UPDATE bri_va_payment_logs SET bri_va_number_clean = REPLACE(bri_va_number, ' ', '') WHERE bri_va_number IS NOT NULL AND bri_va_number_clean IS NULL;
  ```

### 1.x → 2.0

- Requires Laravel 12 or 13.
- Run `php artisan vendor:publish --tag=bri-migrations` then `php artisan migrate` (new `bri_payment_notifications` table). Re-publish the config or add
  `connection`, `signature_tolerance`, `require_stored_bill`, `signature_helper` keys. Models now use
  `bri.connection` (null = default connection) instead of `env('DB_CONNECTION')`; under tenancy set
  `BRI_DB_CONNECTION` to your central connection.
- `POST bri/get-signature-auth` is gone; `bri/get-signature` is off by default.
- QRIS notifications are now verified with the SNAP symmetric signature (body included) instead of the
  RSA token signature, and must be fresh. Invalid ones get `401` and **no event**.
- The single-tenant BRIVA notify (`BrivaNotificationController`) now uses the SNAP scheme
  (`X-SIGNATURE`/`X-TIMESTAMP`) like the tenant route, not the Non-SNAP `BRI-Signature` headers, and
  responds with SNAP codes.
- Events fire only for valid, first-time, amount-matching payments; the package marks the stored bill
  `PAID`. Listeners no longer need to check `validSignature` or de-duplicate.
- Event `headers` no longer include `Authorization`. `auth.b2b` now stores the client in
  `$request->attributes->get('bri_client')` instead of merging it into request input.
- Existing B2B tokens (plaintext, ≤1h) become invalid on deploy; BRI simply requests a new one.
- `BrivaSnapClient::generateCustomerNo()` no longer reuses `PENDING` numbers.

---

## Versioning

Semantic versioning (MAJOR.MINOR.PATCH). Breaking changes will bump MAJOR.

---

## Support & Hiring

Need professional help or want to move faster? **Hire the E-Solution / Elgibor team** for integration, audits, or custom features.  
📧 **info@elgibor-solution.com**

---

## Donations

If this package saves you time, consider supporting development ❤️

- **Ko‑fi**: [![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/U7U21L7D5J)

---

## License

Apache-2.0
