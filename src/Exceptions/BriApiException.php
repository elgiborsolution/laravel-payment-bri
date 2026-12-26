<?php

namespace ESolution\BriPayments\Exceptions;

/**
 * BRI API call failed or returned an unusable response; also connection errors and timeouts (previous =
 * Laravel's ConnectionException: the request may have reached BRI, check the status before resending).
 */
class BriApiException extends BriException
{
}
