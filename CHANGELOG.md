# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [4.1.0] - 2026-12-27

### Security
- `additionalInfo.passApp` is no longer written to the database: it is removed (`SnapNotification::withoutSecrets()`)
  before every payload write (`bri_payment_notifications.payload`, `bri_va_payment_logs` /
  `bri_qris_payment_logs` `request_payload`, `response_payload`, `callback_payload`).

### Added
- `php artisan bri:scrub-secrets {--dry-run} {--chunk=500}`: opt-in, idempotent removal of `additionalInfo.passApp`
  from rows stored by earlier versions (no automatic migration).

### Not changed
- Outbound SNAP `X-SIGNATURE` stays lowercase hex HMAC-SHA512: neither BRI's SNAP docs nor the SNAP BI security
  standard state the output encoding, so the encoding is not switched without that evidence.

## [4.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-3x-to-40) for every change with a diff.
- Requires PHP ^8.3 and `elgibor-solution/laravel-support` ^1.1.
- Routes config: the six `qris.*`/`briva.*` endpoint arrays and `signature_helper` moved into
  `routes.{enabled, prefix, webhook_middleware, endpoints}`; routes registered with `PackageRoutes::webhooks()`;
  `auth.b2b` appended in code to every notify and signature-helper route. URLs, names and middleware are unchanged
  with the defaults. Removed unread `qris.private_key_path` / env `BRI_SNAP_PRIVATE_KEY_PATH` and the tag aliases
  `bri-payments-config` / `bri-payments-migrations`. Customized removed keys throw `LegacyConfigException` (HTTP,
  workers, `route:cache`); maintenance commands and `bri:install` warn.
- Events: `BrivaPaymentPaid` replaces `BrivaPaymentNotified` + `BrivaPaymentTenantNotified`; `QrisPaymentNotified`
  gains `?string $tenant` and replaces `QrisPaymentTenantNotified`; `$validSignature` removed everywhere.
  `BrivaPaymentPaid` and `QrisPaymentPaid` implement laravel-support `PaymentReceived` (snapshot getters; QRIS
  reference = `originalReferenceNo`; tenant `''`/`'default'` → null); event properties are readonly.
  `$payload` / `raw()` of `BrivaPaymentPaid`, `QrisPaymentPaid` and `QrisPaymentNotified` no longer contain
  `additionalInfo.passApp` (stripped at construction, so queued listeners never serialize it).
- Notifications with a paid amount that has a non-zero digit past two decimals get `400` (was matched at 2 dp) and log
  a warning.
- A BRIVA retry matching a pre-3.0 notification row (keyed by `paymentRequestId` only) is a duplicate only when it is
  for the same `virtualAccountNo`; this compatibility check is removed in 5.0.
- `BriValidationException` replaces `InvalidArgumentException` for invalid client input (8 sites); connection
  errors/timeouts throw `BriApiException` instead of `ConnectionException`.

### Added
- `php artisan bri:install` (publishes `bri-config` + `bri-migrations`, idempotent, `--force`).
- Golden tests: callback responses are byte-identical to 3.4.0 with the response envelope off and on.
- PHPStan level 5 (baseline), money lint, README lint, 4-cell CI (PHP 8.3/8.4 × Laravel 12/13), dependabot,
  CODEOWNERS, `UPGRADE.md`.

### Not changed
- Outbound SNAP request signing (`SnapSignature` HMAC encoding) is unchanged (owner decision deferred).

## [3.4.0] - 2026-12-26

### Added
- `ESolution\BriPayments\Testing\BriFake`: fakes the BRI API (`Http::fake` for `bri.base_url` only, composes with
  app stubs) with SNAP success bodies for token, QRIS generate/query, BRIVA SNAP create/update/update-status/inquiry/
  delete/status/report and Non-SNAP BRIVA; sets generated test keys/secret in config; `client()`, `failNext()`,
  `assertSent()` / `assertNotSent()` / `assertQrGenerated()` / `assertVaCreated()` / `assertNothingSent()`,
  `markQrisPaid()` (`qris.query` is pending `03` by default). Verifies outbound token RSA and transaction HMAC
  signatures (401 on mismatch), defaults an unset `bri.base_url` to `https://bri.test`, forces the fake keys onto
  `bri_clients` rows it returns, and throws `LogicException` outside `APP_ENV=testing`.
