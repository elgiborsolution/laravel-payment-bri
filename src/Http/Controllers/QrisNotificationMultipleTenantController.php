<?php

namespace ESolution\BriPayments\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QrisNotificationMultipleTenantController extends QrisNotificationController
{
    /**
     * Receive a QRIS MPM payment notification from BRI for a tenant.
     *
     * Same body, validation and settlement as `POST bri/qris/notify`, scoped to `{tenant}` (client and bill
     * must belong to it). Requires the B2B access token from `POST bri/snap/v1.0/access-token/b2b` as `Authorization: Bearer <token>` (`auth.b2b` middleware). `X-SIGNATURE` = base64(HMAC-SHA512(client secret, `METHOD:path:token:sha256(body):X-TIMESTAMP`)).
     */
    #[HeaderParameter('X-TIMESTAMP', 'ISO 8601 timestamp used in the signature; must be within the freshness window.', required: true)]
    #[BodyParameter('originalReferenceNo', 'BRI transaction reference (idempotency key).', required: true, type: 'string')]
    #[BodyParameter('originalPartnerReferenceNo', 'Merchant reference of the stored QRIS bill.', required: true, type: 'string')]
    #[BodyParameter('latestTransactionStatus', '`00` = paid; 01-07 other statuses.', type: 'string')]
    #[BodyParameter('amount', 'Paid amount: `{value, currency}`.', required: true, type: 'array{value: string, currency: string}')]
    #[BodyParameter('additionalInfo', 'Echoed back in the reply.', type: 'array<string, mixed>')]
    #[Response(200, 'Accepted. Also returned for an exact repeat (no-op). Error replies (400/401/404) use the same shape with SNAP error codes.', type: 'array{responseCode: string, responseMessage: string, additionalInfo: array<string, mixed>}')]
    public function handle(Request $request, ?string $tenant = null): JsonResponse
    {
        return parent::handle($request, (string) $tenant);
    }
}
