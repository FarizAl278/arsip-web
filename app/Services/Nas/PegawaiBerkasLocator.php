<?php

namespace App\Services\Nas;

use App\Models\Pegawai;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PegawaiBerkasLocator
{
    public function __construct(
        protected ?NasConfig $config = null,
        protected ?NasFolderManager $folders = null,
        protected ?NasFileDownloader $downloader = null,
        protected ?NasLogger $logger = null,
    ) {
        $this->config ??= new NasConfig();
        $this->logger ??= new NasLogger($this->config);
        $errorResolver = new NasErrorResolver();
        $auth = new NasAuthClient($this->config, $errorResolver, $this->logger);
        $this->folders ??= new NasFolderManager($auth, $this->config, $errorResolver, $this->logger);
        $this->downloader ??= new NasFileDownloader($auth, $this->config, $errorResolver, $this->logger);
    }

    /**
     * Tentukan relative directory tujuan untuk upload berkas berdasarkan NIP pegawai.
     * Contoh: "PNS/198001012005011001" atau "BERKAS_UMUM" jika tanpa NIP.
     */
    public function resolveUploadDirectory(?string $nip): string
    {
        $cleanNip = trim((string) $nip);

        if ($cleanNip === '') {
            return 'BERKAS_UMUM';
        }

        $pegawai = Pegawai::where('nip', $cleanNip)->first();
        $folderJenis = $pegawai ? $pegawai->folder_jenis_pegawai : 'LAINNYA';

        return "{$folderJenis}/{$cleanNip}";
    }

    /**
     * Cari seluruh berkas scan milik seorang Pegawai dari Synology NAS
     * (dengan fallback/penggabungan dari Storage::disk('public') untuk data lokal lama).
     *
     * @return array{
     *   files: array<int, array{name: string, path: string, url: string, download_url: string, source: string, size: int|null}>,
     *   matched_folder: string|null,
     *   error: string|null,
     *   danger: string|null
     * }
     */
    public function findFilesForPegawai(Pegawai $pegawai): array
    {
        $folderJenis = $pegawai->folder_jenis_pegawai;
        $nip         = trim((string) $pegawai->nip);

        if ($nip === '') {
            return [
                'files'          => [],
                'matched_folder' => null,
                'error'          => 'NIP pegawai kosong.',
                'danger'         => null,
            ];
        }

        $collectedFiles = [];
        $matchedFolders = [];
        $nasError       = null;

        // 1. Cari di Synology NAS
        try {
            $nasFolder = $this->findMatchingNasFolder($folderJenis, $nip);

            if ($nasFolder !== null) {
                $matchedFolders[] = $nasFolder;
                $nasEntries = $this->folders->listFiles($nasFolder, offset: 0, limit: 1000, filetype: 'file');

                foreach ($nasEntries as $entry) {
                    if (! empty($entry['isdir'])) {
                        continue;
                    }

                    $name = $entry['name'] ?? null;
                    if (! $name) {
                        continue;
                    }

                    $fullEntryPath = $entry['path'] ?? (rtrim($nasFolder, '/') . '/' . $name);
                    $relativePath  = $this->config->toRelativePath($fullEntryPath);

                    $collectedFiles[$name] = [
                        'name'         => $name,
                        'path'         => $relativePath,
                        'url'          => $this->downloader->getAppStreamUrl($relativePath, download: false),
                        'download_url' => $this->downloader->getAppStreamUrl($relativePath, download: true),
                        'source'       => 'nas',
                        'size'         => $entry['additional']['size'] ?? null,
                    ];
                }
            }
        } catch (Throwable $e) {
            $nasError = $e->getMessage();
            $this->logger->warning('pegawai.locator', "Gagal mencari berkas pegawai '{$nip}' di NAS, memeriksa fallback lokal", [
                'nip'          => $nip,
                'folder_jenis' => $folderJenis,
                'error'        => $nasError,
            ]);
        }

        // 2. Fallback / penggabungan dengan Storage::disk('public') untuk berkas lokal legacy
        $localFolder = $this->findMatchingLocalFolder($folderJenis, $nip);
        if ($localFolder !== null) {
            $matchedFolders[] = "local:{$localFolder}";
            $localFiles = Storage::disk('public')->files($localFolder);

            foreach ($localFiles as $localFilePath) {
                $name = basename($localFilePath);
                if (isset($collectedFiles[$name])) {
                    continue; // Prioritaskan versi NAS jika nama file sama
                }

                $relativePath = ltrim(str_replace('\\', '/', $localFilePath), '/');

                $collectedFiles[$name] = [
                    'name'         => $name,
                    'path'         => $relativePath,
                    'url'          => $this->downloader->getAppStreamUrl($relativePath, download: false),
                    'download_url' => $this->downloader->getAppStreamUrl($relativePath, download: true),
                    'source'       => 'local',
                    'size'         => null,
                ];
            }
        }

        if (empty($matchedFolders)) {
            $errorMsg = "Folder tidak ditemukan untuk NIP: {$nip} (Folder: {$folderJenis})";
            if ($nasError) {
                $errorMsg .= " — Catatan koneksi NAS: {$nasError}";
            }

            return [
                'files'          => [],
                'matched_folder' => null,
                'error'          => $errorMsg,
                'danger'         => null,
            ];
        }

        $filesList = array_values($collectedFiles);
        $folderLabel = implode(', ', $matchedFolders);

        if (empty($filesList)) {
            return [
                'files'          => [],
                'matched_folder' => $folderLabel,
                'error'          => null,
                'danger'         => "Folder ditemukan ({$folderLabel}), tapi tidak ada file di dalamnya.",
            ];
        }

        return [
            'files'          => $filesList,
            'matched_folder' => $folderLabel,
            'error'          => null,
            'danger'         => null,
        ];
    }

    /**
     * Cari folder milik NIP di Synology NAS:
     * - Cek path langsung {ROOT}/{folderJenis}/{nip} terlebih dahulu (cepat, O(1))
     * - Jika belum ketemu, cari subfolder yang mengandung NIP di dalam {ROOT}/{folderJenis}
     * - Fallback cek di dalam {ROOT}/DataScan
     */
    protected function findMatchingNasFolder(string $folderJenis, string $nip): ?string
    {
        $directNasFolder = $this->config->toNasPath("{$folderJenis}/{$nip}");
        if ($this->folders->exists($directNasFolder)) {
            return $directNasFolder;
        }

        $jenisNasFolder = $this->config->toNasPath($folderJenis);
        if ($this->folders->exists($jenisNasFolder)) {
            $dirs = $this->folders->listFiles($jenisNasFolder, offset: 0, limit: 5000, filetype: 'dir');
            $matched = collect($dirs)->first(
                static fn (array $dir) => str_contains(strtolower((string) ($dir['name'] ?? '')), strtolower($nip))
            );

            if ($matched) {
                return $matched['path'] ?? ($jenisNasFolder . '/' . $matched['name']);
            }
        }

        $legacyDataScanNas = $this->config->toNasPath('DataScan');
        if ($this->folders->exists($legacyDataScanNas)) {
            $legacyDirs = $this->folders->listFiles($legacyDataScanNas, offset: 0, limit: 5000, filetype: 'dir');
            $matchedLegacy = collect($legacyDirs)->first(
                static fn (array $dir) => str_contains(strtolower((string) ($dir['name'] ?? '')), strtolower($nip))
            );

            if ($matchedLegacy) {
                return $matchedLegacy['path'] ?? ($legacyDataScanNas . '/' . $matchedLegacy['name']);
            }
        }

        return null;
    }

    /**
     * Cari folder milik NIP di Storage::disk('public') lokal (untuk dukungan berkas lama).
     */
    protected function findMatchingLocalFolder(string $folderJenis, string $nip): ?string
    {
        $publicDisk = Storage::disk('public');

        $directLocal = "{$folderJenis}/{$nip}";
        if ($publicDisk->exists($directLocal)) {
            return $directLocal;
        }

        if ($publicDisk->exists($folderJenis)) {
            $folders = $publicDisk->directories($folderJenis);
            $matched = collect($folders)->first(
                static fn (string $folder) => str_contains(strtolower(str_replace('\\', '/', $folder)), strtolower($nip))
            );

            if ($matched) {
                return $matched;
            }
        }

        if ($publicDisk->exists('DataScan')) {
            $legacyFolders = $publicDisk->directories('DataScan');
            $matchedLegacy = collect($legacyFolders)->first(
                static fn (string $folder) => str_contains(strtolower(str_replace('\\', '/', $folder)), strtolower($nip))
            );

            if ($matchedLegacy) {
                return $matchedLegacy;
            }
        }

        return null;
    }
}
