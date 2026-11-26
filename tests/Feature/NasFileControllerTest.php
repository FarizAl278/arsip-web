<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NasFileControllerTest extends TestCase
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
            'synology.debug'       => false,
        ]);

        Cache::flush();
    }

    #[Test]
    public function guest_cannot_access_nas_stream_route(): void
    {
        $response = $this->get('/nas/files/PNS/19800101/rahasia.pdf');

        $response->assertRedirect('/login');
    }

    #[Test]
    public function authenticated_user_can_stream_and_download_nas_file(): void
    {
        Http::fake([
            'https://nas.example.test:5001/webapi/auth.cgi*'  => Http::response(['success' => true, 'data' => ['sid' => 'sid_ok']]),
            'https://nas.example.test:5001/webapi/entry.cgi*' => Http::response('%PDF-1.4 SAMPLE', 200),
        ]);

        $user = User::factory()->make(['id' => 1]);

        $inlineResponse = $this->actingAs($user)->get('/nas/files/PNS/19800101/dokumen.pdf');
        $inlineResponse->assertOk();
        $inlineResponse->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('inline;', (string) $inlineResponse->headers->get('Content-Disposition'));

        $downloadResponse = $this->actingAs($user)->get('/nas/files/PNS/19800101/dokumen.pdf?download=1');
        $downloadResponse->assertOk();
        $this->assertStringContainsString('attachment;', (string) $downloadResponse->headers->get('Content-Disposition'));
    }
}
