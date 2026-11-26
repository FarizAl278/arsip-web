<?php

namespace App\Services\Nas;

use App\Exceptions\NasException;

class NasConfig
{
    public readonly string $baseUrl;
    public readonly ?string $username;
    public readonly ?string $password;
    public readonly string $rootFolder;
    public readonly bool $sslVerify;
    public readonly string $sessionName;
    public readonly int $timeout;
    public readonly int $cacheTtl;
    public readonly bool $debug;
    public readonly string $logChannel;

    public function __construct()
    {
        $this->baseUrl     = rtrim((string) config('synology.url', 'https://nas-sdm.ipb.ac.id:5001'), '/');
        $this->username    = config('synology.username');
        $this->password    = config('synology.password');
        $this->rootFolder  = '/' . trim((string) config('synology.root_folder', '/DSDM'), '/');
        $this->sslVerify   = (bool) config('synology.ssl_verify', false);
        $this->sessionName = (string) config('synology.session_name', 'FileStation');
        $this->timeout     = (int) config('synology.timeout', 30);
        $this->cacheTtl    = (int) config('synology.session_cache_ttl', 60);
        $this->debug       = (bool) config('synology.debug', true);
        $this->logChannel  = (string) config('synology.log_channel', 'nas');
    }

    public function getSessionCacheKey(): string
    {
        return 'synology_nas_sid_' . md5($this->username ?? '');
    }

    public function getTokenCacheKey(): string
    {
        return $this->getSessionCacheKey() . '_token';
    }

    /**
     * Normalize slashes and guard against path traversal ("..").
     */
    public function sanitizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $normalized = preg_replace('#/+#', '/', $normalized) ?? '';

        $segments = explode('/', trim($normalized, '/'));
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new NasException(
                    message: "Path tidak valid (mengandung traversal '..'): {$path}",
                    nasContext: 'path',
                    nasPath: $path,
                );
            }
        }

        return $normalized;
    }

    /**
     * Convert a full NAS path or relative path into a clean app-relative path
     * (without leading slash and without rootFolder prefix, e.g. "PNS/19800101/sk.pdf").
     */
    public function toRelativePath(string $path): string
    {
        $clean = trim($this->sanitizePath($path), '/');
        $rootTrimmed = trim($this->rootFolder, '/');

        if ($clean === $rootTrimmed) {
            return '';
        }

        if ($rootTrimmed !== '' && str_starts_with($clean, $rootTrimmed . '/')) {
            return substr($clean, strlen($rootTrimmed) + 1);
        }

        return $clean;
    }

    /**
     * Convert a relative path (e.g. "PNS/19800101/sk.pdf") into a full NAS path
     * inside rootFolder (e.g. "/DSDM/PNS/19800101/sk.pdf").
     */
    public function toNasPath(string $relativeOrFullPath = ''): string
    {
        $relative = $this->toRelativePath($relativeOrFullPath);

        if ($relative === '') {
            return $this->rootFolder;
        }

        return rtrim($this->rootFolder, '/') . '/' . $relative;
    }

    /**
     * Format an explicit full NAS path (ensuring leading slash and clean segments).
     */
    public function formatExplicitNasPath(?string $nasPath = null): string
    {
        if ($nasPath === null || trim($nasPath) === '') {
            return $this->rootFolder;
        }

        $clean = trim($this->sanitizePath($nasPath), '/');

        return '/' . $clean;
    }
}
