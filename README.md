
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
- [Permissions](#permissions)
- [Events](#events)
- [Environment Variables](#environment-variables)
- [QRIS (SNAP) Usage](#qris-snap-usage)
- [BRIVA (VA, Non-SNAP) Usage](#briva-va-non-snap-usage)
- [Webhooks](#webhooks)
  - [QRIS Notification](#qris-notification)
  - [BRIVA Push Notification](#briva-push-notification)
- [Examples](#examples)
- [Testing](#testing)
- [Upgrading](#upgrading)
- [Testing Tips (Postman/cURL)](#testing-tips-postmancurl)
- [Production Notes & Security](#production-notes--security)
- [Versioning](#versioning)
- [Support & Hiring](#support--hiring)
- [Donations](#donations)
  - [Easiest Ways to Receive Donations](#easiest-ways-to-receive-donations)
- [License](#license)

---

## Requirements

- PHP **8.3+**
- Laravel **12.x or 13.x**
- `ext-openssl`, `ext-bcmath`
- `elgibor-solution/laravel-support` ^1.1 (installed automatically)
- Network access to BRI sandbox/production endpoints

---

## Installation

```bash
composer require elgibor-solution/laravel-payment-bri

php artisan bri:install   # publishes bri-config + bri-migrations (existing files kept unless --force), prints next steps
php artisan migrate       # under tenancy: --database=<central> (and BRI_DB_CONNECTION)
```

Upgrading from 4.0: run `php artisan bri:scrub-secrets` once (`--dry-run` first) to remove `additionalInfo.passApp`
from payloads stored by earlier versions; new payloads are stored without it.

This publishes `config/bri.php` and the migrations. Migrations are **publish-only** (not auto-loaded), so always
publish them (`bri:install` or `vendor:publish --tag=bri-migrations`) then `migrate`, also after upgrading to a
version that adds a migration. The 3.x tag aliases `bri-payments-config` / `bri-payments-migrations` were removed in 4.0.

See [AGENTS.md](AGENTS.md) for a compact reference (API, routes, events, invariants).

---

## Configuration

`config/bri.php`

```php
return [
    'base_url' => env('BRI_BASE_URL'), // required: https://partner.api.bri.co.id (prod) or https://sandbox.partner.api.bri.co.id

    // Provider callback routes; auth.b2b is always appended in code to the notify + signature-helper routes.
    'routes' => [
        'enabled' => true,
        'prefix' => '',
        'webhook_middleware' => ['api'],
        'endpoints' => [
            'briva_token' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/access-token/b2b'],
            'briva_token_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/access-token/b2b'],
            'briva_notify' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/transfer-va/notify-payment-intrabank'],
            'briva_notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank'],
            'qris_notify' => ['enabled' => true, 'uri' => 'bri/qris/notify'],
            'qris_notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify'],
            'signature_helper' => ['enabled' => (bool) env('BRI_SIGNATURE_HELPER', false), 'uri' => 'bri/get-signature', 'tenant_uri' => 'bri/{tenant}/get-signature'],
        ],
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
        'public_key_path'  => env('BRI_SNAP_PUBLIC_KEY_PATH'), // optional: verify incoming signatures
        'timeout'     => env('BRI_SNAP_TIMEOUT', 30),
    ],

    'briva' => [
        'institution_code' => env('BRI_BRIVA_INSTITUTION_CODE'),
        'briva_no'         => env('BRI_BRIVA_NUMBER'),
        'timeout'          => env('BRI_BRIVA_TIMEOUT', 30),
    ],
];
```

Responses: every route is a BRI callback, so bodies always use BRI's SNAP format (`responseCode`,
`responseMessage`), also when the app sets `ELGIBOR_RESPONSE_ENVELOPE=true` (the envelope never applies to callbacks).

---

## Permissions

None. All routes are BRI callbacks authenticated by B2B token + signature; there are no app-facing routes.

---

## Events

All in `ESolution\BriPayments\Events\`, dispatched after the idempotency row committed. `headers` never contain the
bearer token.

| Event | When | Payload |
| --- | --- | --- |
| `BrivaPaymentPaid` | Verified, first-time BRIVA payment (bill amount-matched and `PAID`, or unbilled with `require_stored_bill=false`), once | implements `PaymentReceived`; `$payload`, `$headers`, `$reference`, `$tenant`, `$billVerified` |
| `QrisPaymentPaid` | Verified, first-time QRIS `latestTransactionStatus` `00`, once, before `QrisPaymentNotified` | implements `PaymentReceived`; `$payload`, `$headers`, `$tenant`, `$billVerified` |
| `QrisPaymentNotified` | Every verified QRIS notification (any status; for `00` only the first time) | `$payload`, `$headers`, `?string $tenant`; `isPaid()` |

Mark invoices paid in one (queued) listener for every bank:

```php
use ElgiborSolution\Support\Payments\PaymentReceived;

Event::listen(PaymentReceived::class, WritePaymentJournal::class);
// provider() 'bri'; channel() 'va'|'qris'; reference() = "{virtualAccountNo}:{paymentRequestId}" (BRIVA) or
// originalReferenceNo (QRIS); amount() "50000.00"; currency(); paidAt() (trxDateTime / transactionDate, else
// settle time); tenant() (null on single-tenant routes, also for ''/'default'); verified() = $billVerified;
// idempotencyKey() "bri:va:t1:7777...%3APAY-1" -> the journal's unique key
```

`verified()` is false only with `BRI_REQUIRE_STORED_BILL=false` and no stored bill (the payment is real, the amount
unchecked: check it yourself). `QrisPaymentNotified` is a *notification* event: never treat it as paid without
`$event->isPaid()`.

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
BRI_SNAP_PUBLIC_KEY_PATH=storage/keys/bri-snap-public.pem
BRI_SNAP_TIMEOUT=30

# BRIVA (Non-SNAP)
BRI_BRIVA_INSTITUTION_CODE=J104408
BRI_BRIVA_NUMBER=77777
BRI_BRIVA_TIMEOUT=30
```

> The outbound SNAP private key has no env var: set `bri.common.private_key` (PEM) or `bri.common.private_key_path`
> (relative to `base_path()`) in `config/bri.php`, or `bri_clients.private_key` per client. (`BRI_SNAP_PRIVATE_KEY_PATH`
> was never read and is rejected since 4.0.)
>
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

All inbound routes are public (BRI calls them) but authenticated by signature. Every route path (`bri.routes.prefix` +
`bri.routes.endpoints.*.uri`) and the base middleware (`bri.routes.webhook_middleware`) are configurable in
`config/bri.php`; `auth.b2b` is always added to the notify and signature-helper routes. There are **no app-facing routes**, so no permissions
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

Events: see [Events](#events). `QrisPaymentPaid` is dispatched before `QrisPaymentNotified`, so a failing
notification listener cannot suppress it.

> Paid events fire once, after the idempotency row is committed. If a synchronous listener throws, the
> event is **not fired again** (BRI's retry is a duplicate). Use queued listeners (`ShouldQueue`) for
> order fulfilment and journals. Amounts may be JSON strings or numbers; numbers must be exact at 2 decimals,
otherwise the request gets `400` (invalid format), never a permanent reject. Amounts with a non-zero digit past
two decimals (e.g. `10000.001`) are also `400` (since 4.0; `PaymentReceived` never rounds money).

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
  registered when `BRI_SIGNATURE_HELPER=true` (`bri.routes.endpoints.signature_helper.enabled`) — never enable it in production.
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
  `BriApiException` (BRI API errors, and connection errors/timeouts with the `ConnectionException` as previous),
  `BriValidationException` (invalid client input: VA number, amount, date, status, timestamp) and
  `BriConfigException` (missing base URL, keys, cache support). `src/Testing` throws `LogicException` /
  `InvalidArgumentException` (test misuse).

---

## Upgrading

4.0 moves the callback routes into `routes` (`routes.endpoints.*`), merges the tenant events (`BrivaPaymentPaid`
replaces `BrivaPaymentNotified` / `BrivaPaymentTenantNotified`; `QrisPaymentNotified` gains `$tenant` and replaces
`QrisPaymentTenantNotified`), implements laravel-support's `PaymentReceived`, adds typed exceptions, removes the
`bri-payments-*` tags and requires PHP ^8.3. 4.1 stores payloads without `additionalInfo.passApp` and adds
`bri:scrub-secrets` for older rows. Step-by-step diffs for every version: [UPGRADE.md](UPGRADE.md).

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
