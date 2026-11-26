<?php

namespace App\Filament\Components;

use App\Services\Nas\NasFileDeleter;
use App\Services\Nas\NasFileDownloader;
use App\Services\Nas\NasFileUploader;
use App\Services\Nas\NasLogger;
use App\Services\Nas\PegawaiBerkasLocator;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class NasFileUpload
{
    /**
     * Buat komponen Filament FileUpload modular yang terhubung langsung ke Synology NAS.
     */
    public static function make(string $name = 'locate'): FileUpload
    {
        return FileUpload::make($name)
            ->preserveFilenames()
            ->fetchFileInformation(false)
            ->openable()
            ->downloadable()
            ->previewable()
            ->saveUploadedFileUsing(static function (BaseFileUpload $component, TemporaryUploadedFile $file): ?string {
                $directory = (string) ($component->getDirectory() ?? '');
                $fileName  = $component->getUploadedFileNameForStorage($file);

                try {
                    return app(NasFileUploader::class)->uploadRelative(
                        relativeDirectory: $directory,
                        file: $file,
                        customFileName: $fileName,
                        overwrite: true,
                    );
                } catch (Throwable $e) {
                    app(NasLogger::class)->error('filament.upload', 'Gagal menyimpan file dari form Filament ke NAS', [
                        'field'     => $component->getName(),
                        'directory' => $directory,
                        'file_name' => $fileName,
                        'error'     => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->danger()
                        ->title('Gagal Mengunggah Berkas ke Synology NAS')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    throw (new Halt())->rollBackDatabaseTransaction();
                }
            })
            ->getUploadedFileUsing(static function (BaseFileUpload $component, string $file, string | array | null $storedFileNames): ?array {
                if (blank($file)) {
                    return null;
                }

                $downloader = app(NasFileDownloader::class);
                $displayName = ($component->isMultiple() ? ($storedFileNames[$file] ?? null) : $storedFileNames) ?? basename($file);

                return [
                    'name' => $displayName,
                    'size' => 0,
                    'type' => $downloader->guessMimeType($displayName),
                    'url'  => $downloader->getAppStreamUrl($file),
                ];
            })
            ->deleteUploadedFileUsing(static function (string $file): void {
                app(NasFileDeleter::class)->deleteStoredFile($file);
            });
    }

    /**
     * Preset khusus berkas kepegawaian: otomatis menentukan folder tujuan
     * {JENIS_PEGAWAI}/{NIP} atau BERKAS_UMUM berdasarkan nilai field NIP pada form.
     */
    public static function forPegawaiBerkas(string $name = 'locate', string $nipField = 'nip'): FileUpload
    {
        return static::make($name)
            ->directory(static function ($get) use ($nipField): string {
                return app(PegawaiBerkasLocator::class)->resolveUploadDirectory($get($nipField));
            });
    }
}
