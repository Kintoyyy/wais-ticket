<?php

namespace App\Filament\Admin\Resources\OutageResource\Pages;

use App\Filament\Admin\Resources\OutageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOutages extends ListRecords
{
    protected static string $resource = OutageResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Announce an outage')];
    }
}
