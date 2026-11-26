<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Pegawai extends Model
{
    protected $guarded = [];
    
    protected $table = 'pegawai';

    /**
     * Helper untuk memetakan jenis_pegawai ke nama folder penyimpanan:
     * - KONTRAK
     * - PEGAWAI TETAP
     * - Pensiun
     * - PNS
     */
    public static function mapJenisPegawaiToFolder(?string $jenisPegawai): string
    {
        $normalized = strtolower(trim((string) $jenisPegawai));

        return match ($normalized) {
            'non pns kontrak', 'kontrak' => 'KONTRAK',
            'non pns tetap', 'pegawai tetap' => 'PEGAWAI TETAP',
            'pensiun' => 'Pensiun',
            'pns' => 'PNS',
            default => !empty($jenisPegawai) ? $jenisPegawai : 'LAINNYA',
        };
    }

    /**
     * Accessor untuk nama folder jenis pegawai: $pegawai->folder_jenis_pegawai
     */
    public function getFolderJenisPegawaiAttribute(): string
    {
        return self::mapJenisPegawaiToFolder($this->jenis_pegawai);
    }

    /**
     * Helper instance method untuk nama folder jenis pegawai: $pegawai->getFolderJenisPegawai()
     */
    public function getFolderJenisPegawai(): string
    {
        return self::mapJenisPegawaiToFolder($this->jenis_pegawai);
    }

    /**
     * Helper untuk mendapatkan path folder penyimpanan pegawai: {folder_jenis_pegawai}/{nip}
     */
    public function getStoragePath(): string
    {
        return "{$this->folder_jenis_pegawai}/{$this->nip}";
    }
}
