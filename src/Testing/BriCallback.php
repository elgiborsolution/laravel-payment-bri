<?php

namespace ESolution\BriPayments\Testing;

use ESolution\BriPayments\Models\BriQrisPaymentLog;
use ESolution\BriPayments\Models\BriVaPaymentLog;
use ESolution\BriPayments\Support\BriConfig;
use ESolution\BriPayments\Support\SnapNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds inbound BRI requests signed exactly as the package verifies them (needs BriFake::fake() first):
 * - token(): B2B access-token request, X-SIGNATURE = RSA-SHA256(X-CLIENT-KEY|X-TIMESTAMP) with the fake's key;
 * - brivaPaid()/qrisPaid(): notifications with X-SIGNATURE = base64(HMAC-SHA512(client secret,
 *   POST:path:token:sha256(body):X-TIMESTAMP)) and a B2B bearer token.
 * The route tenant follows the bill's tenant_id (null/''/'default' = single-tenant route).
 */
final class BriCallback
{
    private function __construct(private string $channel, private array $body, private ?string $tenant) {}

    public static function token(?string $tenant = null): self
    {
        return new self('token', ['grantType' => 'client_credentials'], $tenant);
    }

    /** BRIVA notify-payment-intrabank for $bill, paying its full amount. */
    public static function brivaPaid(BriVaPaymentLog $bill, array $overrides = []): self
    {
        $va = (string) $bill->bri_va_number;

        return (new self('briva', [
            'partnerServiceId' => substr($va, 0, strlen($va) - 13),
            'customerNo' => (string) ($bill->customer_no ?? substr($va, -13)),
            'virtualAccountNo' => $va,
            'paymentRequestId' => (string) Str::uuid(),
            'trxDateTime' => now()->format('Y-m-d\TH:i:sP'),
            'additionalInfo' => ['paymentAmount' => (string) $bill->amount],
        ], self::routeTenant($bill->tenant_id)))->with($overrides);
    }

    /** QRIS MPM notify for $bill with latestTransactionStatus 00 (override it for a non-paid status). */
    public static function qrisPaid(BriQrisPaymentLog $bill, array $overrides = []): self
    {
        return (new self('qris', [
            'originalReferenceNo' => (string) ($bill->bri_reference_no ?? random_int(100000000000, 999999999999)),
            'originalPartnerReferenceNo' => (string) $bill->reff_id,
            'latestTransactionStatus' => '00',
            'transactionStatusDesc' => 'Success',
            'amount' => ['value' => (string) $bill->amount, 'currency' => 'IDR'],
            'additionalInfo' => [],
        ], self::routeTenant($bill->tenant_id)))->with($overrides);
    }

    /** Merge fields into the body, e.g. ['additionalInfo' => ['paymentAmount' => '1.00']]. */
    public function with(array $overrides): self
    {
        $this->body = array_replace_recursive($this->body, $overrides);

        return $this;
    }

    /** Send to the tenant route ({tenant}) instead of the one derived from the bill. */
    public function tenant(?string $tenant): self
    {
        $this->tenant = $tenant;

        return $this;
    }

    public function body(): array
    {
        return $this->body;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: array<string, string>} [method, uri, raw JSON body, headers].
     * Notifications get a B2B token inserted straight into bri_access_tokens (send() requests one instead).
     */
    public function toRequest(): array
    {
        return $this->build($this->channel === 'token' ? null : $this->mintToken());
    }

    /**
     * Post via the test case; notifications first obtain a B2B token from the real access-token route.
     *
     * @param  object  $test  the running Laravel/Testbench TestCase
     * @return \Illuminate\Testing\TestResponse
     */
    public function send(object $test)
    {
        $token = null;
        if ($this->channel !== 'token') {
            $token = self::token($this->tenant)->send($test)->assertOk()->json('accessToken');
        }
        [$method, $uri, $raw, $headers] = $this->build($token);

        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
        }

        return $test->call($method, $uri, [], [], [], $server + ['HTTP_ACCEPT' => 'application/json'], $raw);
    }

    private function build(?string $token): array
    {
        $client = BriFake::client($this->tenant);
        $timestamp = now()->format('Y-m-d\TH:i:sP');
        $raw = json_encode($this->body, JSON_UNESCAPED_SLASHES);
        $path = trim((string) config('bri.routes.prefix'), '/') . '/' . ltrim((string) config($this->routeKey() . '.uri'), '/');
        $uri = '/' . ltrim(str_replace('{tenant}', (string) $this->tenant, $path), '/');

        if ($this->channel === 'token') {
            openssl_sign($client->client_id . '|' . $timestamp, $signature, config('bri.common.private_key'), OPENSSL_ALGO_SHA256);

            return ['POST', $uri, $raw, [
                'X-CLIENT-KEY' => $client->client_id,
                'X-TIMESTAMP' => $timestamp,
                'X-SIGNATURE' => base64_encode($signature),
                'Content-Type' => 'application/json',
            ]];
        }

        // Same secret resolution as SnapNotification::verify().
        $secret = (string) ($client->client_secret ?? (BriConfig::for($this->tenant)['common']['client_secret'] ?? ''));

        return ['POST', $uri, $raw, [
            'Authorization' => 'Bearer ' . $token,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => base64_encode(hash_hmac('sha512', "POST:{$uri}:{$token}:" . hash('sha256', $raw) . ":{$timestamp}", $secret, true)),
            'X-PARTNER-ID' => (string) ($client->qris_partner_id ?? config('bri.qris.partner_id')),
            'X-EXTERNAL-ID' => (string) random_int(100000000, 999999999),
            'CHANNEL-ID' => '95221',
            'Content-Type' => 'application/json',
        ]];
    }

    private function routeKey(): string
    {
        $suffix = $this->tenant === null ? '' : '_tenant';

        return 'bri.routes.endpoints.' . match ($this->channel) {
            'token' => 'briva_token',
            'briva' => 'briva_notify',
            'qris' => 'qris_notify',
        } . $suffix;
    }

    private function mintToken(): string
    {
        $token = Str::random(64);
        DB::connection(config('bri.connection'))->table('bri_access_tokens')->insert([
            'client_id' => BriFake::client($this->tenant)->id,
            'token' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    private static function routeTenant(?string $tenant): ?string
    {
        return SnapNotification::isSingleTenant($tenant) ? null : $tenant;
    }
}
