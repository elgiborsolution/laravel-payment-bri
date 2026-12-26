# Upgrade guide

## From 4.0 to 4.1

No breaking changes. New payloads are stored without `additionalInfo.passApp`. Rows stored by 4.0 and earlier may
still contain it; remove it once with the opt-in command (run it per connection that holds `bri_*` tables, e.g. with
`BRI_DB_CONNECTION` set; safe to re-run):

```bash
php artisan bri:scrub-secrets --dry-run   # counts rows per table
php artisan bri:scrub-secrets             # --chunk=500 by default
```

## From 3.x to 4.0

Requires PHP ^8.3, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed automatically).

Customized removed keys throw `LegacyConfigException` until they are moved: on HTTP requests, in queue workers,
scheduled commands, `route:cache`/`optimize`/`config:cache` and `migrate`. Only maintenance commands
(`package:discover`, `vendor:publish`, `config:clear`, `cache:clear`, `optimize:clear`, `route:clear`, `about`,
`list`, `help`, `bri:install`) warn instead, so you can fix the config. Untouched values from a 3.x published config
(same as the 3.x defaults) are ignored.

### Config: routes

The six endpoint arrays and the signature-helper block moved into one `routes` block. Same URLs, route names and
middleware with the defaults (`auth.b2b` is now always appended in code to the notify and signature-helper routes and
can no longer be removed by config).

```diff
- 'signature_helper' => [
-     'enabled' => (bool) env('BRI_SIGNATURE_HELPER', false),
-     'middleware' => ['api', 'auth.b2b'],
- ],
+ 'routes' => [
+     'enabled' => true,
+     'prefix' => '',
+     'webhook_middleware' => ['api'],
+     'endpoints' => [
+         'briva_token' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/access-token/b2b'],
+         'briva_token_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/access-token/b2b'],
+         'briva_notify' => ['enabled' => true, 'uri' => 'bri/snap/v1.0/transfer-va/notify-payment-intrabank'],
+         'briva_notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.0/transfer-va/notify-payment-intrabank'],
+         'qris_notify' => ['enabled' => true, 'uri' => 'bri/qris/notify'],
+         'qris_notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify'],
+         'signature_helper' => ['enabled' => (bool) env('BRI_SIGNATURE_HELPER', false), 'uri' => 'bri/get-signature', 'tenant_uri' => 'bri/{tenant}/get-signature'],
+     ],
+ ],
  'qris' => [
      ...
-     'private_key_path' => env('BRI_SNAP_PRIVATE_KEY_PATH'),
-     'notify' => ['enabled' => true, 'uri' => 'bri/qris/notify', 'middleware' => ['api', 'auth.b2b']],
-     'notify_tenant' => ['enabled' => true, 'uri' => 'bri/{tenant}/snap/v1.1/qr/qr-mpm-notify', 'middleware' => ['api', 'auth.b2b']],
  ],
  'briva' => [
      ...
-     'notify_auth' => [...], 'notify_tenant_auth' => [...], 'notify' => [...], 'notify_tenant' => [...],
  ],
```

| 3.x key | 4.0 key |
|---|---|
| `briva.notify_auth` | `routes.endpoints.briva_token` |
| `briva.notify_tenant_auth` | `routes.endpoints.briva_token_tenant` |
| `briva.notify` | `routes.endpoints.briva_notify` |
| `briva.notify_tenant` | `routes.endpoints.briva_notify_tenant` |
| `qris.notify` | `routes.endpoints.qris_notify` |
| `qris.notify_tenant` | `routes.endpoints.qris_notify_tenant` |
| `signature_helper.enabled` / `.middleware` | `routes.endpoints.signature_helper.enabled` (still `BRI_SIGNATURE_HELPER`) / `routes.webhook_middleware` (+ `auth.b2b`) |
| per-endpoint `middleware` | `routes.webhook_middleware` (shared) |

`qris.private_key_path` and the env var `BRI_SNAP_PRIVATE_KEY_PATH` were never read and are removed: the outbound
SNAP private key is `bri.common.private_key` / `bri.common.private_key_path` or `bri_clients.private_key`. Remove the
env var (it throws while set). A published `routes` array without `prefix` throws `LegacyConfigException`.

