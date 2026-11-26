<?php

namespace App\View\Components;

use App\Services\Nas\PegawaiBerkasLocator;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class ModalBerkas extends Component
{
    public array $files = [];
    public ?string $error = null;
    public ?string $danger = null;
    public ?string $matchedFolder = null;
    public $record;

    public function __construct($record, ?PegawaiBerkasLocator $locator = null)
    {
        $this->record = $record;

        $locator ??= app(PegawaiBerkasLocator::class);
        $result = $locator->findFilesForPegawai($record);

        $this->files         = $result['files'];
        $this->matchedFolder = $result['matched_folder'];
        $this->error         = $result['error'];
        $this->danger        = $result['danger'];
    }

    public function render(): View|Closure|string
    {
        return view('filament.components.modal-berkas');
    }
}
