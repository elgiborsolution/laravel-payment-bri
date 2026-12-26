# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [3.0.0] - 2026-12-26

### Breaking
- `BRI_BASE_URL` must now be set explicitly (no sandbox default).
- A `PAID` BRIVA bill can fire `BrivaPaymentNotified` again for a new `paymentRequestId` (reused VA). Listeners that post journals or mark invoices must deduplicate on `payload.paymentRequestId`, not on the bill/VA.
- Exception classes changed (see Changed); code catching `RuntimeException` still works.

### Fixed
- BRIVA notifications: idempotency is keyed on VA + `paymentRequestId`. A repeat of the same request is answered successfully with no side effects; a new `paymentRequestId` on a reused VA whose bill is already `PAID` is now processed (amount checked, bill updated, event fired) instead of being answered as a duplicate and never recorded. Retries of notifications stored by 2.0.x (keyed by `paymentRequestId` only) are still treated as duplicates.
- BRIVA lookups no longer use `REPLACE(bri_va_number, ...)` in `WHERE` (full table scan); they match the new indexed `bri_va_number_clean` column by equality.

### Added
- Migration adding `bri_va_payment_logs.bri_va_number_clean` (indexed) with backfill; the model keeps it in sync on save.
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
