<?php

namespace App\Console\Commands;

use App\Services\SynologyNasService;
use Illuminate\Console\Command;

class TestNasConnection extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'nas:test';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tes koneksi jaringan, autentikasi, dan listing folder ke Synology NAS SDM IPB';

    /**
     * Execute the console command.
     */
    public function handle(SynologyNasService $nas)
    {
        $this->info('========================================================');
        $this->info('     PENGUJIAN KONEKSI SYNOLOGY NAS SDM IPB             ');
        $this->info('========================================================');

        $url = config('synology.url');
        $user = config('synology.username');
        $root = config('synology.root_folder');

        $this->line("URL NAS       : <comment>{$url}</comment>");
        $this->line("Username      : <comment>" . ($user ? $user : '(KOSONG - belum diisi di .env)') . "</comment>");
        $this->line("Root Folder   : <comment>{$root}</comment>");
        $this->newLine();

        $this->comment('1. Menguji endpoint Info (query.cgi)...');
        $result = $nas->testConnection();

        if ($result['ping']) {
            $this->info('   [OK] Server Synology NAS merespons dengan baik!');
        } else {
            $this->error('   [FAIL] Server NAS tidak merespons.');
        }

        $this->comment('2. Menguji Autentikasi Login (auth.cgi)...');
        if ($result['auth']) {
            $this->info('   [OK] Login berhasil! Session ID (_sid) berhasil diperoleh.');
        } else {
            $this->error('   [FAIL] Login gagal: ' . ($result['error'] ?? 'Periksa username/password'));
            return 1;
        }

        $this->comment("3. Menguji Akses Folder Root ({$root})...");
        if ($result['list_root']) {
            $this->info("   [OK] Berhasil membaca folder {$root}!");
            $this->line("   Jumlah file/folder ditemukan (maks 10 sampel): {$result['files_count']}");
            if (! empty($result['sample_files'])) {
                foreach ($result['sample_files'] as $f) {
                    $this->line("     - {$f}");
                }
            }
        } else {
            $this->error('   [FAIL] Gagal membaca isi folder root: ' . ($result['error'] ?? ''));
            return 1;
        }

        $this->newLine();
        $this->info('Semua uji coba BERHASIL! Aplikasi siap membaca dan mengunggah ke NAS.');
        return 0;
    }
}
