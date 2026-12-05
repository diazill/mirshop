<?php

namespace App\Services\CustomerAuth;

use App\Exceptions\CustomerAccountException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Verifikasi id_token Google Sign-In tanpa pustaka tambahan: tanda tangan RS256 dengan sertifikat publik
 * Google (di-cache sesuai Cache-Control), `iss` dari Google, `aud` = GOOGLE_CLIENT_ID, belum kedaluwarsa,
 * dan `email_verified` = true.
 */
class GoogleTokenVerifier
{
    public const CERTS_URL = 'https://www.googleapis.com/oauth2/v1/certs';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    private const LEEWAY_SECONDS = 60;

    private const CACHE_KEY = 'google-oauth-certs';

    public function available(): bool
    {
        return filled(config('services.google.client_id'));
    }

    /** @throws CustomerAccountException GOOGLE_TOKEN_TIDAK_VALID / GOOGLE_BELUM_TERSEDIA */
    public function verify(string $idToken): GoogleIdentity
    {
        if (! $this->available()) {
            throw CustomerAccountException::googleUnavailable();
        }

        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            throw CustomerAccountException::invalidGoogleToken();
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $header = json_decode((string) $this->base64UrlDecode($headerB64), true);
        $payload = json_decode((string) $this->base64UrlDecode($payloadB64), true);
        $signature = $this->base64UrlDecode($signatureB64);

        if (! is_array($header) || ! is_array($payload) || $signature === null
            || ($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            throw CustomerAccountException::invalidGoogleToken();
        }

        $certificate = $this->certificate($header['kid']);

        if ($certificate === null
            || openssl_verify("{$headerB64}.{$payloadB64}", $signature, $certificate, OPENSSL_ALGO_SHA256) !== 1) {
            throw CustomerAccountException::invalidGoogleToken();
        }

        $now = time();
        $emailVerified = $payload['email_verified'] ?? false;

        $valid = in_array($payload['iss'] ?? null, self::ISSUERS, true)
            && ($payload['aud'] ?? null) === config('services.google.client_id')
            && is_numeric($payload['exp'] ?? null) && (int) $payload['exp'] + self::LEEWAY_SECONDS >= $now
            && (! isset($payload['iat']) || (int) $payload['iat'] - self::LEEWAY_SECONDS <= $now)
            && ($emailVerified === true || $emailVerified === 'true')
            && is_string($payload['sub'] ?? null) && $payload['sub'] !== ''
            && filter_var($payload['email'] ?? null, FILTER_VALIDATE_EMAIL);

        if (! $valid) {
            throw CustomerAccountException::invalidGoogleToken();
        }

        return new GoogleIdentity(
            sub: $payload['sub'],
            email: mb_strtolower($payload['email']),
            name: is_string($payload['name'] ?? null) ? $payload['name'] : null,
        );
    }

    /** Sertifikat PEM untuk kid. Kid yang belum dikenal memicu satu kali unduh ulang (Google merotasi kunci). */
    private function certificate(string $kid): ?string
    {
        $certs = Cache::get(self::CACHE_KEY);

        if (! is_array($certs) || ! isset($certs[$kid])) {
            $certs = $this->fetchCertificates();
        }

        return $certs[$kid] ?? null;
    }

    /** @return array<string, string> */
    private function fetchCertificates(): array
    {
        try {
            $response = Http::timeout(5)->retry(2, 200, throw: false)->get(self::CERTS_URL);
        } catch (Throwable $e) {
            Log::warning('Gagal mengunduh sertifikat Google: ' . $e->getMessage());

            throw CustomerAccountException::invalidGoogleToken();
        }

        $certs = $response->successful() ? $response->json() : null;

        if (! is_array($certs) || $certs === []) {
            Log::warning('Sertifikat Google tidak bisa dibaca, status ' . $response->status());

            throw CustomerAccountException::invalidGoogleToken();
        }

        preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $match);
        Cache::put(self::CACHE_KEY, $certs, max(60, min((int) ($match[1] ?? 3600), 86400)));

        return $certs;
    }

    private function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
