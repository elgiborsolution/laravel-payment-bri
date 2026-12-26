<?php

namespace ESolution\BriPayments\Http\Controllers;

use ESolution\BriPayments\Events\BrivaPaymentNotified;
use ESolution\BriPayments\Events\BrivaPaymentTenantNotified;
use ESolution\BriPayments\Models\BriPaymentNotification;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\SnapNotification;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

class BrivaNotificationController extends SnapNotificationController
{
    protected function serviceCode(): string
    {
        return '34';
    }

    /**
     * Receive a BRIVA payment notification from BRI.
     *
     * Settles the stored VA bill (matched by `virtualAccountNo`, amount checked against
     * `additionalInfo.paymentAmount`) and fires the BRIVA event once per `virtualAccountNo` + `paymentRequestId`.
     * Requires the B2B access token from `POST bri/snap/v1.0/access-token/b2b` as `Authorization: Bearer <token>` (`auth.b2b` middleware). `X-SIGNATURE` = base64(HMAC-SHA512(client secret, `METHOD:path:token:sha256(body):X-TIMESTAMP`)).
     */
    #[HeaderParameter('X-TIMESTAMP', 'ISO 8601 timestamp used in the signature; must be within the freshness window.', required: true)]
    #[HeaderParameter('X-EXTERNAL-ID', 'Used as the idempotency id when `paymentRequestId` is absent.')]
    #[BodyParameter('virtualAccountNo', 'Paid virtual account number (spaces ignored).', required: true, type: 'string')]
    #[BodyParameter('paymentRequestId', 'BRI payment request id (idempotency key with the VA).', type: 'string')]
    #[BodyParameter('additionalInfo', 'Must contain `paymentAmount`, the paid amount.', required: true, type: 'array{paymentAmount: string}')]
    #[Response(200, 'Accepted. Also returned for an exact repeat (no-op). Error replies (400/401/404) use the same shape with SNAP error codes.', type: 'array{responseCode: string, responseMessage: string}')]
    public function handle(Request $request, ?string $tenant = null): JsonResponse
    {
        if (! SnapNotification::verify($request, $tenant)) {
            return $this->unauthorized();
        }

        $payload = $request->all();
        $va = str_replace(' ', '', (string) ($payload['virtualAccountNo'] ?? ''));
        if ($va === '') {
            return $this->reply(400, '02', 'Invalid Mandatory Field virtualAccountNo');
        }

        // BRI notify-payment-intrabank spec: the paid amount is additionalInfo.paymentAmount (M). There is no
        // paidAmount/totalAmount/status field; totalAmount elsewhere is the billed amount, never accept it as payment.
        $amount = data_get($payload, 'additionalInfo.paymentAmount');
        // Idempotency key = VA + paymentRequestId: an exact repeat is a no-op; a new request on a VA reopened by updateVa is a new payment.
        $requestId = (string) ($payload['paymentRequestId'] ?? $request->header('X-EXTERNAL-ID', ''));
        $reference = $requestId === '' ? '' : $va . ':' . $requestId;

        $bill = BriVaPaymentLog::query()
            ->where('bri_va_number_clean', $va)
            ->whereIn('status', ['PENDING', 'WAITING_PAYMENT', 'PAID'])
            ->orderByDesc('id');
        SnapNotification::scopeTenant($bill, $tenant);

        $dispatch = fn () => Event::dispatch($tenant === null
            ? new BrivaPaymentNotified($payload, $this->safeHeaders($request), true)
            : new BrivaPaymentTenantNotified($payload, $this->safeHeaders($request), true, $tenant));

        // shortcut: rows before 3.0.0 were keyed by paymentRequestId alone; treat their retries as duplicates. Remove in 4.0.
        if ($requestId !== '' && BriPaymentNotification::query()->where(['channel' => 'briva', 'tenant_id' => (string) $tenant, 'reference' => $requestId])->exists()) {
            return $this->reply(200, '00', 'Successful');
        }

        return $this->settleAndDispatch('briva', $reference, $tenant, $bill, $amount, $payload, $dispatch);
    }
}
