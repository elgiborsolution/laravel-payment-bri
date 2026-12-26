<?php

namespace ESolution\BriPayments\Http\Controllers;

use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use ESolution\BriPayments\Events\QrisPaymentNotified;
use ESolution\BriPayments\Events\QrisPaymentPaid;
use ESolution\BriPayments\Events\QrisPaymentTenantNotified;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;

class QrisNotificationController extends SnapNotificationController
{
    protected function serviceCode(): string
    {
        return '52';
    }

    /**
     * Receive a QRIS MPM payment notification from BRI.
     *
     * Only `latestTransactionStatus` `00` settles the stored bill (matched by `originalPartnerReferenceNo`,
     * amount checked) and fires `QrisPaymentPaid` once; other statuses are forwarded as events only.
     * Requires the B2B access token from `POST bri/snap/v1.0/access-token/b2b` as `Authorization: Bearer <token>` (`auth.b2b` middleware). `X-SIGNATURE` = base64(HMAC-SHA512(client secret, `METHOD:path:token:sha256(body):X-TIMESTAMP`)).
     */
    #[HeaderParameter('X-TIMESTAMP', 'ISO 8601 timestamp used in the signature; must be within the freshness window.', required: true)]
    #[Response(200, 'Accepted. Also returned for an exact repeat (no-op). Error replies (400/401/404) use the same shape with SNAP error codes.', type: 'array{responseCode: string, responseMessage: string, additionalInfo: array<string, mixed>}')]
    public function handle(Request $request, ?string $tenant = null): JsonResponse
    {
        if (! SnapNotification::verify($request, $tenant)) {
            return $this->unauthorized();
        }

        $validator = Validator::make($request->all(), [
            'originalReferenceNo'         => ['required', 'string'],
            'originalPartnerReferenceNo'  => ['required', 'string'],
            'latestTransactionStatus'     => ['nullable', 'string', 'size:2', 'in:00,01,02,03,04,05,06,07'],
            'transactionStatusDesc'       => ['nullable', 'string'],
            'customerNumber'              => ['nullable', 'string'],
            'accountType'                 => ['nullable', 'string'],
            'destinationAccountName'      => ['nullable', 'string'],
            'amount'                      => ['required', 'array'],
            'amount.value'                => ['required', 'numeric', 'min:0'],
            'amount.currency'             => ['required', 'string', 'size:3'],
            'bankCode'                    => ['nullable', 'string'],
            'additionalInfo'              => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            $firstKey = array_key_first($validator->errors()->toArray());
            $required = isset(($validator->failed()[$firstKey] ?? [])['Required']);

            return $required
                ? $this->reply(400, '02', "Invalid Mandatory Field {$firstKey}")
                : $this->reply(400, '01', "Invalid Field Format {$firstKey}");
        }

        $payload = $request->all();
        $dispatch = fn () => Event::dispatch($tenant === null
            ? new QrisPaymentNotified($payload, $this->safeHeaders($request), true)
            : new QrisPaymentTenantNotified($payload, $this->safeHeaders($request), true, $tenant));
        $okExtra = ['additionalInfo' => $payload['additionalInfo'] ?? []];

        // Only an explicit '00' is a payment; other or missing statuses are forwarded, nothing is marked paid.
        if (($payload['latestTransactionStatus'] ?? null) !== '00') {
            $dispatch();

            return $this->reply(200, '00', 'Successful', $okExtra);
        }

        $bill = BriQrisPaymentLog::query()
            ->where('reff_id', $payload['originalPartnerReferenceNo'])
            ->orderByDesc('id');
        SnapNotification::scopeTenant($bill, $tenant);

        // Runs only for a first '00' payment. Paid goes first so a throwing legacy listener cannot suppress it.
        $paid = function (bool $billVerified) use ($dispatch, $payload, $request, $tenant) {
            Event::dispatch(new QrisPaymentPaid($payload, $this->safeHeaders($request), $tenant, $billVerified));
            $dispatch();
        };

        return $this->settleAndDispatch('qris', (string) $payload['originalReferenceNo'], $tenant, $bill, $payload['amount']['value'], $payload, $paid, $okExtra);
    }
}
