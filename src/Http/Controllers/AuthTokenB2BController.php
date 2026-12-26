<?php

namespace ESolution\BriPayments\Http\Controllers;

use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use ESolution\BriPayments\Support\SnapSignature;
use ESolution\BriPayments\Support\BriConfig;
use ESolution\BriPayments\Support\SnapNotification;

class AuthTokenB2BController extends Controller
{
    /**
     * Issue a SNAP B2B access token to BRI.
     *
     * BRI calls this before sending notifications. `X-SIGNATURE` must be base64 RSA-SHA256 of
     * `X-CLIENT-KEY|X-TIMESTAMP`, verified with the configured BRI QRIS or BRIVA public key. The returned
     * token is valid for 1 hour on the notify routes.
     */
    #[HeaderParameter('X-CLIENT-KEY', 'Client id registered in `bri_clients`.', required: true)]
    #[HeaderParameter('X-TIMESTAMP', 'ISO 8601 timestamp with offset, e.g. 2026-01-01T10:00:00+07:00; must be fresh.', required: true)]
    public function handle(Request $request, $tenant = null)
    {
        $clientId  = $request->header('X-CLIENT-KEY');
        $timestamp = $request->header('X-TIMESTAMP');
        $signature = $request->header('X-SIGNATURE');

        // Cek header wajib
        if (!$clientId || !$timestamp || !$signature) {
            return response()->json([
                'responseCode' => '4007300',
                'responseMessage' => 'Bad Request',
            ], 400);
        }

        // Regex untuk ISO 8601
        $pattern = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/';
        if (!preg_match($pattern, $timestamp) || !SnapNotification::isFresh($timestamp)) {
            return response()->json([
                'responseCode' => '4007301',
                'responseMessage' => 'Invalid Field Format',
            ], 400);
        }

        // Ambil client
        $query = DB::connection(config('bri.connection'))->table('bri_clients')->where('client_id', $clientId);
        if (!empty($tenant)) {
            $query->where('tenant_id', $tenant);
        }
        $client = $query->first();

        if (!$client) {
            return response()->json([
                'responseCode' => '4017300',
                'responseMessage' => 'Unauthorized Client',
            ], 401);
        }

        // String to sign
        $stringToSign = $clientId . '|' . $timestamp;

        // Decode signature Base64
        $decodedSignature = base64_decode($signature);

        $config =  BriConfig::for($tenant);

        // ============================
        // FUNCTION to load public key
        // ============================
        $loadPublicKey = function ($publicKeyString, $publicKeyPath) {
            // 1. Cek string public key langsung
            if (!empty($publicKeyString)) {
                $key = openssl_pkey_get_public($publicKeyString);
                if ($key !== false) {
                    return $key;
                }
            }

            // 2. Fallback: cek file path
            if (!empty($publicKeyPath)) {
                $fullPath = base_path($publicKeyPath);

                if (file_exists($fullPath) && is_readable($fullPath)) {
                    $content = file_get_contents($fullPath);
                    $key = openssl_pkey_get_public($content);

                    if ($key !== false) {
                        return $key;
                    }
                }
            }

            return null;
        };

        // Load both keys
        $publicKeyQris = $loadPublicKey(
            $config['qris']['public_key'] ?? null,
            $config['qris']['public_key_path'] ?? null
        );
        $publicKeyBriva = $loadPublicKey(
            $config['briva']['public_key'] ?? null,
            $config['briva']['public_key_path'] ?? null
        );

        // Verifikasi
        $verifyQris = 0;
        if ($publicKeyQris) {
            $verifyQris = openssl_verify(
                $stringToSign,
                $decodedSignature,
                $publicKeyQris,
                OPENSSL_ALGO_SHA256
            );
        }

        $verifyBriva = 0;
        if ($publicKeyBriva) {
            $verifyBriva = openssl_verify(
                $stringToSign,
                $decodedSignature,
                $publicKeyBriva,
                OPENSSL_ALGO_SHA256
            );
        }

        // Gagal semua verification
        if ($verifyQris !== 1 && $verifyBriva !== 1) {
            return response()->json([
                'responseCode' => '4017300',
                'responseMessage' => 'Unauthorized Signature',
            ], 401);
        }

        // Generate token
        $token = Str::random(64);
        DB::connection(config('bri.connection'))->table('bri_access_tokens')->insert([
            'client_id'  => $client->id,
            'token'      => hash('sha256', $token), // stored hashed; see AuthB2BMiddleware
            'expires_at' => now()->addHours(1),
        ]);

        return response()->json([
            'accessToken' => $token,
            'tokenType'   => 'BearerToken',
            'expiresIn'   => 3600,
        ], 200);
    }


    /**
     * Generate a SNAP request signature (sandbox helper).
     *
     * Registered only when `bri.routes.endpoints.signature_helper.enabled` (`BRI_SIGNATURE_HELPER`) is true (off by default). Requires a B2B access token
     * as `Authorization: Bearer <token>` (`auth.b2b` middleware). Signs the raw request body for the given
     * endpoint and method with the calling client's secret.
     */
    #[HeaderParameter('X-TIMESTAMP', 'Timestamp to sign.', required: true)]
    #[HeaderParameter('EndpoinUrl', 'Path of the request being signed.', required: true)]
    #[HeaderParameter('HttpMethod', 'HTTP method of the request being signed.', required: true)]
    public function getSignature(Request $request, $tenant = null)
    {
        // Ambil header
        $token = $request->header('Authorization');
        $timestamp = $request->header('X-TIMESTAMP');
        $url = $request->header('EndpoinUrl');
        $method = $request->header('HttpMethod');

        // Validasi header wajib
        $missing = [];
        if (!$token) $missing[] = 'Authorization';
        if (!$timestamp) $missing[] = 'X-TIMESTAMP';
        if (!$url) $missing[] = 'EndpoinUrl';
        if (!$method) $missing[] = 'HttpMethod';

        if (!empty($missing)) {
            return response()->json([
                'responseCode' => '4003401',
                'responseMessage' => 'Missing required headers: ' . implode(', ', $missing),
            ], 400);
        }

        // Hapus prefix Bearer
        $token = str_replace('Bearer ', '', $token);

        // Instance SnapSignature
        $sig = new SnapSignature();
        $bodyRaw = $request->getContent();
        $client = (array) $request->attributes->get('bri_client', []);

        // Generate signature
        $xSignature = $sig->generateSignature(
            $url,
            $method,
            $token,
            $client['client_secret'] ?? '',
            $bodyRaw,
            strval($timestamp)
        );

        // Return header signature
        $headers = [
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => $xSignature,
        ];

        return response()->json($headers, 200);
    }

}
