<?php

namespace ESolution\BriPayments\Events\Concerns;

use DateTimeImmutable;
use ElgiborSolution\Support\Payments\Amount;
use ElgiborSolution\Support\Payments\DerivesIdempotencyKey;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Support\Arr;

/**
 * PaymentReceived for BRI paid events: plain values captured in the constructor (fired right after the
 * idempotency row committed), so queued listeners never re-read models.
 */
trait SnapshotsPayment
{
    use DerivesIdempotencyKey;

    public function provider(): string
    {
        return 'bri';
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function reference(): string
    {
        return $this->reference;
    }

    public function amount(): string
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function verified(): bool
    {
        return $this->billVerified;
    }

    public function paidAt(): DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function tenant(): ?string
    {
        return SnapNotification::isSingleTenant($this->tenant) ? null : $this->tenant;
    }

    /** The verified payload minus additionalInfo.passApp (a BRI credential); raw() carries no secrets. */
    public function raw(): array
    {
        return Arr::except($this->payload, 'additionalInfo.passApp');
    }

    /** Validated by the controller (SnapNotification::money + Amount::normalize) before settling. */
    private static function normalizeAmount(mixed $value): string
    {
        return Amount::normalize((string) SnapNotification::money($value));
    }

    /** Provider time when present and parseable, else now (settle time). */
    private static function time(mixed $value): DateTimeImmutable
    {
        if (is_string($value) && $value !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (\Exception) {
            }
        }

        return new DateTimeImmutable;
    }
}
