<?php

namespace ESolution\BriPayments\Testing;

use ESolution\BriPayments\Briva\BrivaClient;
use ESolution\BriPayments\Models\BriClient;
use ESolution\BriPayments\Qris\QrisClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Test double for the BRI API. Never active unless an app test calls BriFake::fake().
 *
 * Fakes HTTP only (Http::fake stub for bri.base_url, other hosts untouched, composes with the app's own
 * Http::fake), so the package's signing, persistence and events really run. fake() also writes a generated
 * RSA key pair and client secret into config('bri'); BriCallback signs inbound requests with them.
 *
 * Endpoint names: token, qris.generate, qris.query, va.create, va.update, va.update-status, va.inquiry,
 * va.delete, va.status, va.report, briva.token (Non-SNAP), briva (Non-SNAP /v1/briva*).
 */
class BriFake
{
    /** path => [name, SNAP service code] */
    private const ENDPOINTS = [
        '/snap/v1.0/access-token/b2b' => ['token', '73'],
        '/snap/v1.1/qr/qr-mpm-generate' => ['qris.generate', '47'],
        '/v1.0/qr-dynamic-mpm/qr-mpm-generate-qr' => ['qris.generate', '47'],
        '/snap/v1.1/qr/qr-mpm-query' => ['qris.query', '51'],
        '/v1.0/qr-dynamic-mpm/qr-mpm-query' => ['qris.query', '51'],
        '/snap/v1.0/transfer-va/create-va' => ['va.create', '27'],
        '/snap/v1.0/transfer-va/update-va' => ['va.update', '28'],
        '/snap/v1.0/transfer-va/update-status' => ['va.update-status', '29'],
        '/snap/v1.0/transfer-va/inquiry-va' => ['va.inquiry', '30'],
        '/snap/v1.0/transfer-va/delete-va' => ['va.delete', '31'],
        '/snap/v1.0/transfer-va/status' => ['va.status', '26'],
        '/snap/v1.0/transfer-va/report' => ['va.report', '35'],
        '/oauth/client_credential/accesstoken' => ['briva.token', '00'],
    ];

    private static ?array $keys = null;

    /** @var array<string, list<int|\Throwable>> */
    private array $failures = [];

    /** @var array<string, list<string>> issued access token => client secrets it may sign with */
    private array $tokens = [];

    /** @var array<string, true> QRIS originalReferenceNo => paid ('*' = all) */
    private array $paidQris = [];

    private function __construct(private string $baseUrl, private array $overrides) {}

    /**
     * @param  array<string, array>  $overrides  endpoint name => response fields merged over the default success body
     */
    public static function fake(array $overrides = []): static
    {
        self::guard();
        [$private, $public] = self::$keys ??= self::generateKeys();

        config([
            'bri.base_url' => config('bri.base_url') ?: 'https://bri.test',
            'bri.common.client_id' => config('bri.common.client_id') ?: 'bri-fake-client',
            'bri.common.client_secret' => Str::random(40),
            'bri.common.private_key' => $private,
            'bri.qris.public_key' => $public,
            'bri.briva.public_key' => $public,
            'bri.qris.partner_id' => config('bri.qris.partner_id') ?: 'bri-fake-partner',
            'bri.qris.merchant_id' => config('bri.qris.merchant_id') ?: '000001019000014',
            'bri.qris.terminal_id' => config('bri.qris.terminal_id') ?: '10049258',
        ]);
        // Singletons capture config at first resolve; rebuild them with the fake config.
        app()->forgetInstance(QrisClient::class);
        app()->forgetInstance(BrivaClient::class);

        $fake = new static(rtrim(config('bri.base_url'), '/'), $overrides);
        Http::fake([$fake->baseUrl . '/*' => fn (Request $request) => $fake->respond($request)]);

        return $fake;
    }

