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
        if ($tenant !== null && $client && (string) ($client['tenant_id'] ?? '') !== $tenant) {
            return false;
        }

        $secret = (string) ($client['client_secret'] ?? (BriConfig::for($tenant)['common']['client_secret'] ?? ''));
        if ($secret === '') {
            return false;
        }

        $token = trim(str_replace('Bearer ', '', (string) $request->header('Authorization', '')));
        $path = $request->getPathInfo();
        $pos = strpos($path, '/snap/');
        $sig = new SnapSignature(['common' => []]);

        // BRI signs either the full path or the path starting at /snap/ (when mounted under a prefix).
        foreach (array_unique([$path, $pos !== false ? substr($path, $pos) : $path]) as $candidate) {
            $expected = $sig->generateSignature($candidate, $request->getMethod(), $token, $secret, $request->getContent(), $timestamp);
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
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
     */
    public static function settle(string $channel, string $reference, ?string $tenant, Builder $billQuery, mixed $paidAmount, array $payload): string
    {
        $connection = (new BriPaymentNotification())->getConnection();
        $connection->beginTransaction();

        try {
            $status = self::settleInTransaction($channel, $reference, $tenant, $billQuery, $paidAmount, $payload);
            in_array($status, [self::PROCESSED, self::DUPLICATE], true) ? $connection->commit() : $connection->rollBack();

            return $status;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private static function settleInTransaction(string $channel, string $reference, ?string $tenant, Builder $billQuery, mixed $paidAmount, array $payload): string
    {
        $inserted = BriPaymentNotification::query()->insertOrIgnore([
            'channel' => $channel,
            'reference' => $reference,
            'tenant_id' => (string) $tenant,
            'payload' => json_encode($payload),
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

        $bill->update(['status' => 'PAID', 'paid_at' => now(), 'callback_payload' => $payload]);

        return self::PROCESSED;
    }

    public static function sameAmount(mixed $paid, mixed $billed): bool
    {
        $re = '/^\d+(\.\d+)?$/';
        $paid = is_string($paid) || is_int($paid) ? (string) $paid : '';
        $billed = (string) $billed;

        return preg_match($re, $paid) && preg_match($re, $billed) && bccomp($paid, $billed, 2) === 0;
    }
}
