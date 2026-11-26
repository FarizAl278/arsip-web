<?php

namespace App\Http\Controllers;

use App\Services\Nas\NasFileDownloader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NasFileController extends Controller
{
    /**
     * Stream atau download berkas dari Synology NAS (dengan fallback otomatis ke storage lokal).
     */
    public function __invoke(Request $request, string $path, NasFileDownloader $downloader): Response
    {
        $forceDownload = $request->boolean('download');

        return $downloader->streamOrFallbackResponse($path, $forceDownload);
    }
}
