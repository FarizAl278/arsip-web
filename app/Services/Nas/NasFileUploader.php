<?php

namespace App\Services\Nas;

use App\Exceptions\NasException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

class NasFileUploader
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
     * Upload file ke folder relatif di dalam root NAS (misal: "PNS/19800101")
     * dan kembalikan relative path yang siap disimpan di database (misal: "PNS/19800101/sk.pdf").
     *
     * @param UploadedFile|string $file
     */
    public function uploadRelative(
        string $relativeDirectory,
        mixed $file,
        ?string $customFileName = null,
        bool $overwrite = true,
    ): string {
        $cleanRelDir = $this->config->toRelativePath($relativeDirectory);
        $destinationNasFolder = $this->config->toNasPath($cleanRelDir);

        [$resolvedFileName] = $this->extractFilePayload($file, $customFileName);

        $this->upload($destinationNasFolder, $file, $resolvedFileName, $overwrite);

        return $cleanRelDir !== ''
            ? "{$cleanRelDir}/{$resolvedFileName}"
            : $resolvedFileName;
    }

    /**
     * Upload file ke full path folder NAS (misal: "/DSDM/PNS/19800101").
     *
     * @param UploadedFile|string $file Instance UploadedFile (termasuk Livewire TemporaryUploadedFile) atau path file lokal
     */
    public function upload(
        string $destinationFolder,
        mixed $file,
        ?string $customFileName = null,
        bool $overwrite = true,
    ): array {
        $cleanDestFolder = $this->config->formatExplicitNasPath($destinationFolder);
        [$fileName, $fileContents] = $this->extractFilePayload($file, $customFileName);
        $fileSize = strlen($fileContents);

        $startTime = microtime(true);
        $winningStrategy = null;

        $response = $this->auth->requestWithRetry(function (string $sid) use (
            $cleanDestFolder,
            $fileName,
            $fileContents,
            $overwrite,
            &$winningStrategy,
        ) {
            $synoToken = $this->auth->getSynoToken();

            // Strategi 1: Parameter routing (api, version, method, _sid) di Query URL,
            // body multipart RFC 1867 bersih tanpa sub-header Content-Length per-part.
            $queryUrl = $this->config->baseUrl
                . '/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=2&method=upload&_sid='
                . urlencode($sid);

            if ($synoToken) {
                $queryUrl .= '&SynoToken=' . urlencode($synoToken);
            }

            $res1 = $this->sendRawMultipartUpload($queryUrl, $sid, $synoToken, [
                'path'           => $cleanDestFolder,
                'create_parents' => 'true',
                'overwrite'      => $overwrite ? 'true' : 'false',
            ], 'file', $fileName, $fileContents);

            if (! empty($res1->json('success'))) {
                $winningStrategy = 'v2_query_params';

                return $res1;
            }

            // Strategi 2: _sid di Query URL, semua parameter di dalam body multipart RFC 1867.
            $entryUrl = $this->config->baseUrl . '/webapi/entry.cgi?_sid=' . urlencode($sid);
            if ($synoToken) {
                $entryUrl .= '&SynoToken=' . urlencode($synoToken);
            }

            $res2 = $this->sendRawMultipartUpload($entryUrl, $sid, $synoToken, [
                'api'            => 'SYNO.FileStation.Upload',
                'version'        => '2',
                'method'         => 'upload',
                'path'           => $cleanDestFolder,
                'create_parents' => 'true',
                'overwrite'      => $overwrite ? 'true' : 'false',
            ], 'file', $fileName, $fileContents);

            if (! empty($res2->json('success'))) {
                $winningStrategy = 'v2_body_params';

                return $res2;
            }

            // Strategi 3: API Version 3 (overwrite='overwrite'/'skip', field file='filename')
            $queryUrlV3 = $this->config->baseUrl
                . '/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=3&method=upload&_sid='
                . urlencode($sid);

            if ($synoToken) {
                $queryUrlV3 .= '&SynoToken=' . urlencode($synoToken);
            }

            $res3 = $this->sendRawMultipartUpload($queryUrlV3, $sid, $synoToken, [
                'path'           => $cleanDestFolder,
                'create_parents' => 'true',
                'overwrite'      => $overwrite ? 'overwrite' : 'skip',
            ], 'filename', $fileName, $fileContents);

            if (! empty($res3->json('success'))) {
                $winningStrategy = 'v3_query_params';
            }

            return $res3;
        }, 'file.upload');

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);
        $data = $response->json();

        if (empty($data['success'])) {
            $errorCode = $data['error']['code'] ?? 'Unknown';
            $errors    = $data['error']['errors'] ?? [];
            $subErrors = ! empty($errors) ? ' [Detail: ' . json_encode($errors) . ']' : '';
            $errorMsg  = $this->errorResolver->resolve($errorCode, 'filestation');
            $fullMsg   = "Gagal upload '{$fileName}' ke '{$cleanDestFolder}' (Error {$errorCode}: {$errorMsg}{$subErrors})";

            $this->logger->error('file.upload', $fullMsg, [
                'destination' => $cleanDestFolder,
                'file_name'   => $fileName,
                'size_bytes'  => $fileSize,
                'error_code'  => $errorCode,
                'sub_errors'  => $errors,
                'duration_ms' => $durationMs,
            ]);

            throw new NasException(
                message: $fullMsg,
                nasErrorCode: $errorCode,
                nasContext: 'filestation',
                nasPath: "{$cleanDestFolder}/{$fileName}",
                details: is_array($errors) ? $errors : [],
            );
        }

        $this->logger->info('file.upload', "Berhasil upload '{$fileName}' ke '{$cleanDestFolder}'", [
            'destination' => $cleanDestFolder,
            'file_name'   => $fileName,
            'size_bytes'  => $fileSize,
            'strategy'    => $winningStrategy ?? 'unknown',
            'duration_ms' => $durationMs,
        ]);

        return $data;
    }

    /**
     * Ekstrak nama file bersih dan binary payload dari UploadedFile / TemporaryUploadedFile / path string.
     *
     * @return array{0: string, 1: string}
     */
    protected function extractFilePayload(mixed $file, ?string $customFileName = null): array
    {
        $fileName = $customFileName ? basename(str_replace('\\', '/', $customFileName)) : null;

        if ($file instanceof UploadedFile) {
            $fileName = $fileName ?: $file->getClientOriginalName();
            $realPath = $file->getRealPath();

            if ($realPath && is_file($realPath)) {
                $contents = file_get_contents($realPath);
            } else {
                // Fallback untuk Livewire TemporaryUploadedFile pada disk non-standar / fake disk
                $contents = $file->get();
            }

            if ($contents === false || $contents === null) {
                throw new NasException("Gagal membaca isi file upload sementara '{$fileName}'.", nasContext: 'upload');
            }

            return [$fileName, $contents];
        }

        if (is_string($file) && is_file($file)) {
            $fileName = $fileName ?: basename(str_replace('\\', '/', $file));
            $contents = file_get_contents($file);

            if ($contents === false) {
                throw new NasException("Gagal membaca file lokal '{$file}'.", nasContext: 'upload', nasPath: $file);
            }

            return [$fileName, $contents];
        }

        throw new NasException('File yang akan diunggah tidak valid atau tidak ditemukan.', nasContext: 'upload');
    }

    /**
     * Kirim request multipart/form-data murni sesuai RFC 1867 (Browser-compatible)
     * tanpa injeksi sub-header 'Content-Length' per-part milik Guzzle MultipartStream
     * yang menyebabkan error 401 pada parser C Synology DSM.
     */
    protected function sendRawMultipartUpload(
        string $url,
        string $sid,
        ?string $synoToken,
        array $fields,
        string $fileFieldName,
        string $fileName,
        string $fileContents,
    ): Response {
        $boundary = '----WebKitFormBoundary' . bin2hex(random_bytes(8));
        $eol = "\r\n";
        $body = '';

        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}{$eol}";
            $body .= "Content-Disposition: form-data; name=\"{$name}\"{$eol}{$eol}";
            $body .= "{$value}{$eol}";
        }

        // Sesuai spesifikasi Synology: bagian binary file WAJIB berada di urutan paling akhir
        $safeHeaderFileName = str_replace(['"', "\r", "\n"], '_', $fileName);
        $body .= "--{$boundary}{$eol}";
        $body .= "Content-Disposition: form-data; name=\"{$fileFieldName}\"; filename=\"{$safeHeaderFileName}\"{$eol}";
        $body .= "Content-Type: application/octet-stream{$eol}{$eol}";
        $body .= $fileContents . $eol;
        $body .= "--{$boundary}--{$eol}";

        $headers = [
            'Cookie' => "id={$sid}",
        ];

        if ($synoToken) {
            $headers['X-SYNO-TOKEN'] = $synoToken;
        }

        $client = Http::timeout($this->config->timeout * 2)
            ->withHeaders($headers);

        if (! $this->config->sslVerify) {
            $client = $client->withoutVerifying();
        }

        return $client
            ->withBody($body, "multipart/form-data; boundary={$boundary}")
            ->post($url);
    }
}
