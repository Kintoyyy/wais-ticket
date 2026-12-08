<?php

namespace App\Filament\Admin\Resources\TelcoResource\Pages;

use App\Filament\Admin\Resources\TelcoResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTelco extends EditRecord
{
    protected static string $resource = TelcoResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
