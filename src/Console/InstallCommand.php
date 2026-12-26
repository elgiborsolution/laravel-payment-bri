<?php

namespace ESolution\BriPayments\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'bri:install {--force : Overwrite already published files}';

    protected $description = 'Publish the BRI config and migrations and print the next setup steps';

    public function handle(): int
    {
        // bri-migrations publishes fixed file names, so existing copies are kept unless --force.
        $this->publishTags(['bri-config', 'bri-migrations']);
        $this->nextSteps([
            'php artisan migrate (under tenancy: php artisan migrate --database=<central> and set BRI_DB_CONNECTION; bri_* tables live on the central connection)',
            'Set BRI_BASE_URL, BRI_CLIENT_ID, BRI_CLIENT_SECRET, BRI_SNAP_PARTNER_ID, BRI_SNAP_MERCHANT_ID, BRI_SNAP_TERMINAL_ID, BRI_BRIVA_* in .env',
            'Insert a bri_clients row per BRI client (client_id, client_secret, public keys; tenant_id for tenant routes)',
            'Listen to ElgiborSolution\\Support\\Payments\\PaymentReceived (or BrivaPaymentPaid / QrisPaymentPaid) to mark invoices paid',
        ]);

        return self::SUCCESS;
    }
}
