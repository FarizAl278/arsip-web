<?php

namespace Tests\Feature;

use App\Services\SynologyNasService;
use Exception;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

#[Group('nas')]
#[Group('e2e')]
class SynologyNasEndToEndTest extends TestCase
{
    private ?SynologyNasService $nas = null;
    private string $rootFolder;
    private ?string $testFolderPath = null;
    private ?string $localTempFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        $username = config('synology.username');
        $password = config('synology.password');

        if (empty($username) || empty($password)) {
            $this->markTestSkipped('Kredensial Synology NAS (SYNOLOGY_NAS_USERNAME / SYNOLOGY_NAS_PASSWORD) belum diisi di .env');
        }

        $this->nas = app(SynologyNasService::class);
        $this->rootFolder = config('synology.root_folder', '/DSDM');
    }

    protected function tearDown(): void
    {
        // Cleanup file temporer lokal jika masih ada
        if ($this->localTempFile && file_exists($this->localTempFile)) {
            @unlink($this->localTempFile);
        }

        // Cleanup folder pengujian di NAS jika masih ada
        if ($this->nas && $this->testFolderPath) {
            try {
                $this->nas->delete($this->testFolderPath);
            } catch (Exception) {
                // Abaikan error cleanup pada tearDown
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function test_nas_server_is_reachable_and_can_authenticate(): void
    {
        try {
            $result = $this->nas->testConnection();
        } catch (Exception $e) {
            $this->markTestSkipped('Server Synology NAS tidak dapat dijangkau (pastikan terhubung ke jaringan/VPN IPB): ' . $e->getMessage());
        }

        if (! $result['ping']) {
            $this->markTestSkipped('Server Synology NAS tidak merespons ping query.cgi');
        }

        $this->assertTrue($result['auth'], 'Autentikasi login ke NAS harus berhasil memperoleh SID.');
    }

    #[Test]
    public function test_nas_can_list_root_folder(): void
    {
        try {
            $files = $this->nas->listFiles($this->rootFolder, limit: 5);
        } catch (Exception $e) {
            $this->markTestSkipped('Gagal membaca folder root NAS (pastikan jaringan aktif): ' . $e->getMessage());
        }

        $this->assertIsArray($files, 'Hasil list folder root harus berupa array file/folder.');
    }

    #[Test]
    public function test_nas_full_crud_lifecycle_upload_verify_and_delete(): void
    {
        $uniqueId = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $folderName = '_phpunit_e2e_' . $uniqueId;
        $this->testFolderPath = rtrim($this->rootFolder, '/') . '/' . $folderName;
        $fileName = 'sample_' . $uniqueId . '.txt';
        $fullPathOnNas = $this->testFolderPath . '/' . $fileName;

        // 1. Buat folder pengujian
        try {
            $folderResult = $this->nas->createFolder(rtrim($this->rootFolder, '/'), $folderName);
        } catch (Exception $e) {
            $this->markTestSkipped('Koneksi ke NAS gagal saat createFolder: ' . $e->getMessage());
        }

        $this->assertIsArray($folderResult, 'createFolder harus mengembalikan data array folder.');

        // 2. Siapkan file dummy lokal & Upload (Create)
        $this->localTempFile = tempnam(sys_get_temp_dir(), 'nas_phpunit_');
        $initialContent = "PHPUnit Synology NAS E2E Test\nTimestamp: " . now()->toIso8601String() . "\nPayload: " . $uniqueId;
        file_put_contents($this->localTempFile, $initialContent);

        $uploadResult = $this->nas->uploadFile($this->testFolderPath, $this->localTempFile, $fileName, overwrite: true);
        $this->assertTrue(! empty($uploadResult['success']), 'Proses upload file harus berhasil dengan respons success=true.');

        // 3. Verifikasi file terdaftar di folder (Read: listFiles)
        $files = $this->nas->listFiles($this->testFolderPath);
        $found = collect($files)->firstWhere('name', $fileName);
        $this->assertNotNull($found, "File '{$fileName}' harus ditemukan di dalam folder '{$this->testFolderPath}'.");

        // 4. Verifikasi metadata file (Read: getInfo)
        $info = $this->nas->getInfo($fullPathOnNas);
        $this->assertNotEmpty($info, 'Metadata file getInfo tidak boleh kosong.');
        $this->assertSame($fileName, $info['name'] ?? null);

        // 5. Unduh file dan verifikasi integritas konten (Read: downloadFile)
        $downloaded = $this->nas->downloadFile($fullPathOnNas);
        $this->assertSame($initialContent, $downloaded, 'Konten file yang diunduh dari NAS harus sama persis dengan yang diunggah.');

        // 6. Uji update dengan overwrite file (Update: uploadFile overwrite)
        $updatedContent = $initialContent . "\nUPDATED_FOR_PHPUNIT";
        file_put_contents($this->localTempFile, $updatedContent);
        $this->nas->uploadFile($this->testFolderPath, $this->localTempFile, $fileName, overwrite: true);

        $downloadedAfterUpdate = $this->nas->downloadFile($fullPathOnNas);
        $this->assertSame($updatedContent, $downloadedAfterUpdate, 'Konten file setelah di-overwrite harus sesuai dengan versi terbaru.');

        // 7. Hapus file (Delete: delete file)
        $deleteFileSuccess = $this->nas->delete($fullPathOnNas);
        $this->assertTrue($deleteFileSuccess, 'Penghapusan file pengujian di NAS harus berhasil.');

        // 8. Hapus folder pengujian (Delete: delete folder)
        $deleteFolderSuccess = $this->nas->delete($this->testFolderPath);
        $this->assertTrue($deleteFolderSuccess, 'Penghapusan folder pengujian di NAS harus berhasil.');

        // Reset properti agar tearDown tidak perlu menghapus ulang
        $this->testFolderPath = null;
    }
}

