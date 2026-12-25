# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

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
