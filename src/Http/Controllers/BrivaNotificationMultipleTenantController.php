<?php

namespace ESolution\BriPayments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrivaNotificationMultipleTenantController extends BrivaNotificationController
{
    public function handle(Request $request, ?string $tenant = null): JsonResponse
    {
        return parent::handle($request, (string) $tenant);
    }
}