- `ESolution\BriPayments\Testing\BriCallback`: signed B2B token request and BRIVA / QRIS paid notifications
  (`toRequest()`, `send($testCase)`). Test-only helpers, never active at runtime.

## [3.3.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every route (webhook routes list their signature header in
  `x-signature-header`), generated with dedoc/scramble (dev-only, pinned 0.13.55) via `tools/openapi.php`.
- `composer openapi` (regenerate) and `composer openapi:check` (fail on drift; runs in CI on PHP 8.4 / Laravel 13).
- PHPDoc summaries and Scramble `#[HeaderParameter]` / `#[BodyParameter]` / `#[Response]` attributes on the route
  controllers. Attributes are inert at runtime (Scramble is not required in apps).

## [3.2.0] - 2026-12-26

### Added
- `QrisPaymentPaid` event (`payload`, `headers`, `?string $tenant`, `bool $billVerified`): fired once per verified,
  first-time QRIS payment (`latestTransactionStatus` `00`), after commit, on single-tenant and tenant routes, before
  the legacy QRIS events (a throwing legacy listener cannot suppress it). `billVerified` is true when the stored bill
  amount-matched and was marked `PAID`; false only with `require_stored_bill=false` and no stored bill (no amount
  check). Apps should listen to this instead of `QrisPaymentNotified`, preferably with a queued listener: a sync
  listener that throws is not retried.
- `SnapNotification::settle()` takes an optional by-reference `?bool &$billVerified` (existing calls unchanged).
- `isPaid(): bool` on `QrisPaymentNotified` and `QrisPaymentTenantNotified` (`latestTransactionStatus === '00'`).

### Fixed
- Create migrations are rerun-safe: `up()` returns early if the table exists. `bri_clients` and
  `bri_access_tokens` no longer call `Schema::dropIfExists` in `up()`, so re-running or re-publishing them no
  longer destroys client credentials and tokens. `down()` unchanged.

### Unchanged (note)
- `QrisPaymentNotified` / `QrisPaymentTenantNotified` still fire for non-`00` notifications (notification events).
- BRIVA checked: its notify payload has no status, and `BrivaPaymentNotified` / `BrivaPaymentTenantNotified` already
  fire only for a settled, first-time payment; no change.

## [3.1.0] - 2026-12-26

### Added
- Standard publish tags `bri-config` and `bri-migrations` (same files as before).
- `AGENTS.md`, `CLAUDE.md` and `llms.txt`: package reference for developers and AI agents (API, routes, events,
  callback verification / idempotency / amount rules, app-side accounting journals).

### Deprecated
- Publish tags `bri-payments-config` and `bri-payments-migrations`: still work, removed in the next major.

### Changed
- README install steps now publish the migrations too (`vendor:publish --tag=bri-migrations` then `migrate`;
  migrations are publish-only).

## [3.0.0] - 2026-12-26

### Breaking
- `BRI_BASE_URL` must now be set explicitly (no sandbox default).
- Exception classes changed (see Changed); code catching `RuntimeException` still works.

### Fixed
- BRIVA notifications: idempotency is keyed on VA + `paymentRequestId`. An exact repeat is answered successfully with no side effects; a VA reopened with `updateVa()` (back to `WAITING_PAYMENT`) accepts a new `paymentRequestId` (amount checked). A bill already `PAID` stays a duplicate (no event, `paid_at`/`callback_payload` untouched). Retries of notifications stored by 2.x (keyed by `paymentRequestId` only) are still treated as duplicates.
- BRIVA lookups no longer use `REPLACE(bri_va_number, ...)` in `WHERE` (full table scan); they match the new indexed `bri_va_number_clean` column by equality.

