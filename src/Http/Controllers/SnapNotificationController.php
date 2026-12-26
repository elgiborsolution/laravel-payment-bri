<?php

namespace ESolution\BriPayments\Http\Controllers;

use ElgiborSolution\Support\Payments\Amount;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

abstract class SnapNotificationController extends Controller
{
    /** SNAP service code used in responseCode (e.g. 52 = QRIS notify, 34 = VA notify). */
    abstract protected function serviceCode(): string;

    protected function reply(int $http, string $case, string $message, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'responseCode' => $http . $this->serviceCode() . $case,
            'responseMessage' => $message,
        ], $extra), $http);
    }

    protected function unauthorized(): JsonResponse
    {
        return $this->reply(401, '00', 'Unauthorized. Signature invalid or expired.');
    }

    /**
     * Settle the payment and dispatch the event only for a first, correct payment.
     * $dispatch receives bool $billVerified (false = no stored bill, require_stored_bill=false, no amount check).
     */
    protected function settleAndDispatch(string $channel, string $reference, ?string $tenant, Builder $bill, mixed $amount, array $payload, callable $dispatch, array $okExtra = []): JsonResponse
    {
        if ($reference === '') {
            return $this->reply(400, '02', 'Invalid Mandatory Field reference');
        }
        if (! self::isAmount($amount)) {
            if (($money = SnapNotification::money($amount)) !== null) { // a valid decimal, but finer than 2 decimals
                Log::warning('[BRI Payment] paid amount has more than 2 decimals, rejected with 400', ['channel' => $channel, 'reference' => $reference, 'amount' => $money]);
            }

            return $this->reply(400, '01', 'Invalid Field Format amount');
        }

        $status = SnapNotification::settle($channel, $reference, $tenant, $bill, $amount, $payload, $billVerified);

        return match ($status) {
            SnapNotification::NOT_FOUND => $this->reply(404, '12', 'Invalid Bill/Virtual Account'),
            SnapNotification::AMOUNT_MISMATCH => $this->reply(404, '13', 'Invalid Amount'),
            default => (function () use ($status, $dispatch, $okExtra, $billVerified) {
                if ($status === SnapNotification::PROCESSED) {
                    $dispatch($billVerified);
                }

                return $this->reply(200, '00', 'Successful', $okExtra);
            })(),
        };
    }

    /** A decimal SnapNotification::money() accepts and PaymentReceived can carry (no non-zero digit past 2 decimals). */
    private static function isAmount(mixed $amount): bool
    {
        $money = SnapNotification::money($amount);
        try {
            return $money !== null && Amount::normalize($money) !== '';
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** Headers handed to listeners; the bearer token is never passed on. */
    protected function safeHeaders(Request $request): array
    {
        return [
            'X-SIGNATURE' => $request->header('X-SIGNATURE'),
            'X-TIMESTAMP' => $request->header('X-TIMESTAMP'),
            'X-PARTNER-ID' => $request->header('X-PARTNER-ID'),
            'X-EXTERNAL-ID' => $request->header('X-EXTERNAL-ID'),
        ];
    }
}
