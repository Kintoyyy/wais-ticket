<?php

namespace App\Filament\Admin\Resources\IssueTypeResource\Pages;

use App\Filament\Admin\Resources\IssueTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIssueTypes extends ListRecords
{
    protected static string $resource = IssueTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
