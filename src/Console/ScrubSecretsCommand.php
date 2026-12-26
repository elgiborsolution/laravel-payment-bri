<?php

namespace ESolution\BriPayments\Console;

use ESolution\BriPayments\Models\BriPaymentNotification;
use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Opt-in clean-up of rows stored before 4.1.0: removes additionalInfo.passApp from the stored payload columns.
 * Idempotent; reads raw column values (no casts) and keeps each value's stored shape.
 */
class ScrubSecretsCommand extends Command
{
    protected $signature = 'bri:scrub-secrets
        {--dry-run : Only count the rows that would change}
        {--chunk=500 : Rows per chunk}';

    protected $description = 'Remove additionalInfo.passApp from BRI payloads already stored in the database';

    /** @var array<class-string<Model>, list<string>> */
    private const COLUMNS = [
        BriPaymentNotification::class => ['payload'],
        BriVaPaymentLog::class => ['request_payload', 'response_payload', 'callback_payload'],
        BriQrisPaymentLog::class => ['request_payload', 'response_payload', 'callback_payload'],
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(1, (int) $this->option('chunk'));

        foreach (self::COLUMNS as $model => $columns) {
            $instance = new $model;
            $table = $instance->getTable();
            $db = $instance->getConnection();
            if (! Schema::connection($instance->getConnectionName())->hasTable($table)) {
                $this->line("{$table}: missing, skipped");

                continue;
            }

            $changed = 0;
            $db->table($table)->select(['id', ...$columns])
                ->chunkById($chunk, function ($rows) use ($db, $table, $columns, $dryRun, &$changed) {
                    foreach ($rows as $row) {
                        $updates = [];
                        foreach ($columns as $column) {
                            $clean = self::scrub($row->{$column});
                            if ($clean !== null) {
                                $updates[$column] = $clean;
                            }
                        }
                        if ($updates !== []) {
                            $changed++;
                            if (! $dryRun) {
                                $db->table($table)->where('id', $row->id)->update($updates);
                            }
                        }
                    }
                });

            $this->line(sprintf('%s: %d row(s) %s', $table, $changed, $dryRun ? 'would be scrubbed' : 'scrubbed'));
        }

        return self::SUCCESS;
    }

    /** The column value without passApp, or null when it has none. Handles the JSON-encoded-string shape of request_payload. */
    private static function scrub(?string $stored): ?string
    {
        if ($stored === null || ! str_contains($stored, 'passApp')) {
            return null;
        }

        $value = json_decode($stored, true);
        $nested = is_string($value);
        if ($nested) {
            $value = json_decode($value, true);
        }
        if (! is_array($value)) {
            return null;
        }

        $clean = SnapNotification::withoutSecrets($value);
        if ($clean === $value) {
            return null;
        }

        $json = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $nested ? json_encode($json) : $json;
    }
}
