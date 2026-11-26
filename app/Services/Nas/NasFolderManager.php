<?php

namespace App\Services\Nas;

use App\Exceptions\NasException;
use Throwable;

class NasFolderManager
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
     * List isi folder di NAS (default: root folder /DSDM).
     */
    public function listFiles(?string $folderPath = null, int $offset = 0, int $limit = 100, string $filetype = 'all'): array
    {
        $path = $this->config->formatExplicitNasPath($folderPath);

        $response = $this->auth->requestWithRetry(function (string $sid) use ($path, $offset, $limit, $filetype) {
            return $this->auth->client()->get('/webapi/entry.cgi', [
                'api'         => 'SYNO.FileStation.List',
                'version'     => 2,
                'method'      => 'list',
                'folder_path' => $path,
                'filetype'    => $filetype,
                'offset'      => $offset,
                'limit'       => $limit,
                'additional'  => '["real_path","size","owner","time","perm","type"]',
                '_sid'        => $sid,
            ]);
        }, 'folder.list');

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $errorMsg  = $this->errorResolver->resolve($errorCode, 'filestation');
            $fullMsg   = "Gagal list files di '{$path}' (Error {$errorCode}: {$errorMsg})";

            $this->logger->warning('folder.list', $fullMsg, ['path' => $path, 'error_code' => $errorCode]);

            throw new NasException($fullMsg, nasErrorCode: $errorCode, nasContext: 'filestation', nasPath: $path);
        }

        return $data['data']['files'] ?? [];
    }

    /**
     * List daftar root shared folder di NAS.
     */
    public function listSharedFolders(): array
    {
        $response = $this->auth->requestWithRetry(function (string $sid) {
            return $this->auth->client()->get('/webapi/entry.cgi', [
                'api'        => 'SYNO.FileStation.List',
                'version'    => 2,
                'method'     => 'list_share',
                'additional' => '["real_path","size","owner","time","perm"]',
                '_sid'       => $sid,
            ]);
        }, 'folder.list_share');

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $errorMsg  = $this->errorResolver->resolve($errorCode, 'filestation');
            $fullMsg   = "Gagal list shared folders (Error {$errorCode}: {$errorMsg})";

            $this->logger->error('folder.list_share', $fullMsg, ['error_code' => $errorCode]);

            throw new NasException($fullMsg, nasErrorCode: $errorCode, nasContext: 'filestation');
        }

        return $data['data']['shares'] ?? [];
    }

    /**
     * Mendapatkan metadata detail dari suatu file/folder di NAS.
     */
    public function getInfo(string $path): array
    {
        $cleanPath = $this->config->formatExplicitNasPath($path);

        $response = $this->auth->requestWithRetry(function (string $sid) use ($cleanPath) {
            return $this->auth->client()->get('/webapi/entry.cgi', [
                'api'        => 'SYNO.FileStation.List',
                'version'    => 2,
                'method'     => 'getinfo',
                'path'       => '["' . $cleanPath . '"]',
                'additional' => '["size","time","perm","real_path"]',
                '_sid'       => $sid,
            ]);
        }, 'folder.getinfo');

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            throw new NasException(
                "Gagal getinfo file '{$cleanPath}' (Error {$errorCode})",
                nasErrorCode: $errorCode,
                nasContext: 'filestation',
                nasPath: $cleanPath,
            );
        }

        $firstFile = $data['data']['files'][0] ?? [];

        // Synology getinfo dapat mengembalikan code error per-item di dalam files[0]['code']
        if (isset($firstFile['code']) && (int) $firstFile['code'] !== 0) {
            $itemCode = $firstFile['code'];
            throw new NasException(
                "File/folder '{$cleanPath}' tidak ditemukan atau tidak dapat diakses (Code {$itemCode}: " . $this->errorResolver->resolve($itemCode) . ")",
                nasErrorCode: $itemCode,
                nasContext: 'filestation',
                nasPath: $cleanPath,
            );
        }

        return $firstFile;
    }

    /**
     * Cek apakah suatu path (file atau folder) ada di NAS tanpa melempar exception saat 408.
     */
    public function exists(string $nasPath): bool
    {
        try {
            $info = $this->getInfo($nasPath);

            return ! empty($info) && empty($info['code']);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Buat folder baru di NAS.
     */
    public function createFolder(string $parentFolder, string $folderName, bool $forceParent = true): array
    {
        $cleanParent = $this->config->formatExplicitNasPath($parentFolder);
        $cleanName   = trim($this->config->sanitizePath($folderName), '/');

        $response = $this->auth->requestWithRetry(function (string $sid) use ($cleanParent, $cleanName, $forceParent) {
            return $this->auth->client()->get('/webapi/entry.cgi', [
                'api'          => 'SYNO.FileStation.CreateFolder',
                'version'      => 2,
                'method'       => 'create',
                'folder_path'  => '["' . $cleanParent . '"]',
                'name'         => '["' . $cleanName . '"]',
                'force_parent' => $forceParent ? 'true' : 'false',
                '_sid'         => $sid,
            ]);
        }, 'folder.create');

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $errorMsg  = $this->errorResolver->resolve($errorCode, 'filestation');
            $fullMsg   = "Gagal membuat folder '{$cleanName}' di '{$cleanParent}' (Error {$errorCode}: {$errorMsg})";

            $this->logger->error('folder.create', $fullMsg, [
                'parent'     => $cleanParent,
                'folder'     => $cleanName,
                'error_code' => $errorCode,
            ]);

            throw new NasException($fullMsg, nasErrorCode: $errorCode, nasContext: 'filestation', nasPath: "{$cleanParent}/{$cleanName}");
        }

        $this->logger->info('folder.create', "Folder '{$cleanName}' berhasil disiapkan di '{$cleanParent}'");

        return $data['data']['folders'] ?? [];
    }
}
