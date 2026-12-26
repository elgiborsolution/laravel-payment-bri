<?php

namespace ESolution\BriPayments\Support;

use Carbon\Carbon;
use ESolution\BriPayments\Models\BriPaymentNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Verifies and settles inbound BRI SNAP notifications (QRIS / BRIVA).
 */
class SnapNotification
{
    public const PROCESSED = 'processed';
    public const DUPLICATE = 'duplicate';
    public const NOT_FOUND = 'not_found';
    public const AMOUNT_MISMATCH = 'amount_mismatch';

    /**
     * SNAP symmetric signature: X-SIGNATURE = base64(HMAC-SHA512(clientSecret,
     * METHOD:path:accessToken:sha256(minify(body)):X-TIMESTAMP)), plus a freshness window.
     */
    public static function verify(Request $request, ?string $tenant): bool
    {
        $timestamp = (string) $request->header('X-TIMESTAMP', '');
        $signature = (string) $request->header('X-SIGNATURE', '');
        if ($signature === '' || ! self::isFresh($timestamp)) {
            return false;
        }

        // Client resolved from the B2B access token by the auth.b2b middleware.
        $client = (array) $request->attributes->get('bri_client', []);
        if ($client && ! self::sameTenant($client['tenant_id'] ?? null, $tenant)) {
            return false;
        }

        $secret = (string) ($client['client_secret'] ?? (BriConfig::for($tenant)['common']['client_secret'] ?? ''));
        if ($secret === '') {
            return false;
        }

        $token = trim(str_replace('Bearer ', '', (string) $request->header('Authorization', '')));
        $path = $request->getPathInfo();
        $pos = strpos($path, '/snap/');
        $raw = $request->getContent();
        $method = strtoupper($request->getMethod());
        $sig = new SnapSignature(['common' => []]);

        // Body hash candidates, most faithful first: the raw bytes BRI sent, the plain minified JSON,
        // then the legacy normalization (3-space padded partnerServiceId/virtualAccountNo).
        $decoded = json_decode($raw, true);
        $bodyHashes = [$raw === '' ? '' : hash('sha256', $raw)];
        if (is_array($decoded)) {
            $bodyHashes[] = hash('sha256', json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        // BRI signs either the full path or the path starting at /snap/ (when mounted under a prefix).
        foreach (array_unique([$path, $pos !== false ? substr($path, $pos) : $path]) as $candidate) {
            foreach (array_unique($bodyHashes) as $bodyHash) {
                $expected = base64_encode(hash_hmac('sha512', "{$method}:{$candidate}:{$token}:{$bodyHash}:{$timestamp}", $secret, true));
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
            if (hash_equals($sig->generateSignature($candidate, $method, $token, $secret, $raw, $timestamp), $signature)) {
                return true;
            }
        }

        return false;
    }

    /** Single-tenant routes (tenant null) accept only clients/bills without a tenant ('' / null / 'default'). */
    /** The notification payload as handed to events (and serialized with queued listeners): without additionalInfo.passApp. */
    public static function withoutSecrets(array $payload): array
    {
        return \Illuminate\Support\Arr::except($payload, 'additionalInfo.passApp');
    }

    public static function isSingleTenant(?string $tenant): bool
    {
        return in_array($tenant, [null, '', 'default'], true);
    }

    private static function sameTenant(?string $owner, ?string $tenant): bool
    {
        return $tenant === null ? self::isSingleTenant($owner) : (string) $owner === $tenant;
    }

    /** Scope a bill query to the route tenant (single-tenant → rows without a tenant). */
    public static function scopeTenant(Builder $query, ?string $tenant): Builder
    {
        return $tenant === null
            ? $query->where(fn ($q) => $q->whereNull('tenant_id')->orWhereIn('tenant_id', ['', 'default']))
            : $query->where('tenant_id', $tenant);
    }

    public static function isFresh(string $timestamp): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}:\d{2}|Z)$/', $timestamp)) {
            return false;
        }

        try {
            $ts = Carbon::parse($timestamp);
        } catch (\Throwable) {
            return false;
        }

        return abs(now()->getTimestamp() - $ts->getTimestamp()) <= (int) config('bri.signature_tolerance', 300);
    }

    /**
     * Idempotently settle a payment notification. Returns one of the class constants.
     * Only PROCESSED means "fire the paid event"; the caller does that after commit.
     * $reference is the idempotency key: a repeat is a DUPLICATE no-op. A PAID bill is also a DUPLICATE
     * (a reopened VA is reset to WAITING_PAYMENT by updateVa, so it is not PAID).
     * $billVerified is set true only when a stored bill was found, amount-matched and marked PAID
     * (false for PROCESSED without a stored bill under require_stored_bill=false).
     */
    public static function settle(string $channel, string $reference, ?string $tenant, Builder $billQuery, mixed $paidAmount, array $payload, ?bool &$billVerified = null): string
    {
        $billVerified = false;
        $connection = (new BriPaymentNotification())->getConnection();
        $connection->beginTransaction();

        try {
            $status = self::settleInTransaction($channel, $reference, $tenant, $billQuery, $paidAmount, $payload, $billVerified);
            in_array($status, [self::PROCESSED, self::DUPLICATE], true) ? $connection->commit() : $connection->rollBack();

            return $status;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private static function settleInTransaction(string $channel, string $reference, ?string $tenant, Builder $billQuery, mixed $paidAmount, array $payload, ?bool &$billVerified): string
    {
        $inserted = BriPaymentNotification::query()->insertOrIgnore([
            'channel' => $channel,
            'reference' => $reference,
            'tenant_id' => (string) $tenant,
            'payload' => json_encode(self::withoutSecrets($payload)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            return self::DUPLICATE;
        }

        $bill = $billQuery->lockForUpdate()->first();
        if (! $bill) {
            return config('bri.require_stored_bill', true) ? self::NOT_FOUND : self::PROCESSED;
        }

        if ($bill->status === 'PAID') {
            return self::DUPLICATE;
        }

        if (! self::sameAmount($paidAmount, $bill->amount)) {
            return self::AMOUNT_MISMATCH;
        }

        $bill->update(['status' => 'PAID', 'paid_at' => now(), 'callback_payload' => self::withoutSecrets($payload)]);
        $billVerified = true;

        return self::PROCESSED;
    }

    /**
     * Normalize an amount to a non-negative decimal string, or null if invalid.
     * JSON numbers arrive as int/float; floats are accepted only if exact at 2 decimals and < 1e13
     * (well within double precision), so no rounding ever happens silently.
     */
    public static function money(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value) || $value < 0 || $value >= 1e13 || round($value, 2) !== $value) { // money-lint: ignore exact-float check of a JSON number input (rejects any float that is not exact at 2 decimals)
                return null;
            }
            $value = number_format($value, 2, '.', ''); // money-lint: ignore exact float (checked above) to its decimal string
        }

        return is_string($value) && preg_match('/^\d+(\.\d+)?$/', $value) ? $value : null;
    }

    public static function sameAmount(mixed $paid, mixed $billed): bool
    {
        $paid = self::money($paid);
        $billed = self::money($billed);

        return $paid !== null && $billed !== null && bccomp($paid, $billed, 2) === 0;
    }
}
