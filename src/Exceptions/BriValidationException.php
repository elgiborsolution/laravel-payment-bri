<?php

namespace ESolution\BriPayments\Exceptions;

/** Invalid client input (VA number, amount, date, status...), thrown before anything is sent to BRI. */
class BriValidationException extends BriException
{
}
