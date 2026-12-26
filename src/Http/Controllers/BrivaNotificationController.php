<?php

namespace ESolution\BriPayments\Http\Controllers;

use ESolution\BriPayments\Events\BrivaPaymentNotified;
use ESolution\BriPayments\Events\BrivaPaymentTenantNotified;
use ESolution\BriPayments\Models\BriPaymentNotification;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

class BrivaNotificationController extends SnapNotificationController
{
    // A VA can be reused (updateVa reopens it), so each paymentRequestId is its own payment.
    protected bool $reusableBill = true;

    protected function serviceCode(): string
    {
        return '34';
    }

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
        // Idempotency key = VA + paymentRequestId: a repeat of the same request is a no-op, a new request on the VA is a new payment.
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

        // shortcut: rows before 2.1.0 were keyed by paymentRequestId alone; treat their retries as duplicates. Remove in 3.0.
        if ($requestId !== '' && BriPaymentNotification::query()->where(['channel' => 'briva', 'tenant_id' => (string) $tenant, 'reference' => $requestId])->exists()) {
            return $this->reply(200, '00', 'Successful');
        }

        return $this->settleAndDispatch('briva', $reference, $tenant, $bill, $amount, $payload, $dispatch);
    }
}
