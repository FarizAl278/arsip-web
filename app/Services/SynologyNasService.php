<?php

namespace App\Services;

use App\Services\Nas\NasAuthClient;
use App\Services\Nas\NasConfig;
use App\Services\Nas\NasErrorResolver;
use App\Services\Nas\NasFileDeleter;
use App\Services\Nas\NasFileDownloader;
use App\Services\Nas\NasFileUploader;
use App\Services\Nas\NasFolderManager;
use App\Services\Nas\NasLogger;
use Exception;
use Illuminate\Http\UploadedFile;

/**
 * Facade/Orchestrator utama Synology NAS yang mendelegasikan setiap tanggung jawab
 * ke modul terpisah di namespace App\Services\Nas\* agar mudah di-debug dan diuji per class.
 */
class SynologyNasService
{
    protected NasConfig $config;
    protected NasLogger $logger;
    protected NasErrorResolver $errorResolver;
    protected NasAuthClient $auth;
    protected NasFolderManager $folders;
    protected NasFileUploader $uploader;
    protected NasFileDownloader $downloader;
    protected NasFileDeleter $deleter;

    public function __construct(
        ?NasConfig $config = null,
        ?NasLogger $logger = null,
        ?NasErrorResolver $errorResolver = null,
        ?NasAuthClient $auth = null,
        ?NasFolderManager $folders = null,
        ?NasFileUploader $uploader = null,
        ?NasFileDownloader $downloader = null,
        ?NasFileDeleter $deleter = null,
    ) {
        $this->config        = $config ?? new NasConfig();
        $this->logger        = $logger ?? new NasLogger($this->config);
        $this->errorResolver = $errorResolver ?? new NasErrorResolver();
        $this->auth          = $auth ?? new NasAuthClient($this->config, $this->errorResolver, $this->logger);
        $this->folders       = $folders ?? new NasFolderManager($this->auth, $this->config, $this->errorResolver, $this->logger);
        $this->uploader      = $uploader ?? new NasFileUploader($this->auth, $this->config, $this->errorResolver, $this->logger);
        $this->downloader    = $downloader ?? new NasFileDownloader($this->auth, $this->config, $this->errorResolver, $this->logger);
        $this->deleter       = $deleter ?? new NasFileDeleter($this->auth, $this->config, $this->errorResolver, $this->logger);
    }

    public function config(): NasConfig
    {
        return $this->config;
    }

    public function auth(): NasAuthClient
    {
        return $this->auth;
    }

    public function folders(): NasFolderManager
    {
        return $this->folders;
    }

    public function uploader(): NasFileUploader
    {
        return $this->uploader;
    }

    public function downloader(): NasFileDownloader
    {
        return $this->downloader;
    }

    public function deleter(): NasFileDeleter
    {
        return $this->deleter;
    }

    public function logger(): NasLogger
    {
        return $this->logger;
    }

    public function login(bool $forceRefresh = false): string
    {
        return $this->auth->login($forceRefresh);
    }

    public function getSid(bool $forceRefresh = false): string
    {
        return $this->auth->getSid($forceRefresh);
    }

    public function logout(): bool
    {
        return $this->auth->logout();
    }

    public function listFiles(?string $folderPath = null, int $offset = 0, int $limit = 100, string $filetype = 'all'): array
    {
        return $this->folders->listFiles($folderPath, $offset, $limit, $filetype);
    }

    public function listSharedFolders(): array
    {
        return $this->folders->listSharedFolders();
    }

    public function getInfo(string $path): array
    {
        return $this->folders->getInfo($path);
    }

    public function createFolder(string $parentFolder, string $folderName, bool $forceParent = true): array
    {
        return $this->folders->createFolder($parentFolder, $folderName, $forceParent);
    }

    /**
     * @param UploadedFile|string $file
     */
    public function uploadFile(string $destinationFolder, $file, ?string $customFileName = null, bool $overwrite = true): array
    {
        return $this->uploader->upload($destinationFolder, $file, $customFileName, $overwrite);
    }

    public function getFileUrl(string $path, string $mode = 'open'): string
    {
        return $this->downloader->getDirectUrl($path, $mode);
    }

    public function downloadFile(string $path): string
    {
        return $this->downloader->downloadContent($path);
    }

    public function delete(string $path): bool
    {
        return $this->deleter->delete($path);
    }

    /**
     * Diagnostik tes koneksi ke Synology NAS.
     */
    public function testConnection(): array
    {
        $result = [
            'base_url'     => $this->config->baseUrl,
            'root_folder'  => $this->config->rootFolder,
            'ping'         => false,
            'auth'         => false,
            'list_root'    => false,
            'error'        => null,
            'files_count'  => 0,
            'sample_files' => [],
        ];

        try {
            $queryRes = $this->auth->client()->get('/webapi/query.cgi', [
                'api'     => 'SYNO.API.Info',
                'version' => 1,
                'method'  => 'query',
            ]);

            if (! $queryRes->successful()) {
                throw new Exception("Gagal query.cgi HTTP status {$queryRes->status()}");
            }
            $result['ping'] = true;

            $this->login(forceRefresh: true);
            $result['auth'] = true;

            $files = $this->listFiles($this->config->rootFolder, limit: 10);
            $result['list_root']    = true;
            $result['files_count']  = count($files);
            $result['sample_files'] = collect($files)->pluck('name')->toArray();

            return $result;
        } catch (Exception $e) {
            $result['error'] = $e->getMessage();

            return $result;
        }
    }
}
