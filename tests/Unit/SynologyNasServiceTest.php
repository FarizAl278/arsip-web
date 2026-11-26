<?php

namespace Tests\Unit;

use App\Services\SynologyNasService;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SynologyNasServiceTest extends TestCase
{
    private SynologyNasService $nas;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'synology.url'         => 'https://nas.example.test:5001',
            'synology.username'    => 'test_user',
            'synology.password'    => 'test_password',
            'synology.root_folder' => '/DSDM/test',
            'synology.ssl_verify'  => false,
            'synology.timeout'     => 10,
        ]);

        Cache::flush();
        $this->nas = new SynologyNasService();
    }

    #[Test]
    public function it_can_login_and_cache_session_id(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'dummy_sid_token_12345'],
            ], 200),
        ]);

        $sid = $this->nas->login();

        $this->assertSame('dummy_sid_token_12345', $sid);
        $this->assertSame('dummy_sid_token_12345', $this->nas->getSid());
    }

    #[Test]
    public function it_throws_exception_on_invalid_login_credentials(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => false,
                'error'   => ['code' => 400],
            ], 200),
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Akun atau password salah');

        $this->nas->login(forceRefresh: true);
    }

    #[Test]
    public function it_can_list_files_in_folder(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'test_sid'],
            ]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response([
                'success' => true,
                'data'    => [
                    'files' => [
                        ['name' => 'surat_tugas.pdf', 'isdir' => false],
                        ['name' => 'subfolder', 'isdir' => true],
                    ],
                ],
            ]),
        ]);

        $files = $this->nas->listFiles('/DSDM/test');

        $this->assertCount(2, $files);
        $this->assertSame('surat_tugas.pdf', $files[0]['name']);
        $this->assertFalse($files[0]['isdir']);
    }

    #[Test]
    public function it_can_upload_file_with_multipart(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'test_sid'],
            ]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response([
                'success' => true,
                'data'    => ['files' => [['name' => 'arsip.pdf']]],
            ]),
        ]);

        $uploadedFile = UploadedFile::fake()->create('arsip.pdf', 100, 'application/pdf');

        $result = $this->nas->uploadFile('/DSDM/test', $uploadedFile, 'arsip.pdf');

        $this->assertTrue($result['success']);

        Http::assertSent(function ($request) {
            $contentType = $request->header('Content-Type')[0] ?? '';

            return str_contains($request->url(), 'SYNO.FileStation.Upload')
                && str_contains($contentType, 'multipart/form-data; boundary=')
                && ! str_contains($request->body(), 'Content-Length:');
        });
    }

    #[Test]
    public function it_can_create_folder(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'test_sid'],
            ]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response([
                'success' => true,
                'data'    => [
                    'folders' => [
                        ['name' => 'folder_baru', 'path' => '/DSDM/test/folder_baru'],
                    ],
                ],
            ]),
        ]);

        $folders = $this->nas->createFolder('/DSDM/test', 'folder_baru');

        $this->assertCount(1, $folders);
        $this->assertSame('folder_baru', $folders[0]['name']);
    }

    #[Test]
    public function it_can_download_file(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'test_sid'],
            ]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response('FILE_BINARY_CONTENT_DUMMY', 200),
        ]);

        $content = $this->nas->downloadFile('/DSDM/test/file.txt');

        $this->assertSame('FILE_BINARY_CONTENT_DUMMY', $content);
    }

    #[Test]
    public function it_can_delete_file_or_folder(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'test_sid'],
            ]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response([
                'success' => true,
            ]),
        ]);

        $deleted = $this->nas->delete('/DSDM/test/file_dihapus.txt');

        $this->assertTrue($deleted);
    }
}

