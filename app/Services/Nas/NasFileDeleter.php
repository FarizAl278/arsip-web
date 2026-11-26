<?php

namespace App\Services\Nas;

use Illuminate\Support\Facades\Storage;
use Throwable;

class NasFileDeleter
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
     * Hapus file atau folder berdasarkan full NAS path (misal: "/DSDM/PNS/19800101/sk.pdf").
     */
    public function delete(string $nasPath): bool
    {
        $cleanPath = $this->config->formatExplicitNasPath($nasPath);

        $response = $this->auth->requestWithRetry(function (string $sid) use ($cleanPath) {
            return $this->auth->client()->get('/webapi/entry.cgi', [
                'api'     => 'SYNO.FileStation.Delete',
                'version' => 2,
                'method'  => 'delete',
                'path'    => '["' . $cleanPath . '"]',
                '_sid'    => $sid,
            ]);
        }, 'file.delete');

        $data = $response->json();
        $success = ! empty($data['success']);

        if ($success) {
            $this->logger->info('file.delete', "Berhasil menghapus '{$cleanPath}' di NAS");
        } else {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $this->logger->warning('file.delete', "Gagal menghapus '{$cleanPath}' di NAS", [
                'error_code' => $errorCode,
                'reason'     => $this->errorResolver->resolve($errorCode, 'filestation'),
            ]);
        }

        return $success;
    }

    /**
     * Hapus berkas tersimpan berdasarkan relative path dari database (misal kolom `locate`):
     * - Menghapus di Synology NAS ({ROOT_FOLDER}/{relativePath})
     * - Sekaligus membersihkan salinan legacy di Storage::disk('public') jika masih ada.
     */
    public function deleteStoredFile(?string $storedPath): bool
    {
        if ($storedPath === null || trim($storedPath) === '') {
            return false;
        }

        $relativePath = $this->config->toRelativePath($storedPath);
        if ($relativePath === '') {
            return false;
        }

        $deletedOnNas = false;
        $deletedLocally = false;

        try {
            $nasPath = $this->config->toNasPath($relativePath);
            $deletedOnNas = $this->delete($nasPath);
        } catch (Throwable $e) {
            $this->logger->warning('file.delete_stored', "Gagal menghapus '{$relativePath}' dari NAS: " . $e->getMessage());
        }

        try {
            if (Storage::disk('public')->exists($relativePath)) {
                $deletedLocally = Storage::disk('public')->delete($relativePath);
            }
        } catch (Throwable $e) {
            $this->logger->warning('file.delete_local_fallback', "Gagal menghapus '{$relativePath}' dari disk lokal: " . $e->getMessage());
        }

        return $deletedOnNas || $deletedLocally;
    }
}
