<?php

namespace App\Models;

use App\Services\Nas\NasFileDownloader;
use Illuminate\Database\Eloquent\Model;

class BerkasMasuk extends Model
{
    protected $table = 'berkas_masuk';
    protected $guarded = [];

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'nip', 'nip');
    }

    public function getFileStreamUrl(bool $download = false): ?string
    {
        if (blank($this->locate)) {
            return null;
        }

        return app(NasFileDownloader::class)->getAppStreamUrl($this->locate, $download);
    }
}
