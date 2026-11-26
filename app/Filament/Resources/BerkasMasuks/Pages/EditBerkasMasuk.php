<?php

namespace App\Filament\Resources\BerkasMasuks\Pages;

use App\Filament\Resources\BerkasMasuks\BerkasMasukResource;
use App\Services\Nas\NasFileDeleter;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBerkasMasuk extends EditRecord
{
    protected static string $resource = BerkasMasukResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->before(function ($record, NasFileDeleter $deleter) {
                    if ($record->locate) {
                        $deleter->deleteStoredFile($record->locate);
                    }
                }),
        ];
    }
}
