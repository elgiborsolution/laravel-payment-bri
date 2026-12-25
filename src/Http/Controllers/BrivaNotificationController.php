<?php

namespace ESolution\BriPayments\Http\Controllers;

use ESolution\BriPayments\Events\BrivaPaymentNotified;
use ESolution\BriPayments\Events\BrivaPaymentTenantNotified;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

class BrivaNotificationController extends SnapNotificationController
{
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
        $reference = (string) ($payload['paymentRequestId'] ?? $request->header('X-EXTERNAL-ID', ''));

        $bill = BriVaPaymentLog::query()
            ->whereRaw("REPLACE(bri_va_number, ' ', '') = ?", [$va])
            ->whereIn('status', ['PENDING', 'WAITING_PAYMENT', 'PAID'])
            ->orderByDesc('id');
        SnapNotification::scopeTenant($bill, $tenant);

        $dispatch = fn () => Event::dispatch($tenant === null
            ? new BrivaPaymentNotified($payload, $this->safeHeaders($request), true)
            : new BrivaPaymentTenantNotified($payload, $this->safeHeaders($request), true, $tenant));

        return $this->settleAndDispatch('briva', $reference, $tenant, $bill, $amount, $payload, $dispatch);
    }
}
