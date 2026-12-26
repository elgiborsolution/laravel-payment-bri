# elgibor-solution/laravel-payment-bri

Laravel package for Bank BRI: QRIS MPM Dynamic (SNAP) and BRIVA virtual accounts (Non-SNAP and SNAP clients), with signature-verified, idempotent payment notification routes. Namespace `ESolution\BriPayments`.

## Install

```bash
composer require elgibor-solution/laravel-payment-bri
php artisan bri:install   # publishes bri-config + bri-migrations (REQUIRED: migrations are publish-only); --force overwrites
php artisan migrate
```

- Migrations are **publish-only** (the provider does not auto-load them): run `vendor:publish --tag=bri-migrations` then `migrate`, again after every upgrade that adds a migration.
- Requires PHP ^8.3, Laravel 12/13, `elgibor-solution/laravel-support` ^1.1. The 3.x tag aliases `bri-payments-*` are removed.
- Tables: `bri_clients`, `bri_access_tokens`, `bri_va_payment_logs`, `bri_qris_payment_logs`, `bri_payment_notifications`. Models and the `auth.b2b` middleware use `bri.connection` (null = default; under tenancy set `BRI_DB_CONNECTION` to the central connection). The migrations themselves set **no connection**: under tenancy run them on the central DB with `php artisan migrate --database=<central>`.
- Create migrations are rerun-safe: `up()` returns early when the table already exists (nothing is dropped).
- Required env: `BRI_BASE_URL` (no default; `https://partner.api.bri.co.id` or `https://sandbox.partner.api.bri.co.id`), `BRI_CLIENT_ID`, `BRI_CLIENT_SECRET`; QRIS `BRI_SNAP_PARTNER_ID`, `BRI_SNAP_MERCHANT_ID`, `BRI_SNAP_TERMINAL_ID`, `BRI_SNAP_PUBLIC_KEY_PATH` (verifies BRI's token-request signature, path relative to `base_path()`); BRIVA Non-SNAP `BRI_BRIVA_INSTITUTION_CODE`, `BRI_BRIVA_NUMBER`; `BRI_BRIVA_SNAP_PUBLIC_KEY_PATH` (BRI token-request signature on BRIVA).
- **SNAP private key (outbound B2B token signing)**: `SnapSignature` reads `common.private_key` (PEM string) or else `common.private_key_path` (relative to `base_path()`), and falls back to `base_path('/private.key.pem')`. Neither key is in the shipped config and no env var maps to them: set `bri.common.private_key(_path)` in your published `config/bri.php`, or use a `bri_clients.private_key` row (tenant clients). The never-read `bri.qris.private_key_path` / `BRI_SNAP_PRIVATE_KEY_PATH` were removed in 4.0 (set = `LegacyConfigException`).
- **BRIVA SNAP** (`BrivaSnapClient`) needs `briva.partner_service_id`, `briva.partner_id`, `briva.channel_id`, which only come from a `bri_clients` row (`briva_partner_service_id`, `briva_partner_id`, `briva_channel_id`) via `BriConfig::for($tenant)`. There is no env/config fallback: create a `bri_clients` row for the tenant (or `default`) before using it.
- BRIVA SNAP customer numbers use `Cache::increment`: use a shared atomic cache store (redis, memcached, database) with several workers.

## Public API

- `ESolution\BriPayments\Qris\QrisClient` (singleton, global config): `getToken(): string`, `generateQr(string $partnerReferenceNo, string $amount, string $currency = 'IDR'): object`, `inquiryPayment(string $originalReferenceNo, string $terminalId, string $serviceCode = '17'): object`.
- `ESolution\BriPayments\Qris\QrisMultiTenantClient(string $tenantId = 'default')`: `getToken($force = false)`, `generateQr(string $partnerReferenceNo, $amount, string $currency = 'IDR'): array` (writes `bri_qris_payment_logs`, `reff_id` = `partnerReferenceNo`), `inquiryPayment(string $partnerReferenceNo, string $serviceCode = '17'): array`, `getLocalPaymentLog(string $partnerReferenceNo)`.
- `ESolution\BriPayments\Briva\BrivaClient` (singleton, Non-SNAP): `getToken`, `createVa(array)`, `getVa`, `getStatus`, `updateStatus`, `updateVa(array)`, `deleteVa`, `getReport`, `getReportTime`.
- `ESolution\BriPayments\Briva\BrivaSnapClient(string $tenantId = 'default')` (SNAP): `getToken($force = false)`, `generateCustomerNo()`, `createVa(array $params, string $amount, string $currency = 'IDR')` (writes `bri_va_payment_logs`, `WAITING_PAYMENT`), `updateVa(string $va, array $params, string $amount, ...)` (reopens to `WAITING_PAYMENT`), `updateStatus`, `inquiryVa`, `deleteVa(array)`, `inquiryStatus`, `getReport(string $date)`, `getLocalPaymentLog(string $trxID)`.
- `ESolution\BriPayments\Support\BriConfig::for(?string $tenantId): array` — tenant config from `bri_clients` (cached 1h), falls back to `config('bri')`.
- `ESolution\BriPayments\Support\SnapNotification` — `verify()`, `settle()`, `money()`, `sameAmount()` used by the notification controllers.
- Middleware alias `auth.b2b` (`AuthB2BMiddleware`): validates the hashed B2B bearer token and puts the client row in `$request->attributes->get('bri_client')`.
- Models: `BriClient`, `BriVaPaymentLog`, `BriQrisPaymentLog`, `BriPaymentNotification`.
- Exceptions (all extend `BriException`, a `RuntimeException`): `BriApiException` (BRI API errors + connection errors/timeouts, previous = `ConnectionException`), `BriValidationException` (invalid client input), `BriConfigException`. `src/Testing` throws `LogicException`/`InvalidArgumentException`.
- Command: `php artisan bri:install {--force}` — publishes `bri-config` + `bri-migrations`, prints next steps.
- Command: `php artisan bri:scrub-secrets {--dry-run} {--chunk=500}` — removes `additionalInfo.passApp` from stored payload columns (opt-in, idempotent).
- Invariant: every payload write goes through `SnapNotification::withoutSecrets()` (no `additionalInfo.passApp` at rest or in event payloads).

### Routes (provider-facing, `PackageRoutes::webhooks('bri')`: `bri.routes.{enabled, prefix, webhook_middleware, endpoints.<name>.{enabled, uri}}`; `auth.b2b` appended in code to notify + helper routes; bodies are BRI SNAP formats, never the envelope)

| Method | Path (default) | Ability | Purpose |
|---|---|---|---|
| POST | `bri/snap/v1.0/access-token/b2b` | none (RSA `X-SIGNATURE` over `X-CLIENT-KEY\|X-TIMESTAMP` + window) | Issue B2B token to BRI |
| POST | `bri/{tenant}/snap/v1.0/access-token/b2b` | none (same) | Same, per tenant |
| POST | `bri/qris/notify` | none (`auth.b2b` + SNAP HMAC) | QRIS payment notify |
| POST | `bri/{tenant}/snap/v1.1/qr/qr-mpm-notify` | none (same) | QRIS payment notify, tenant |
| POST | `bri/snap/v1.0/transfer-va/notify-payment-intrabank` | none (same) | BRIVA payment notify |
| POST | `bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank` | none (same) | BRIVA payment notify, tenant |
| POST | `bri/get-signature`, `bri/{tenant}/get-signature` | none (`auth.b2b`) | Sandbox signature helper, only when `BRI_SIGNATURE_HELPER=true` |

Full request/response schemas: `docs/openapi.json` (OpenAPI 3.1).

## Config (`config/bri.php`, key `bri`)

| Key | Meaning |
|---|---|
| `connection` | DB connection for package tables (null = default) |
| `base_url` | BRI API host, required |
| `signature_tolerance` | Max inbound `X-TIMESTAMP` skew in seconds (default 300) |
| `require_stored_bill` | Reject paid notifications without a stored VA/QR log (default true; false = no amount check) |
| `routes` | `enabled`, `prefix`, `webhook_middleware`, `endpoints` (`briva_token`, `briva_token_tenant`, `briva_notify`, `briva_notify_tenant`, `qris_notify`, `qris_notify_tenant` = `[enabled, uri]`; `signature_helper` = `[enabled (BRI_SIGNATURE_HELPER), uri, tenant_uri]`) |
| `removed_env` | Internal: removed env vars still set (LegacyConfig) |
| `common` | `client_id`, `client_secret` |
| `qris` | Partner/channel/merchant/terminal ids, public key path, timeout |
| `briva` | Institution code, BRIVA number, public key path, timeout |

## Permissions

None. All routes are provider-facing and authenticated by B2B token + signature; there are no admin or app-facing routes.

## Events (`ESolution\BriPayments\Events\`)

| Event | When | Payload |
|---|---|---|
| `BrivaPaymentPaid` implements `PaymentReceived` | Verified, first-time BRIVA payment (bill amount-matched and marked `PAID`; or no stored bill with `require_stored_bill=false`), after commit, once; single-tenant and tenant routes (replaces 3.x `BrivaPaymentNotified`/`BrivaPaymentTenantNotified`) | `array $payload` (BRI notify body), `array $headers` (no `Authorization`), `string $reference` (`{va}:{paymentRequestId or X-EXTERNAL-ID}`), `?string $tenant`, `bool $billVerified` |
| `QrisPaymentPaid` implements `PaymentReceived` | Verified `latestTransactionStatus` `00`, first-time, after commit, once, dispatched **before** `QrisPaymentNotified`; single-tenant and tenant routes; `billVerified` false only with `require_stored_bill=false` and no stored bill | `array $payload`, `array $headers`, `?string $tenant` (null = single-tenant route), `bool $billVerified` |
| `QrisPaymentNotified` | (a) verified `00`, first-time, right after `QrisPaymentPaid`; (b) **also** any verified notify whose status is missing or not `00` (nothing marked paid, not de-duplicated); both routes (replaces 3.x `QrisPaymentTenantNotified`) | `array $payload`, `array $headers`, `?string $tenant`; `isPaid()` |

`PaymentReceived` getters (snapshot, built right after commit): `provider()` `bri`, `channel()` `va`/`qris`, `reference()` (BRIVA `$reference`, QRIS `originalReferenceNo`), `amount()` (`Amount::normalize` of `additionalInfo.paymentAmount` / `amount.value`), `currency()` (QRIS `amount.currency`, BRIVA `IDR`), `paidAt()` (`trxDateTime` / `transactionDate`, else settle time), `tenant()` (null for null/`''`/`default`), `verified()` (= `billVerified`), `raw()`, `idempotencyKey()`. No `$validSignature` anywhere (removed in 4.0).

**Paid events:** `BrivaPaymentPaid` and `QrisPaymentPaid` (or `PaymentReceived` for every bank). `QrisPaymentNotified` is a notification event: `$event->isPaid()` is true only for `latestTransactionStatus` `00`; never treat it as paid without that check. Laravel matches listeners by class/interface: listeners on removed classes never fire.

**Listener failures:** paid events are fired once, after the idempotency row is committed. If a synchronous listener throws, BRI gets an error but a retry is a duplicate, so the event is **not fired again**. Use queued listeners (`ShouldQueue`) for fulfilment/journals.

### Callback behaviour

- **Signature verification** before any DB write or event: `X-TIMESTAMP` within `signature_tolerance`; `X-SIGNATURE` = `base64(HMAC-SHA512(client_secret, POST:path:accessToken:sha256(minify(body)):X-TIMESTAMP))`, `hash_equals`, raw body first. Tenant routes require the token's client to belong to `{tenant}`; single-tenant routes accept only clients/bills without a tenant. Failure = `401`, nothing recorded.
- **Idempotency key**: `bri_payment_notifications` unique (`channel`, `tenant_id`, `reference`); `reference` = BRIVA `{virtualAccountNo}:{paymentRequestId}` (VA number with spaces stripped; when the body has no `paymentRequestId` the `X-EXTERNAL-ID` header is used instead; neither present = `400`), QRIS `originalReferenceNo`. BRIVA bills are matched on the space-stripped `bri_va_payment_logs.bri_va_number_clean`. A repeat, or any notification for a bill already `PAID`, returns success with no side effects.
- **Amount check**: paid amount (BRIVA `additionalInfo.paymentAmount`, QRIS `amount.value`) must equal the stored bill `amount` (bcmath, 2 dp; JSON floats accepted only if exact). Unknown bill → `404xx12`, mismatch → `404xx13`, both rolled back so BRI may retry. With `require_stored_bill=false` and no stored bill, the event fires **without** an amount check.
- **Payment request id**: BRIVA `paymentRequestId` (falls back to the `X-EXTERNAL-ID` header; with the space-stripped `virtualAccountNo`), QRIS `originalPartnerReferenceNo` (= the `partnerReferenceNo` you passed to `generateQr`, `bri_qris_payment_logs.reff_id`).

### Accounting journals (app responsibility)

There is no payment-to-accounting bridge package (company decision). Apps write their own journals in a (queued) listener on `PaymentReceived`, keyed on `$payment->idempotencyKey()` (unique journal key), so a replay can never post twice. Use `$payment->amount()` (decimal string, two decimals) with bcmath.

## Testing in apps

Fakes ship in `src/Testing/` (never active unless called; `BriFake::fake()` / `client()` (and so `BriCallback`) throw `LogicException` unless `app()->runningUnitTests()`, i.e. `APP_ENV=testing`):

- `ESolution\BriPayments\Testing\BriFake`
  - `static fake(array $overrides = []): static`: `Http::fake` stub for `bri.base_url/*` only (unknown paths and other hosts fall through, so it composes with the app's `Http::fake`); sets `bri.common.client_secret`, `bri.common.private_key`, `bri.qris.public_key`, `bri.briva.public_key` to a generated RSA key pair/secret, and `base_url` (to `https://bri.test`) / QRIS ids if empty; verifies outbound signatures like BRI (token: RSA-SHA256 over `X-CLIENT-KEY|X-TIMESTAMP` with the fake public key; transactions: hex HMAC-SHA512 as `SnapSignature` sends it, with a bearer token the fake issued), mismatch = HTTP 401 `401{service}00`; `qris.query` answers `latestTransactionStatus` `03` (pending) unless `markQrisPaid()`; forgets the `QrisClient`/`BrivaClient` singletons. `$overrides`: endpoint name => fields merged over the default SNAP success body.
  - `static client(?string $tenant = null, array $attributes = []): BriClient`: the `bri_clients` row for the tenant (null = single-tenant), created with BRIVA ids (`partner_service_id` `77777`) if missing; the fake keys and `base_url = null` (falls back to the faked `bri.base_url`) are forced onto existing rows too. Needed for `BrivaSnapClient` and tenant routes.
  - `failNext(string $endpoint, int|\Throwable $failure = 500): static` (HTTP error with SNAP error body, or throw; unknown name = `InvalidArgumentException`), `markQrisPaid(?string $originalReferenceNo = null): static` (null = every QR), `assertSent(string $endpoint, ?callable $cb = null)` (`$cb(array $body, Request $r)`), `assertNotSent(string $endpoint)`, `assertQrGenerated(?callable)`, `assertVaCreated(?callable)`, `assertNothingSent()`.
  - Endpoint names: `token`, `qris.generate`, `qris.query`, `va.create`, `va.update`, `va.update-status`, `va.inquiry`, `va.delete`, `va.status`, `va.report`, `briva.token`, `briva` (Non-SNAP `/v1/briva*`).
- `ESolution\BriPayments\Testing\BriCallback` (needs `BriFake::fake()`): `static token(?string $tenant = null)`, `static brivaPaid(BriVaPaymentLog $bill, array $overrides = [])`, `static qrisPaid(BriQrisPaymentLog $bill, array $overrides = [])`, `with(array $overrides)`, `tenant(?string $tenant)`, `body(): array`, `toRequest(): array` (`[method, uri, rawBody, headers]`; a B2B token is inserted into `bri_access_tokens`), `send(object $testCase): TestResponse` (requests a B2B token from the real access-token route, then posts the signed notification). Route tenant follows the bill's `tenant_id` (null/''/`default` = single-tenant route).
- Examples: `tests/BriFakeTest.php` (VA created → paid → duplicate, QRIS paid → `QrisPaymentPaid` once, amount mismatch, forged signature, outbound failure). Use `Event::fake([...])` to assert the paid event fired once.

## Invariants (do not break)

- Notifications verify token + signature + timestamp before any side effect; fail closed.
- Idempotent via unique `bri_payment_notifications`; repeat = no-op success; a `PAID` bill stays paid (only `updateVa()` reopens a VA).
- Bills marked `PAID` only after the bcmath amount check, row-locked; event dispatched after commit, once.
- QRIS: only `latestTransactionStatus` `00` settles. BRIVA: paid amount only from `additionalInfo.paymentAmount`.
- Money: decimal strings + bcmath, never float.
- Client secret never in request input or event payloads; event headers drop the bearer token; issued B2B tokens stored as SHA-256.
- Outbound HTTP: 10s connect timeout + configured timeout.
- Released migrations are immutable: schema changes get a new, rerun-safe migration. Create migrations guard with `Schema::hasTable` and never drop in `up()`.
- `QrisPaymentPaid` fires only for a settled `00` payment, once; `QrisPaymentNotified` keeps firing for every verified notification.
- Signature helper routes stay opt-in (`BRI_SIGNATURE_HELPER`), never in production.
- PaymentReceived: fired once per first-time settlement, after commit; getters are plain values captured when the event is built; amounts validated with `Amount::normalize()` before settling (400 otherwise); `idempotencyKey()` format `bri:{channel}:{tenant}:{reference}` is frozen (apps store it).
- Callback responses stay BRI SNAP formats (`webhooks()` routes) in both envelope modes (golden test `tests/LegacyResponsesTest.php`).
- Outbound SNAP signing (`SnapSignature`) is unchanged by design; do not alter its HMAC encoding without an owner decision.

## Working on this repo

- `composer install`, then `composer test` (PHPUnit + Orchestra Testbench), `composer validate --strict`, `composer audit`, `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings, don't baseline them), `vendor/bin/esol-lint readme README.md`, `vendor/bin/esol-lint money src`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- Tests in `tests/` (base `tests/TestCase.php`); `LegacyResponsesTest` (golden callback bodies, `tests/Fixtures/legacy`), `PaymentReceivedTest`, `UpgradeTest`, `ExceptionsTest`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13; OpenAPI check, PHPStan and both lints in the 8.4/13 cell.
- Versioning: SemVer, tags without prefix (e.g. `3.0.0`). Every change gets a `CHANGELOG.md` entry. Breaking change = next major + `UPGRADE.md` section.
