<?php

namespace App\Services\Nas;

use App\Exceptions\NasException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class NasAuthClient
{
    public function __construct(
        protected ?NasConfig $config = null,
        protected ?NasErrorResolver $errorResolver = null,
        protected ?NasLogger $logger = null,
    ) {
        $this->config ??= new NasConfig();
        $this->errorResolver ??= new NasErrorResolver();
        $this->logger ??= new NasLogger($this->config);
    }

    public function config(): NasConfig
    {
        return $this->config;
    }

    /**
     * Create base HTTP client instance with SSL verify & timeout options.
     */
    public function client(?int $timeoutSeconds = null): PendingRequest
    {
        $client = Http::baseUrl($this->config->baseUrl)
            ->timeout($timeoutSeconds ?? $this->config->timeout);

        if (! $this->config->sslVerify) {
            $client = $client->withoutVerifying();
        }

        return $client;
    }

    /**
     * Login to Synology DSM and retrieve Session ID (_sid).
     */
    public function login(bool $forceRefresh = false): string
    {
        $cacheKey = $this->config->getSessionCacheKey();

        if (! $forceRefresh) {
            $cachedSid = Cache::get($cacheKey);
            if ($cachedSid) {
                return $cachedSid;
            }
        }

        if (empty($this->config->username) || empty($this->config->password)) {
            $msg = 'Kredensial Synology NAS (SYNOLOGY_NAS_USERNAME / SYNOLOGY_NAS_PASSWORD) belum diisi di .env';
            $this->logger->error('auth.login', $msg);

            throw new NasException($msg, nasContext: 'auth');
        }

        $startTime = microtime(true);

        $response = $this->client()->get('/webapi/auth.cgi', [
            'api'     => 'SYNO.API.Auth',
            'version' => 3,
            'method'  => 'login',
            'account' => $this->config->username,
            'passwd'  => $this->config->password,
            'session' => $this->config->sessionName,
            'format'  => 'sid',
        ]);

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);

        if (! $response->successful()) {
            $msg = "Gagal menghubungi Synology NAS auth.cgi (HTTP {$response->status()})";
            $this->logger->error('auth.login', $msg, [
                'status'      => $response->status(),
                'duration_ms' => $durationMs,
            ]);

            throw new NasException($msg, nasErrorCode: $response->status(), nasContext: 'auth');
        }

        $data = $response->json();

        if (empty($data['success']) || empty($data['data']['sid'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $errorMsg  = $this->errorResolver->resolve($errorCode, 'auth');
            $fullMsg   = "Login Synology gagal (Error Code: {$errorCode} - {$errorMsg})";

            $this->logger->error('auth.login', $fullMsg, [
                'error_code'  => $errorCode,
                'duration_ms' => $durationMs,
            ]);

            throw new NasException($fullMsg, nasErrorCode: $errorCode, nasContext: 'auth');
        }

        $sid = $data['data']['sid'];
        Cache::put($cacheKey, $sid, now()->addMinutes($this->config->cacheTtl));

        if (! empty($data['data']['synotoken'])) {
            Cache::put($this->config->getTokenCacheKey(), $data['data']['synotoken'], now()->addMinutes($this->config->cacheTtl));
        } else {
            Cache::forget($this->config->getTokenCacheKey());
        }

        $this->logger->info('auth.login', 'Login Synology berhasil', [
            'username'      => $this->config->username,
            'force_refresh' => $forceRefresh,
            'duration_ms'   => $durationMs,
        ]);

        return $sid;
    }

    public function getSid(bool $forceRefresh = false): string
    {
        return $this->login($forceRefresh);
    }

    public function getSynoToken(): ?string
    {
        return Cache::get($this->config->getTokenCacheKey());
    }

    public function logout(): bool
    {
        $cacheKey = $this->config->getSessionCacheKey();
        $sid = Cache::get($cacheKey);

        if ($sid) {
            try {
                $this->client()->get('/webapi/auth.cgi', [
                    'api'     => 'SYNO.API.Auth',
                    'version' => 3,
                    'method'  => 'logout',
                    'session' => $this->config->sessionName,
                    '_sid'    => $sid,
                ]);
            } catch (Throwable $e) {
                $this->logger->warning('auth.logout', 'Synology logout error: ' . $e->getMessage());
            }

            Cache::forget($cacheKey);
            Cache::forget($this->config->getTokenCacheKey());
        }

        return true;
    }

    /**
     * Execute a Synology Entry API request with automatic retry when session (_sid) expires.
     *
     * @param callable(string): Response $requestCallback
     */
    public function requestWithRetry(callable $requestCallback, string $operation = 'entry'): Response
    {
        $sid = $this->getSid();
        $response = $requestCallback($sid);

        $contentType = strtolower($response->header('Content-Type'));
        $isProbablyJson = str_contains($contentType, 'json') || str_starts_with(ltrim($response->body()), '{');

        if ($isProbablyJson) {
            $data = $response->json();
            if (is_array($data) && isset($data['error']['code']) && in_array((int) $data['error']['code'], [105, 106, 119, 401], true)) {
                $this->logger->warning($operation, 'Sesi NAS kedaluwarsa/ditolak, mencoba login ulang otomatis', [
                    'error_code' => $data['error']['code'],
                ]);

                $sid = $this->getSid(forceRefresh: true);
                $response = $requestCallback($sid);
            }
        }

        return $response;
    }
}
