<?php

namespace App\Console\Commands;

use App\Services\SynologyNasService;
use Exception;
use Illuminate\Console\Command;

class TestNasConnection extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'nas:test {--crud : Jalankan pengujian End-to-End CRUD lengkap (buat folder, upload file, cek info, download verifikasi, update overwrite, dan delete)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tes koneksi jaringan, autentikasi, listing folder, dan siklus CRUD (upload/delete) ke Synology NAS SDM IPB';

    /**
     * Execute the console command.
     */
    public function handle(SynologyNasService $nas)
    {
        $this->info('========================================================');
        $this->info('     PENGUJIAN KONEKSI SYNOLOGY NAS SDM IPB             ');
        $this->info('========================================================');

        $url = config('synology.url');
        $user = config('synology.username');
        $root = config('synology.root_folder');

        $this->line("URL NAS       : <comment>{$url}</comment>");
        $this->line("Username      : <comment>" . ($user ? $user : '(KOSONG - belum diisi di .env)') . "</comment>");
        $this->line("Root Folder   : <comment>{$root}</comment>");
        $this->newLine();

        $this->comment('1. Menguji endpoint Info (query.cgi)...');
        $result = $nas->testConnection();

        if ($result['ping']) {
            $this->info('   [OK] Server Synology NAS merespons dengan baik!');
        } else {
            $this->error('   [FAIL] Server NAS tidak merespons.');
        }

        $this->comment('2. Menguji Autentikasi Login (auth.cgi)...');
        if ($result['auth']) {
            $this->info('   [OK] Login berhasil! Session ID (_sid) berhasil diperoleh.');
        } else {
            $this->error('   [FAIL] Login gagal: ' . ($result['error'] ?? 'Periksa username/password'));
            return 1;
        }

        $this->comment("3. Menguji Akses Folder Root ({$root})...");
        if ($result['list_root']) {
            $this->info("   [OK] Berhasil membaca folder {$root}!");
            $this->line("   Jumlah file/folder ditemukan (maks 10 sampel): {$result['files_count']}");
            if (! empty($result['sample_files'])) {
                foreach ($result['sample_files'] as $f) {
                    $this->line("     - {$f}");
                }
            }
        } else {
            $this->error('   [FAIL] Gagal membaca isi folder root: ' . ($result['error'] ?? ''));
            return 1;
        }

        $runCrud = $this->option('crud');

        if (! $runCrud && $this->input->isInteractive()) {
            $this->newLine();
            $runCrud = $this->confirm('Apakah Anda ingin melanjutkan dengan pengujian End-to-End CRUD (Buat Folder, Upload, Download, Overwrite, dan Hapus)?', true);
        }

        if (! $runCrud) {
            $this->newLine();
            $this->info('Uji koneksi dasar BERHASIL!');
            $this->comment('Tip: Jalankan "php artisan nas:test --crud" untuk pengujian upload dan delete file secara otomatis.');
            return 0;
        }

        $this->newLine();
        $this->info('========================================================');
        $this->info('     PENGUJIAN END-TO-END CRUD (UPLOAD & DELETE)        ');
        $this->info('========================================================');

        return $this->runCrudLifecycleTest($nas, $root);
    }

    /**
     * Jalankan siklus hidup CRUD lengkap ke NAS.
     */
    protected function runCrudLifecycleTest(SynologyNasService $nas, string $root): int
    {
        $uniqueSuffix = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $testFolderName = '_e2e_test_' . $uniqueSuffix;
        $testParentFolder = rtrim($root, '/');
        $testFolderPath = $testParentFolder . '/' . $testFolderName;
        $dummyFileName = 'test_arsip_' . $uniqueSuffix . '.txt';
        $dummyFilePathOnNas = $testFolderPath . '/' . $dummyFileName;

        $tempLocalFile = tempnam(sys_get_temp_dir(), 'nas_e2e_');
        $initialContent = "IPB ARSIP SYNOLOGY NAS E2E TEST\nWaktu: " . now()->toIso8601String() . "\nRandom ID: " . $uniqueSuffix . "\n";
        file_put_contents($tempLocalFile, $initialContent);

        $folderCreated = false;
        $fileUploaded = false;

        try {
            // 4. Create Folder
            $this->comment("4. Membuat folder pengujian di NAS ({$testFolderPath})...");
            $nas->createFolder($testParentFolder, $testFolderName);
            $folderCreated = true;
            $this->info("   [OK] Folder '{$testFolderName}' berhasil dibuat di NAS!");

            // 5. Upload File (Create)
            $this->comment("5. Mengunggah file dummy ke folder NAS ({$dummyFileName})...");
            $uploadRes = $nas->uploadFile($testFolderPath, $tempLocalFile, $dummyFileName, overwrite: true);
            $fileUploaded = true;
            $this->info("   [OK] File dummy berhasil diunggah! Respons NAS: " . json_encode($uploadRes));

            // 6. List & Info (Read)
            $this->comment("6. Memverifikasi keberadaan file di folder NAS...");
            $files = $nas->listFiles($testFolderPath);
            $foundFile = collect($files)->firstWhere('name', $dummyFileName);

            if (! $foundFile) {
                throw new Exception("File '{$dummyFileName}' tidak ditemukan di dalam list folder '{$testFolderPath}'.");
            }
            $this->info("   [OK] File terkonfirmasi ada di dalam folder NAS! (Ukuran terdeteksi: " . ($foundFile['additional']['size'] ?? 'N/A') . " bytes)");

            $this->comment("7. Mengambil metadata file via getInfo()...");
            $info = $nas->getInfo($dummyFilePathOnNas);
            $this->info("   [OK] Metadata file berhasil diperoleh! Path riil: " . ($info['additional']['real_path'] ?? $dummyFilePathOnNas));

            // 8. Download & Verify Content
            $this->comment("8. Menguji unduh file langsung dari NAS dan memverifikasi integritas konten...");
            $downloadedContent = $nas->downloadFile($dummyFilePathOnNas);
            if ($downloadedContent !== $initialContent) {
                throw new Exception("Konten file yang diunduh tidak cocok dengan konten asli yang diunggah.");
            }
            $this->info("   [OK] Verifikasi konten sukses 100%! Konten file identik.");

            // 9. Overwrite / Update
            $this->comment("9. Menguji pembaruan file (Update / Overwrite)...");
            $updatedContent = $initialContent . "UPDATED: " . now()->toIso8601String() . "\n";
            file_put_contents($tempLocalFile, $updatedContent);
            $nas->uploadFile($testFolderPath, $tempLocalFile, $dummyFileName, overwrite: true);
            $downloadedUpdated = $nas->downloadFile($dummyFilePathOnNas);
            if ($downloadedUpdated !== $updatedContent) {
                throw new Exception("Konten file setelah overwrite tidak cocok.");
            }
            $this->info("   [OK] Fitur overwrite (update) file berfungsi dengan baik!");

            // 10. Delete File (Delete)
            $this->comment("10. Menghapus file pengujian dari NAS...");
            $deleteFileRes = $nas->delete($dummyFilePathOnNas);
            if (! $deleteFileRes) {
                throw new Exception("Gagal menghapus file '{$dummyFilePathOnNas}'.");
            }
            $fileUploaded = false;
            $this->info("   [OK] File pengujian berhasil dihapus!");

            // 11. Delete Folder (Cleanup)
            $this->comment("11. Menghapus folder pengujian dari NAS...");
            $deleteFolderRes = $nas->delete($testFolderPath);
            if (! $deleteFolderRes) {
                throw new Exception("Gagal menghapus folder '{$testFolderPath}'.");
            }
            $folderCreated = false;
            $this->info("   [OK] Folder pengujian berhasil dihapus!");

            // 12. Final Verification
            $this->comment("12. Memverifikasi status folder uji di NAS setelah penghapusan...");
            $remaining = $nas->listFiles($testParentFolder);
            $folderStillExists = collect($remaining)->contains('name', $testFolderName);
            if ($folderStillExists) {
                $this->warn("   [WARN] Folder masih terdeteksi di NAS.");
            } else {
                $this->info("   [OK] Bersih! Folder sudah tidak ada di NAS.");
            }

            $this->newLine();
            $this->info('========================================================');
            $this->info(' SEMUA TAHAPAN PENGUJIAN END-TO-END CRUD BERHASIL 100%! ');
            $this->info(' NAS SDM IPB Siap Digunakan untuk Penyimpanan Berkas.   ');
            $this->info('========================================================');

            return 0;
        } catch (Exception $e) {
            $this->newLine();
            $this->error('   [FAIL] Terjadi kegagalan saat pengujian CRUD: ' . $e->getMessage());
            return 1;
        } finally {
            // Cleanup local temp file
            if (file_exists($tempLocalFile)) {
                @unlink($tempLocalFile);
            }

            // Cleanup NAS folder if still lingering
            if ($folderCreated || $fileUploaded) {
                $this->comment('   [CLEANUP] Membersihkan folder uji di NAS...');
                try {
                    $nas->delete($testFolderPath);
                    $this->info('   [CLEANUP] Folder uji berhasil dibersihkan.');
                } catch (Exception $cleanupEx) {
                    $this->warn('   [CLEANUP] Catatan: Pembersihan otomatis folder uji gagal: ' . $cleanupEx->getMessage());
                }
            }
        }
    }
}
