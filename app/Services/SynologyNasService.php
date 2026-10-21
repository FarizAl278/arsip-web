<?php

namespace App\Services;

use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SynologyNasService
{
    protected string $baseUrl;
    protected ?string $username;
    protected ?string $password;
    protected string $rootFolder;
    protected bool $sslVerify;
    protected string $sessionName;
    protected int $timeout;
    protected int $cacheTtl;

    public function __construct()
    {
        $this->baseUrl     = config('synology.url', 'https://nas-sdm.ipb.ac.id:5001');
        $this->username    = config('synology.username');
        $this->password    = config('synology.password');
        $this->rootFolder  = config('synology.root_folder', '/DSDM');
        $this->sslVerify   = (bool) config('synology.ssl_verify', false);
        $this->sessionName = config('synology.session_name', 'FileStation');
        $this->timeout     = (int) config('synology.timeout', 30);
        $this->cacheTtl    = (int) config('synology.session_cache_ttl', 60);
    }

    /**
     * Create base HTTP client instance with SSL verify & timeout options.
     */
    protected function client(): PendingRequest
    {
        $client = Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout);

        if (! $this->sslVerify) {
            $client = $client->withoutVerifying();
        }

        return $client;
    }

    /**
     * Login to Synology DSM and get Session ID (sid).
     *
     * @param bool $forceRefresh
     * @return string
     * @throws Exception
     */
    public function login(bool $forceRefresh = false): string
    {
        $cacheKey = 'synology_nas_sid_' . md5($this->username ?? '');

        if (! $forceRefresh) {
            $cachedSid = Cache::get($cacheKey);
            if ($cachedSid) {
                return $cachedSid;
            }
        }

        if (empty($this->username) || empty($this->password)) {
            throw new Exception('Kredensial Synology NAS (SYNOLOGY_NAS_USERNAME / SYNOLOGY_NAS_PASSWORD) belum diisi di .env');
        }

        $response = $this->client()->get('/webapi/auth.cgi', [
            'api'     => 'SYNO.API.Auth',
            'version' => 3,
            'method'  => 'login',
            'account' => $this->username,
            'passwd'  => $this->password,
            'session' => $this->sessionName,
            'format'  => 'sid',
        ]);

        if (! $response->successful()) {
            throw new Exception("Gagal menghubungi Synology NAS auth.cgi (HTTP {$response->status()})");
        }

        $data = $response->json();

        if (empty($data['success']) || empty($data['data']['sid'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $errorMsg  = $this->resolveErrorMessage($errorCode);
            throw new Exception("Login Synology gagal (Error Code: {$errorCode} - {$errorMsg})");
        }

        $sid = $data['data']['sid'];
        Cache::put($cacheKey, $sid, now()->addMinutes($this->cacheTtl));

        return $sid;
    }

    /**
     * Get active Session ID (sid).
     */
    public function getSid(bool $forceRefresh = false): string
    {
        return $this->login($forceRefresh);
    }

    /**
     * Invalidate and logout current session.
     */
    public function logout(): bool
    {
        $cacheKey = 'synology_nas_sid_' . md5($this->username ?? '');
        $sid = Cache::get($cacheKey);

        if ($sid) {
            try {
                $this->client()->get('/webapi/auth.cgi', [
                    'api'     => 'SYNO.API.Auth',
                    'version' => 3,
                    'method'  => 'logout',
                    'session' => $this->sessionName,
                    '_sid'    => $sid,
                ]);
            } catch (Exception $e) {
                Log::warning('Synology logout error: ' . $e->getMessage());
            }

            Cache::forget($cacheKey);
        }

        return true;
    }

    /**
     * Execute a Synology Entry API request with auto-retry on expired session.
     */
    protected function requestWithRetry(callable $requestCallback)
    {
        try {
            $sid = $this->getSid();
            $response = $requestCallback($sid);

            $data = $response->json();
            // Code 119 = Invalid session, 105 = Insufficient privilege / Session expired
            if (isset($data['error']['code']) && in_array($data['error']['code'], [105, 119])) {
                $sid = $this->getSid(forceRefresh: true);
                $response = $requestCallback($sid);
            }

            return $response;
        } catch (Exception $e) {
            throw $e;
        }
    }

    /**
     * List isi folder (default: root folder /DSDM).
     *
     * @param string|null $folderPath
     * @param int $offset
     * @param int $limit
     * @param string $filetype 'all'|'file'|'dir'
     * @return array
     */
    public function listFiles(?string $folderPath = null, int $offset = 0, int $limit = 100, string $filetype = 'all'): array
    {
        $path = $folderPath ?: $this->rootFolder;
        $path = '/' . trim($path, '/');

        $response = $this->requestWithRetry(function ($sid) use ($path, $offset, $limit, $filetype) {
            return $this->client()->get('/webapi/entry.cgi', [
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
        });

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            throw new Exception("Gagal list files di '{$path}' (Error {$errorCode}: " . $this->resolveErrorMessage($errorCode) . ")");
        }

        return $data['data']['files'] ?? [];
    }

    /**
     * List daftar root shared folder.
     */
    public function listSharedFolders(): array
    {
        $response = $this->requestWithRetry(function ($sid) {
            return $this->client()->get('/webapi/entry.cgi', [
                'api'        => 'SYNO.FileStation.List',
                'version'    => 2,
                'method'     => 'list_share',
                'additional' => '["real_path","size","owner","time","perm"]',
                '_sid'       => $sid,
            ]);
        });

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            throw new Exception("Gagal list shared folders (Error {$errorCode}: " . $this->resolveErrorMessage($errorCode) . ")");
        }

        return $data['data']['shares'] ?? [];
    }

    /**
     * Mendapatkan metadata detail dari suatu file/folder.
     */
    public function getInfo(string $path): array
    {
        $response = $this->requestWithRetry(function ($sid) use ($path) {
            return $this->client()->get('/webapi/entry.cgi', [
                'api'        => 'SYNO.FileStation.List',
                'version'    => 2,
                'method'     => 'getinfo',
                'path'       => '["' . $path . '"]',
                'additional' => '["size","time","perm","real_path"]',
                '_sid'       => $sid,
            ]);
        });

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            throw new Exception("Gagal getinfo file '{$path}' (Error {$errorCode})");
        }

        return $data['data']['files'][0] ?? [];
    }

    /**
     * Buat folder baru.
     */
    public function createFolder(string $parentFolder, string $folderName, bool $forceParent = true): array
    {
        $parentFolder = '/' . trim($parentFolder, '/');

        $response = $this->requestWithRetry(function ($sid) use ($parentFolder, $folderName, $forceParent) {
            return $this->client()->get('/webapi/entry.cgi', [
                'api'          => 'SYNO.FileStation.CreateFolder',
                'version'      => 2,
                'method'       => 'create',
                'folder_path'  => '"' . $parentFolder . '"',
                'name'         => '"' . $folderName . '"',
                'force_parent' => $forceParent ? 'true' : 'false',
                '_sid'         => $sid,
            ]);
        });

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            throw new Exception("Gagal membuat folder '{$folderName}' di '{$parentFolder}' (Error {$errorCode}: " . $this->resolveErrorMessage($errorCode) . ")");
        }

        return $data['data']['folders'] ?? [];
    }

    /**
     * Upload file ke folder NAS.
     * Sesuai dokumentasi: multipart POST, 'file' ditaruh di akhir form-data.
     *
     * @param string $destinationFolder
     * @param UploadedFile|string $file Instance UploadedFile atau absolute path file lokal
     * @param string|null $customFileName
     * @param bool $overwrite
     * @return array
     */
    public function uploadFile(string $destinationFolder, $file, ?string $customFileName = null, bool $overwrite = true): array
    {
        $destinationFolder = '/' . trim($destinationFolder, '/');

        $sid = $this->getSid();

        $fileName = $customFileName;
        $fileContents = '';

        if ($file instanceof UploadedFile) {
            $fileName = $fileName ?: $file->getClientOriginalName();
            $fileContents = file_get_contents($file->getRealPath());
        } elseif (is_string($file) && file_exists($file)) {
            $fileName = $fileName ?: basename($file);
            $fileContents = file_get_contents($file);
        } else {
            throw new Exception("File yang akan diunggah tidak valid atau tidak ditemukan.");
        }

        $url = $this->baseUrl . "/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=2&method=upload&_sid=" . urlencode($sid);

        $client = Http::timeout($this->timeout * 2);
        if (! $this->sslVerify) {
            $client = $client->withoutVerifying();
        }

        $response = $client->asMultipart()->post($url, [
            [
                'name'     => 'path',
                'contents' => $destinationFolder,
            ],
            [
                'name'     => 'create_parents',
                'contents' => 'true',
            ],
            [
                'name'     => 'overwrite',
                'contents' => $overwrite ? 'true' : 'false',
            ],
            [
                'name'     => 'file',
                'contents' => $fileContents,
                'filename' => $fileName,
            ],
        ]);

        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            throw new Exception("Gagal upload '{$fileName}' ke '{$destinationFolder}' (Error {$errorCode}: " . $this->resolveErrorMessage($errorCode) . ")");
        }

        return $data;
    }

    /**
     * Generate URL untuk membuka atau mendownload file dari browser.
     */
    public function getFileUrl(string $path, string $mode = 'open'): string
    {
        $sid = $this->getSid();

        return sprintf(
            '%s/webapi/entry.cgi?api=SYNO.FileStation.Download&version=2&method=download&path=%s&mode=%s&_sid=%s',
            $this->baseUrl,
            urlencode('["' . $path . '"]'),
            urlencode($mode),
            urlencode($sid)
        );
    }

    /**
     * Hapus file atau folder di NAS.
     */
    public function delete(string $path): bool
    {
        $response = $this->requestWithRetry(function ($sid) use ($path) {
            return $this->client()->get('/webapi/entry.cgi', [
                'api'     => 'SYNO.FileStation.Delete',
                'version' => 2,
                'method'  => 'delete',
                'path'    => '["' . $path . '"]',
                '_sid'    => $sid,
            ]);
        });

        $data = $response->json();

        return ! empty($data['success']);
    }

    /**
     * Diagnostik tes koneksi ke Synology NAS.
     */
    public function testConnection(): array
    {
        $result = [
            'base_url'    => $this->baseUrl,
            'root_folder' => $this->rootFolder,
            'ping'        => false,
            'auth'        => false,
            'list_root'   => false,
            'error'       => null,
            'files_count' => 0,
            'sample_files'=> [],
        ];

        try {
            // 1. Cek query.cgi
            $queryRes = $this->client()->get('/webapi/query.cgi', [
                'api'     => 'SYNO.API.Info',
                'version' => 1,
                'method'  => 'query',
            ]);

            if (! $queryRes->successful()) {
                throw new Exception("Gagal query.cgi HTTP status {$queryRes->status()}");
            }
            $result['ping'] = true;

            // 2. Cek Auth login
            $sid = $this->login(forceRefresh: true);
            $result['auth'] = true;

            // 3. Cek List Root Folder
            $files = $this->listFiles($this->rootFolder, limit: 10);
            $result['list_root'] = true;
            $result['files_count'] = count($files);
            $result['sample_files'] = collect($files)->pluck('name')->toArray();

            return $result;
        } catch (Exception $e) {
            $result['error'] = $e->getMessage();
            return $result;
        }
    }

    /**
     * Resolusi kode error Synology ke pesan yang mudah dipahami.
     */
    protected function resolveErrorMessage(int|string $code): string
    {
        return match ((int) $code) {
            100 => 'Error tidak dikenal (Unknown error)',
            101 => 'Parameter tidak valid (Invalid parameter)',
            102 => 'API tidak didukung oleh perangkat ini',
            103 => 'Method tidak didukung oleh versi API ini',
            104 => 'Versi API tidak didukung',
            105 => 'Hak akses tidak cukup atau sesi telah kedaluwarsa',
            106 => 'Sesi timeout',
            107 => 'Interrupted',
            119 => 'Session ID (_sid) tidak valid atau telah kedaluwarsa',
            400 => 'Akun atau password salah',
            401 => 'Akun dinonaktifkan',
            402 => 'Izin akun ditolak',
            403 => 'Perlu verifikasi 2 langkah (2FA OTP)',
            404 => 'Kode 2FA salah',
            408 => 'Password kedaluwarsa',
            default => "Error code {$code}",
        };
    }
}
