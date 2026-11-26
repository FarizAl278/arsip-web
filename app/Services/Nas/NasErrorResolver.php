<?php

namespace App\Services\Nas;

class NasErrorResolver
{
    /**
     * Resolusi kode error Synology WebAPI ke pesan bahasa Indonesia yang mudah di-debug.
     *
     * @param int|string $code
     * @param string $context 'filestation'|'auth'|'common'
     */
    public function resolve(int|string $code, string $context = 'filestation'): string
    {
        if (! is_numeric($code)) {
            return "Error tidak diketahui ({$code})";
        }

        $numericCode = (int) $code;

        $common = match ($numericCode) {
            100 => 'Error tidak dikenal (Unknown error)',
            101 => 'Parameter tidak valid (Invalid parameter)',
            102 => 'API tidak didukung oleh perangkat ini',
            103 => 'Method tidak didukung oleh versi API ini',
            104 => 'Versi API tidak didukung',
            105 => 'Hak akses tidak cukup atau sesi telah kedaluwarsa',
            106 => 'Sesi timeout',
            107 => 'Koneksi terputus (Interrupted)',
            119 => 'Session ID (_sid) tidak valid atau telah kedaluwarsa',
            default => null,
        };

        if ($common !== null) {
            return $common;
        }

        if ($context === 'auth') {
            return match ($numericCode) {
                400 => 'Akun atau password salah',
                401 => 'Akun dinonaktifkan',
                402 => 'Izin akun ditolak',
                403 => 'Perlu verifikasi 2 langkah (2FA OTP)',
                404 => 'Kode 2FA salah',
                408 => 'Password kedaluwarsa',
                default => "Auth error code {$numericCode}",
            };
        }

        return match ($numericCode) {
            400 => 'Operasi file tidak valid (Invalid parameter of file operation)',
            401 => 'Operasi file ditolak / sesi upload tidak dikenali (Unknown error of file operation)',
            402 => 'Sistem NAS sedang sibuk (System is too busy)',
            403 => 'Pengguna tidak ditemukan di NAS',
            404 => 'Grup pengguna tidak ditemukan di NAS',
            407 => 'Izin operasi ditolak (Operation not permitted / batasan hak akses folder)',
            408 => 'Folder atau file tujuan tidak ditemukan (No such file or directory)',
            414 => 'File sudah ada (File already exists)',
            416 => 'Folder target hanya read-only',
            418 => 'Ukuran file melebihi batas maksimum',
            default => "FileStation error code {$numericCode}",
        };
    }
}