### Publish tags

The deprecated aliases are gone:

```diff
-php artisan vendor:publish --tag=bri-payments-config
-php artisan vendor:publish --tag=bri-payments-migrations
+php artisan bri:install    # or --tag=bri-config / --tag=bri-migrations
```

### Events

String/class listeners on removed events stop firing (Laravel matches by class and interface).

```diff
-Event::listen(BrivaPaymentNotified::class, ...);        // single tenant
-Event::listen(BrivaPaymentTenantNotified::class, ...);  // $event->tenant
+Event::listen(BrivaPaymentPaid::class, ...);            // both routes; $event->tenant null on single-tenant

-Event::listen(QrisPaymentTenantNotified::class, ...);
+Event::listen(QrisPaymentNotified::class, ...);         // both routes; $event->tenant
```

- `BrivaPaymentPaid($payload, $headers, $reference, ?$tenant, $billVerified)` and `QrisPaymentPaid` implement
  `ElgiborSolution\Support\Payments\PaymentReceived` (plain values captured when the event is built; all
  properties are now `readonly`). One listener covers every bank:

  ```diff
  -Event::listen(QrisPaymentPaid::class, fn ($e) => post_journal($e->payload['originalReferenceNo'], $e->payload['amount']['value']));
  +Event::listen(PaymentReceived::class, fn (PaymentReceived $p) => post_journal($p->idempotencyKey(), $p->amount()));
  ```

  `reference()`: BRIVA `"{virtualAccountNo without spaces}:{paymentRequestId or X-EXTERNAL-ID}"`, QRIS
  `originalReferenceNo` (the notifications' idempotency references). `amount()` comes from
  `additionalInfo.paymentAmount` (BRIVA) / `amount.value` (QRIS). `tenant()` is null for `''`/`'default'`
  (the `$tenant` property keeps the raw route value). `verified()` = `$billVerified`.
- `$payload` of `BrivaPaymentPaid`, `QrisPaymentPaid` and `QrisPaymentNotified` (and `raw()`) no longer contains
  `additionalInfo.passApp`, so queued listeners never persist it in the jobs table / Redis. A listener that read
  it must stop doing so; every other field is unchanged.
- `$validSignature` (always `true`) is removed from every event.

### Notifications

A paid amount with a non-zero digit past two decimals (e.g. `10000.001`) is answered `400` (`Invalid Field Format
amount`) instead of being matched at two decimals. Every other callback response is byte-identical to 3.4.

### Exceptions

- Invalid client input in `BrivaSnapClient` (VA prefix, timestamp, status, report date) and
  `QrisMultiTenantClient` (amount) throws `BriValidationException` (a `BriException`) instead of
  `InvalidArgumentException`.
- Connection errors and timeouts of outbound calls throw `BriApiException` (previous = Laravel's
  `ConnectionException`) instead of the raw `ConnectionException`.

```diff
-} catch (\InvalidArgumentException|\Illuminate\Http\Client\ConnectionException $e) {
+} catch (\ESolution\BriPayments\Exceptions\BriException $e) {
```

### Commands

New `php artisan bri:install` publishes `bri-config` and `bri-migrations` (existing files kept unless `--force`).

## From 3.1 to 3.2

- QRIS listeners: move from `QrisPaymentNotified` / `QrisPaymentTenantNotified` to `QrisPaymentPaid`, or guard
  the old listener with `if (! $event->isPaid()) return;`. The old events still fire for non-success
  statuses (unchanged), so a listener that treats them as "paid" can mark an unpaid order paid.
- Create migrations no longer drop their table before creating it; re-publishing / re-running them no longer
  wipes `bri_clients` / `bri_access_tokens`. Re-publish to get the safe versions:
  `php artisan vendor:publish --tag=bri-migrations --force` (overwrites local edits to those files; already-run migrations are not executed again).

## From 2.x to 3.0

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

## From 1.x to 2.0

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
