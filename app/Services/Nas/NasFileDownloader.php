<?php

namespace App\Services\Nas;

use App\Exceptions\NasException;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

class NasFileDownloader
{
    public function __construct(
        protected ?NasAuthClient $auth = null,
        protected ?NasConfig $config = null,
        protected ?NasErrorResolver $errorResolver = null,
        protected ?NasLogger $logger = null,
    ) {
        $this->config ??= $this->auth?->config() ?? new NasConfig();
        $this->errorResolver ??= new NasErrorResolver();
        $this->logger ??= new NasLogger($this->config);
        $this->auth ??= new NasAuthClient($this->config, $this->errorResolver, $this->logger);
    }

    /**
     * Generate URL langsung ke Synology NAS API (untuk keperluan diagnostik/internal).
     */
    public function getDirectUrl(string $nasPath, string $mode = 'open'): string
    {
        $cleanPath = $this->config->formatExplicitNasPath($nasPath);
        $sid = $this->auth->getSid();

        return sprintf(
            '%s/webapi/entry.cgi?api=SYNO.FileStation.Download&version=2&method=download&path=%s&mode=%s&_sid=%s',
            $this->config->baseUrl,
            urlencode('["' . $cleanPath . '"]'),
            urlencode($mode),
            urlencode($sid),
        );
    }

    /**
     * Generate URL internal aplikasi Laravel untuk membuka atau mengunduh berkas.
     */
    public function getAppStreamUrl(string $storedPath, bool $download = false): string
    {
        $relativePath = $this->config->toRelativePath($storedPath);

        $params = ['path' => $relativePath];
        if ($download) {
            $params['download'] = 1;
        }

        return route('nas.files.stream', $params);
    }

    /**
     * Download binary content file dari full NAS path.
     */
    public function downloadContent(string $nasPath): string
    {
        $cleanPath = $this->config->formatExplicitNasPath($nasPath);
        $startTime = microtime(true);

        $response = $this->auth->requestWithRetry(function (string $sid) use ($cleanPath) {
            return $this->auth->client($this->config->timeout * 2)->get('/webapi/entry.cgi', [
                'api'     => 'SYNO.FileStation.Download',
                'version' => 2,
                'method'  => 'download',
                'path'    => '["' . $cleanPath . '"]',
                'mode'    => 'download',
                '_sid'    => $sid,
            ]);
        }, 'file.download');

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);

        if (! $response->successful()) {
            $msg = "Gagal download file '{$cleanPath}' dari NAS (HTTP {$response->status()})";
            $this->logger->error('file.download', $msg, [
                'path'        => $cleanPath,
                'status'      => $response->status(),
                'duration_ms' => $durationMs,
            ]);

            throw new NasException($msg, nasErrorCode: $response->status(), nasContext: 'filestation', nasPath: $cleanPath);
        }

        $body = $response->body();

        // Synology mengembalikan HTTP 200 dengan JSON {"error":{"code":408},"success":false} jika file tidak ada
        if (str_starts_with(ltrim($body), '{') && strlen($body) < 2048) {
            $decoded = json_decode($body, true);
            if (is_array($decoded) && array_key_exists('success', $decoded) && $decoded['success'] === false) {
                $errorCode = $decoded['error']['code'] ?? 'Unknown';
                $errorMsg  = $this->errorResolver->resolve($errorCode, 'filestation');
                $msg       = "Gagal download file '{$cleanPath}' dari NAS (Error {$errorCode}: {$errorMsg})";

                $this->logger->warning('file.download', $msg, [
                    'path'        => $cleanPath,
                    'error_code'  => $errorCode,
                    'duration_ms' => $durationMs,
                ]);

                throw new NasException($msg, nasErrorCode: $errorCode, nasContext: 'filestation', nasPath: $cleanPath);
            }
        }

        $this->logger->debug('file.download', "Berhasil mengambil file '{$cleanPath}' dari NAS", [
            'path'        => $cleanPath,
            'size_bytes'  => strlen($body),
            'duration_ms' => $durationMs,
        ]);

        return $body;
    }

    /**
     * Stream atau download file melalui Laravel HTTP Response:
     * 1. Coba ambil dari Synology NAS ({ROOT_FOLDER}/{relativePath})
     * 2. Jika tidak ditemukan di NAS / gagal, otomatis fallback ke Storage::disk('public') untuk berkas lama (legacy).
     */
    public function streamOrFallbackResponse(string $storedPath, bool $forceDownload = false): Response
    {
        $relativePath = $this->config->toRelativePath($storedPath);

        if ($relativePath === '') {
            abort(404, 'Path berkas kosong.');
        }

        $nasPath  = $this->config->toNasPath($relativePath);
        $fileName = basename($relativePath);
        $mimeType = $this->guessMimeType($fileName);

        try {
            $content = $this->downloadContent($nasPath);

            $disposition = ($forceDownload ? 'attachment' : 'inline')
                . '; filename="' . str_replace('"', '_', $fileName) . '"';

            return response($content, 200, [
                'Content-Type'        => $mimeType,
                'Content-Length'      => (string) strlen($content),
                'Content-Disposition' => $disposition,
                'X-Storage-Source'    => 'synology-nas',
            ]);
        } catch (Throwable $nasError) {
            // Fallback ke storage lokal ('public') untuk data berkas lama yang belum dipindah ke NAS
            if (Storage::disk('public')->exists($relativePath)) {
                $this->logger->info('file.stream_fallback', "File '{$relativePath}' dilayani dari storage lokal (fallback)", [
                    'nas_reason' => $nasError->getMessage(),
                ]);

                $localDisk = Storage::disk('public');

                if ($forceDownload) {
                    return $localDisk->download($relativePath, $fileName, [
                        'X-Storage-Source' => 'local-public-fallback',
                    ]);
                }

                return $localDisk->response($relativePath, $fileName, [
                    'Content-Type'     => $mimeType,
                    'X-Storage-Source' => 'local-public-fallback',
                ]);
            }

            $this->logger->warning('file.stream_missing', "File '{$relativePath}' tidak ditemukan di NAS maupun storage lokal", [
                'nas_path'  => $nasPath,
                'nas_error' => $nasError->getMessage(),
            ]);

            abort(404, "Berkas '{$fileName}' tidak ditemukan di Synology NAS maupun penyimpanan lokal.");
        }
    }

    public function guessMimeType(string $fileName): string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if ($extension === '') {
            return 'application/octet-stream';
        }

        $mimes = MimeTypes::getDefault()->getMimeTypes($extension);

        return $mimes[0] ?? 'application/octet-stream';
    }
}