### Added
- Migration adding `bri_va_payment_logs.bri_va_number_clean` (indexed) with backfill; the model keeps it in sync on save. Migrations are publish-only: `php artisan vendor:publish --tag=bri-payments-migrations` then `php artisan migrate`. Rows written by the old code between migrate and deploy keep a NULL `bri_va_number_clean`; re-run the backfill after deploy (idempotent): `UPDATE bri_va_payment_logs SET bri_va_number_clean = REPLACE(bri_va_number, ' ', '') WHERE bri_va_number IS NOT NULL AND bri_va_number_clean IS NULL;`
- `BriException` base exception (extends `RuntimeException`) with `BriApiException` and `BriConfigException`.

### Changed
- `bri.base_url` (`BRI_BASE_URL`) no longer defaults to the sandbox host; calling the API without it throws `BriConfigException`. Tenant configs without `base_url` fall back to `bri.base_url` instead of the sandbox host.
- API and configuration errors throw `BriApiException` / `BriConfigException` (and lookup misses `BriException`) instead of `RuntimeException` / `Exception`; messages unchanged.

## [2.0.1] - 2026-12-25

### Fixed
- QRIS amount normalisation rounds half-up to 2 places with bcmath instead of `number_format((float) ...)`, so values like `1.005`, long fractions and large amounts are exact. Output for normal input is unchanged (`10000` → `10000.00`).
- QRIS amounts that are negative, zero (after rounding) or not plain decimals (e.g. exponent notation) are rejected with `InvalidArgumentException`.

## [2.0.0] - 2026-12-25

### Security
- BRIVA notify reads the paid amount only from `additionalInfo.paymentAmount` (BRI spec); `paidAmount`/`totalAmount` are no longer accepted.
- Removed the public `bri/get-signature-auth` route that signed arbitrary input with the merchant private key.
- `bri/get-signature` helper is now opt-in (`bri.signature_helper.enabled`, default `false`).
- QRIS and BRIVA notifications are verified with the SNAP HMAC signature over method, path, token,
  body hash and timestamp, with a timestamp freshness window, before any side effect; invalid requests
  get `401` and fire no event.
- B2B token requests must carry a fresh timestamp; issued tokens are stored hashed.
- Tenant notification routes check the B2B token's client belongs to the route tenant; single-tenant routes
  reject tenant tokens and only match bills without a tenant.
- Signature body hash is computed over the raw request bytes first (padding normalization only as fallback).
- QRIS notifications without `latestTransactionStatus` are not treated as paid.
- The client secret is no longer merged into request input (and therefore event payloads); event headers
  drop the bearer token.

### Added
- `bri_payment_notifications` table: notifications are idempotent per channel + tenant + BRI reference.
- Amount check (bcmath; JSON numbers normalized exactly, invalid amounts → 400) against the stored QRIS/VA log; the log is marked `PAID` and the event fires once, after commit.
- Testbench/PHPUnit suite and GitHub Actions CI.
- Single-tenant B2B token route `bri/snap/v1.0/access-token/b2b`.

### Fixed
- Models no longer read `env('DB_CONNECTION')` (null under config cache, ignored runtime/tenancy switches); new `bri.connection` (`BRI_DB_CONNECTION`, default = app default connection), also used by the B2B token tables.
- BRIVA customer numbers allocated atomically (no duplicates under concurrency; `PENDING` numbers are not reused).
- `BriConfig::for(null)` (single-tenant) no longer throws.
- `BrivaSnapClient::deleteVa()` used an undefined variable.
- Config file emitted a stray newline before `<?php`.
- Outbound HTTP connect timeout (10s).

### Changed
- Requires PHP `^8.2`, Laravel 12 or 13 (Laravel 10/11 dropped: security advisories).