    /**
     * The bri_clients row for $tenant (null = single-tenant), created with the fake's keys if missing.
     * BrivaSnapClient, tenant QRIS and BriCallback need it.
     */
    public static function client(?string $tenant = null, array $attributes = []): BriClient
    {
        self::guard();
        [$private, $public] = self::$keys ??= self::generateKeys();

        $client = BriClient::query()
            ->when($tenant === null, fn ($q) => $q->where(fn ($q) => $q->whereNull('tenant_id')->orWhereIn('tenant_id', ['', 'default'])))
            ->when($tenant !== null, fn ($q) => $q->where('tenant_id', $tenant))
            ->first() ?? new BriClient([
                'tenant_id' => $tenant,
                'client_id' => $tenant === null ? config('bri.common.client_id', 'bri-fake-client') : 'bri-fake-' . $tenant,
                'client_secret' => $tenant === null ? config('bri.common.client_secret') : Str::random(40),
                'qris_partner_id' => 'bri-fake-partner',
                'qris_merchant_id' => '000001019000014',
                'qris_terminal_id' => '10049258',
                'briva_partner_service_id' => '77777',
                'briva_partner_id' => 'bri-fake-partner',
                'briva_channel_id' => '95221',
            ]);
        // Force the fake keys, and base_url null so BriConfig falls back to the faked bri.base_url.
        $client->private_key = $private;
        $client->qris_public_key = $public;
        $client->briva_public_key = $public;
        $client->base_url = null;
        $client->fill($attributes)->save();
        Cache::forget("bri_client_{$tenant}"); // BriConfig::for() caches the row for 1h

        return $client;
    }

    /** The next call to $endpoint gets HTTP $failure (SNAP error body), or throws $failure. */
    public function failNext(string $endpoint, int|\Throwable $failure = 500): static
    {
        $names = [...array_unique(array_column(self::ENDPOINTS, 0)), 'briva'];
        if (! in_array($endpoint, $names, true)) {
            throw new \InvalidArgumentException("Unknown BRI endpoint [{$endpoint}]; use one of: " . implode(', ', $names));
        }
        $this->failures[$endpoint][] = $failure;

        return $this;
    }

    /** qris.query answers latestTransactionStatus 00 for $originalReferenceNo (null = every QR); default is 03 pending. */
    public function markQrisPaid(?string $originalReferenceNo = null): static
    {
        $this->paidQris[$originalReferenceNo ?? '*'] = true;

        return $this;
    }

    /** @param  (callable(array $body, Request $request): bool)|null  $callback */
    public function assertSent(string $endpoint, ?callable $callback = null): void
    {
        Http::assertSent(fn (Request $r) => $this->endpoint($r)[0] === $endpoint && (! $callback || $callback($r->data(), $r)));
    }

    public function assertNotSent(string $endpoint): void
    {
        Http::assertNotSent(fn (Request $r) => $this->endpoint($r)[0] === $endpoint);
    }

    public function assertQrGenerated(?callable $callback = null): void
    {
        $this->assertSent('qris.generate', $callback);
    }

    public function assertVaCreated(?callable $callback = null): void
    {
        $this->assertSent('va.create', $callback);
    }

