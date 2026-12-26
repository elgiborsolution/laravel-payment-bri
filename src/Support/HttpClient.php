<?php

namespace ESolution\BriPayments\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use ESolution\BriPayments\Exceptions\BriApiException;
use ESolution\BriPayments\Exceptions\BriConfigException;

class HttpClient
{
    public function __construct(protected array $config) {}

    public function get(string $url, array $headers = [], ?int $timeout = null): array
    {
        return $this->request('get', $url, null, $headers, $timeout);
    }

    public function post(string $url, $body = null, array $headers = [], ?int $timeout = null): array
    {
        return $this->request('post', $url, $body, $headers, $timeout);
    }

    public function put(string $url, $body = null, array $headers = [], ?int $timeout = null): array
    {
        return $this->request('put', $url, $body, $headers, $timeout);
    }

    public function delete(string $url, $body = null, array $headers = [], string $contentType = 'text/plain', ?int $timeout = null): array
    {
        $base = $this->baseUrl();

        // Ambil timeout manual atau fallback config
        $timeout = $timeout ?? (int)($this->config['qris']['timeout'] ?? 30);

        $req = Http::withHeaders(array_merge($headers, [
            'Content-Type' => $contentType
        ]))->connectTimeout(10)->timeout($timeout);

        try {
            $resp = $req->send('DELETE', $base . $url, ['body' => $body]);
        } catch (ConnectionException $e) {
            throw new BriApiException('BRI connection failed: ' . $e->getMessage(), 0, $e);
        }

        if (!$resp->successful()) {
            throw new BriApiException('BRI request failed: ' . $resp->status() . ' ' . $resp->body());
        }

        $json = json_decode($resp->body(), true);
        return is_array($json) ? $json : ['raw' => $resp->body()];
    }

    protected function request(string $method, string $url, $body, array $headers, ?int $timeout = null): array
    {
        $base = $this->baseUrl();

        $timeout = $timeout ?? (int)($this->config['qris']['timeout'] ?? 30);

        $req = Http::withHeaders($headers)->connectTimeout(10)->timeout($timeout);

        if ($body !== null) {
            if (is_array($body)) {
                $req = $req->asJson();
            } else {
                $req = $req->withBody($body, 'text/plain');
            }
        } else {
            $req = $req->acceptJson();
        }

        try {
            $resp = $req->{$method}($base . $url, $body ?? []);
        } catch (ConnectionException $e) {
            throw new BriApiException('BRI connection failed: ' . $e->getMessage(), 0, $e);
        }

        // if (!$resp->successful()) {
        //     throw new BriApiException('BRI request failed: ' . $resp->status() . ' ' . $resp->body());
        // }

        return $resp->json();
    }

    /** No default host: calling BRI without an explicit base URL is a configuration error, never a silent sandbox call. */
    protected function baseUrl(): string
    {
        $base = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        if ($base === '') {
            throw new BriConfigException('BRI base_url is not configured. Set BRI_BASE_URL (or bri_clients.base_url for the tenant).');
        }

        return $base;
    }
}
