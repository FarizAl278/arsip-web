<?php

namespace Tests\Unit;

use App\Exceptions\NasException;
use App\Models\Pegawai;
use App\Services\Nas\NasAuthClient;
use App\Services\Nas\NasConfig;
use App\Services\Nas\NasFileDeleter;
use App\Services\Nas\NasFileDownloader;
use App\Services\Nas\NasFileUploader;
use App\Services\Nas\PegawaiBerkasLocator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NasModularServicesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'synology.url'         => 'https://nas.example.test:5001',
            'synology.username'    => 'test_user',
            'synology.password'    => 'test_password',
            'synology.root_folder' => '/DSDM',
            'synology.ssl_verify'  => false,
            'synology.timeout'     => 10,
            'synology.debug'       => false,
        ]);

        Cache::flush();
    }

    #[Test]
    public function nas_config_normalizes_paths_and_blocks_traversal(): void
    {
        $config = new NasConfig();

        $this->assertSame('/DSDM/PNS/19800101/sk.pdf', $config->toNasPath('PNS/19800101/sk.pdf'));
        $this->assertSame('/DSDM/PNS/19800101/sk.pdf', $config->toNasPath('/DSDM/PNS/19800101/sk.pdf'));
        $this->assertSame('PNS/19800101/sk.pdf', $config->toRelativePath('/DSDM/PNS/19800101/sk.pdf'));
        $this->assertSame('BERKAS_UMUM/surat.pdf', $config->toRelativePath('BERKAS_UMUM\\surat.pdf'));

        $this->expectException(NasException::class);
        $config->toNasPath('PNS/../../etc/passwd');
    }

    #[Test]
    public function auth_client_automatically_retries_when_session_sid_expires(): void
    {
        Cache::put((new NasConfig())->getSessionCacheKey(), 'expired_sid');

        $entryCalls = 0;

        Http::fake(function ($request) use (&$entryCalls) {
            if (str_contains($request->url(), 'auth.cgi')) {
                return Http::response([
                    'success' => true,
                    'data'    => ['sid' => 'fresh_sid_999'],
                ]);
            }

            $entryCalls++;
            if ($entryCalls === 1) {
                return Http::response([
                    'success' => false,
                    'error'   => ['code' => 119],
                ]);
            }

            return Http::response([
                'success' => true,
                'data'    => ['files' => []],
            ]);
        });

        $auth = new NasAuthClient();
        $res = $auth->requestWithRetry(fn ($sid) => $auth->client()->get('/webapi/entry.cgi', ['_sid' => $sid]));

        $this->assertTrue($res->json('success'));
        $this->assertSame(2, $entryCalls);
        $this->assertSame('fresh_sid_999', $auth->getSid());
    }

    #[Test]
    public function uploader_upload_relative_returns_clean_relative_path(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*' => Http::response([
                'success' => true,
                'data'    => ['sid' => 'sid_ok'],
            ]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response([
                'success' => true,
            ]),
        ]);

        $uploader = new NasFileUploader();
        $file = UploadedFile::fake()->createWithContent('sk_pengangkatan.pdf', '%PDF-1.4 dummy');

        $storedRelativePath = $uploader->uploadRelative('PNS/19800101', $file);

        $this->assertSame('PNS/19800101/sk_pengangkatan.pdf', $storedRelativePath);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'SYNO.FileStation.Upload')
                && str_contains($request->body(), "/DSDM/PNS/19800101\r\n");
        });
    }

    #[Test]
    public function downloader_streams_from_nas_and_falls_back_to_local_public_disk_on_408(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('PNS/19800101/legacy_local.pdf', 'LOCAL_PDF_CONTENT');

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'auth.cgi')) {
                return Http::response(['success' => true, 'data' => ['sid' => 'sid_ok']]);
            }

            if (str_contains(urldecode($request->url()), 'nas_only.pdf')) {
                return Http::response('NAS_PDF_CONTENT', 200);
            }

            // Synology returns HTTP 200 with error 408 JSON when file is absent on NAS
            return Http::response(['success' => false, 'error' => ['code' => 408]], 200);
        });

        $downloader = new NasFileDownloader();

        $nasResponse = $downloader->streamOrFallbackResponse('PNS/19800101/nas_only.pdf');
        $this->assertSame(200, $nasResponse->getStatusCode());
        $this->assertSame('synology-nas', $nasResponse->headers->get('X-Storage-Source'));
        $this->assertSame('NAS_PDF_CONTENT', $nasResponse->getContent());

        $fallbackResponse = $downloader->streamOrFallbackResponse('PNS/19800101/legacy_local.pdf');
        $this->assertSame(200, $fallbackResponse->getStatusCode());
        $this->assertSame('local-public-fallback', $fallbackResponse->headers->get('X-Storage-Source'));
    }

    #[Test]
    public function deleter_removes_both_nas_and_local_legacy_copy(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('PNS/19800101/berkas.pdf', 'DUMMY');

        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*'  => Http::response(['success' => true, 'data' => ['sid' => 'sid_ok']]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response(['success' => true]),
        ]);

        $deleter = new NasFileDeleter();
        $result = $deleter->deleteStoredFile('PNS/19800101/berkas.pdf');

        $this->assertTrue($result);
        $this->assertFalse(Storage::disk('public')->exists('PNS/19800101/berkas.pdf'));
    }

    #[Test]
    public function pegawai_berkas_locator_merges_nas_and_local_files_without_duplicates(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('PNS/19850202/sk_cpns.pdf', 'LOCAL_DUPLICATE');
        Storage::disk('public')->put('PNS/19850202/ijazah_lama.pdf', 'LOCAL_ONLY');

        Http::fake(function ($request) {
            $url = urldecode($request->url());

            if (str_contains($url, 'auth.cgi')) {
                return Http::response(['success' => true, 'data' => ['sid' => 'sid_ok']]);
            }

            if (str_contains($url, 'method=getinfo') && str_contains($url, '/DSDM/PNS/19850202')) {
                return Http::response([
                    'success' => true,
                    'data'    => ['files' => [['name' => '19850202', 'isdir' => true]]],
                ]);
            }

            if (str_contains($url, 'method=list') && str_contains($url, '/DSDM/PNS/19850202')) {
                return Http::response([
                    'success' => true,
                    'data'    => [
                        'files' => [
                            [
                                'name'       => 'sk_cpns.pdf',
                                'path'       => '/DSDM/PNS/19850202/sk_cpns.pdf',
                                'isdir'      => false,
                                'additional' => ['size' => 12345],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response(['success' => false, 'error' => ['code' => 408]]);
        });

        $pegawai = new Pegawai([
            'nip'           => '19850202',
            'nama'          => 'Budi Santoso',
            'jenis_pegawai' => 'Pns',
        ]);

        $locator = new PegawaiBerkasLocator();
        $result  = $locator->findFilesForPegawai($pegawai);

        $this->assertNull($result['error']);
        $this->assertNull($result['danger']);
        $this->assertCount(2, $result['files']);

        $byName = collect($result['files'])->keyBy('name');
        $this->assertSame('nas', $byName['sk_cpns.pdf']['source']);
        $this->assertSame('local', $byName['ijazah_lama.pdf']['source']);
    }
}
