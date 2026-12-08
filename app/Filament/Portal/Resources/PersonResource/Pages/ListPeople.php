<?php

namespace App\Filament\Portal\Resources\PersonResource\Pages;

use App\Filament\Portal\Resources\PersonResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPeople extends ListRecords
{
    protected static string $resource = PersonResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add a staff member')];
    }
}
