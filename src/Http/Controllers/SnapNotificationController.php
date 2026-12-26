<?php

namespace ESolution\BriPayments\Http\Controllers;

use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

abstract class SnapNotificationController extends Controller
{
    /** SNAP service code used in responseCode (e.g. 52 = QRIS notify, 34 = VA notify). */
    abstract protected function serviceCode(): string;

    /** True when one bill can legitimately be paid more than once (reusable VA); see SnapNotification::settle. */
    protected bool $reusableBill = false;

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
     */
    protected function settleAndDispatch(string $channel, string $reference, ?string $tenant, Builder $bill, mixed $amount, array $payload, callable $dispatch, array $okExtra = []): JsonResponse
    {
        if ($reference === '') {
            return $this->reply(400, '02', 'Invalid Mandatory Field reference');
        }
        if (SnapNotification::money($amount) === null) {
            return $this->reply(400, '01', 'Invalid Field Format amount');
        }

        $status = SnapNotification::settle($channel, $reference, $tenant, $bill, $amount, $payload, $this->reusableBill);

        return match ($status) {
            SnapNotification::NOT_FOUND => $this->reply(404, '12', 'Invalid Bill/Virtual Account'),
            SnapNotification::AMOUNT_MISMATCH => $this->reply(404, '13', 'Invalid Amount'),
            default => (function () use ($status, $dispatch, $okExtra) {
                if ($status === SnapNotification::PROCESSED) {
                    $dispatch();
                }

                return $this->reply(200, '00', 'Successful', $okExtra);
            })(),
        };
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