    /** No request reached the BRI host (other hosts are ignored). */
    public function assertNothingSent(): void
    {
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), $this->baseUrl . '/'));
    }

    private function respond(Request $request)
    {
        [$name, $service] = $this->endpoint($request);
        if ($name === null) {
            return null; // unknown path: let other stubs (or the network) handle it
        }

        if ($name !== 'briva' && $name !== 'briva.token' && ! $this->validSignature($name, $request)) {
            return Http::response(['responseCode' => '401' . $service . '00', 'responseMessage' => 'Unauthorized. Signature'], 401);
        }

        if ($failure = empty($this->failures[$name]) ? null : array_shift($this->failures[$name])) {
            if ($failure instanceof \Throwable) {
                throw $failure;
            }

            return Http::response([
                'responseCode' => $failure . $service . '00',
                'responseMessage' => $failure >= 500 ? 'General Error' : 'Bad Request',
            ], $failure);
        }

        $body = array_replace_recursive($this->success($name, $service, $request->data()), $this->overrides[$name] ?? []);
        if ($name === 'token' && isset($body['accessToken'])) {
            $this->tokens[$body['accessToken']] = $this->secretsFor($request->header('X-CLIENT-KEY')[0] ?? '');
        }

        return Http::response($body);
    }

    /**
     * Mirrors SnapSignature: token = RSA-SHA256(X-CLIENT-KEY|X-TIMESTAMP) with the fake key; transactions =
     * hex HMAC-SHA512(client secret, METHOD:path:token:sha256(json, unescaped slashes):X-TIMESTAMP) with a token this fake issued.
     */
    private function validSignature(string $name, Request $request): bool
    {
        $header = fn (string $h) => (string) ($request->header($h)[0] ?? '');
        if ($name === 'token') {
            return openssl_verify($header('X-CLIENT-KEY') . '|' . $header('X-TIMESTAMP'), (string) base64_decode($header('X-SIGNATURE'), true), self::$keys[1], OPENSSL_ALGO_SHA256) === 1;
        }

        $token = substr($header('Authorization'), 7);
        $path = (string) parse_url(substr($request->url(), strlen($this->baseUrl)), PHP_URL_PATH);
        $json = json_decode($request->body(), true);
        $bodyHash = hash('sha256', is_array($json) ? json_encode($json, JSON_UNESCAPED_SLASHES) : $request->body());
        foreach ($this->tokens[$token] ?? [] as $secret) {
            $expected = hash_hmac('sha512', implode(':', [$request->method(), $path, $token, $bodyHash, $header('X-TIMESTAMP')]), $secret);
            if (hash_equals($expected, $header('X-SIGNATURE'))) {
                return true;
            }
        }

        return false;
    }

    /** Secrets the package may sign with for this client id: the global config secret and the bri_clients row's. */
    private function secretsFor(string $clientId): array
    {
        $row = BriClient::query()->where('client_id', $clientId)->value('client_secret');

        return array_values(array_filter([config('bri.common.client_secret'), $row]));
    }

    private static function guard(): void
    {
        if (! app()->runningUnitTests()) {
            throw new \LogicException('BriFake can only be used in tests (APP_ENV=testing).');
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private function endpoint(Request $request): array
    {
        if (! str_starts_with($request->url(), $this->baseUrl . '/')) {
            return [null, null];
        }
        $path = (string) parse_url(substr($request->url(), strlen($this->baseUrl)), PHP_URL_PATH);

        return self::ENDPOINTS[$path] ?? (str_starts_with($path, '/v1/briva') ? ['briva', '00'] : [null, null]);
    }

    /** Success bodies as documented by BRI SNAP (responseCode = HTTP status + service code + case). */
    private function success(string $name, string $service, array $req): array
    {
        $ok = ['responseCode' => '200' . $service . '00', 'responseMessage' => 'Successful'];

        return match ($name) {
            'token' => $ok + ['accessToken' => Str::random(40), 'tokenType' => 'BearerToken', 'expiresIn' => '899'],
            'qris.generate' => $ok + [
                'referenceNo' => (string) random_int(100000000000, 999999999999),
                'partnerReferenceNo' => $req['partnerReferenceNo'] ?? null,
                'qrContent' => '00020101021226650013ID.CO.BRI.WWW011893600002011234567802150000010190000140303UME5204581253033605405'
                    . ($req['amount']['value'] ?? '0.00') . '5802ID5910BRI FAKE6007Jakarta6304ABCD',
            ],
            'qris.query' => $ok + [
                'originalReferenceNo' => $req['originalReferenceNo'] ?? null,
                'serviceCode' => $req['serviceCode'] ?? '17',
                ...(isset($this->paidQris['*']) || isset($this->paidQris[$req['originalReferenceNo'] ?? ''])
                    ? ['latestTransactionStatus' => '00', 'transactionStatusDesc' => 'Success']
                    : ['latestTransactionStatus' => '03', 'transactionStatusDesc' => 'Pending']),
            ],
            'va.create', 'va.update', 'va.inquiry', 'va.delete', 'va.status', 'va.update-status' => $ok + ['virtualAccountData' => $req],
            'va.report' => $ok + ['virtualAccountData' => []],
            'briva.token' => ['access_token' => Str::random(28), 'token_type' => 'BearerToken', 'expires_in' => '179999', 'status' => 'approved'],
            'briva' => ['status' => true, 'responseDescription' => 'Success', 'responseCode' => '00', 'data' => $req],
        };
    }

    /** @return array{0: string, 1: string} private PEM, public PEM */
    private static function generateKeys(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        return [$private, openssl_pkey_get_details($key)['key']];
    }
}
