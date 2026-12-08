<?php

namespace App\Filament\Admin\Resources\IssueTypeResource\Pages;

use App\Filament\Admin\Resources\IssueTypeResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditIssueType extends EditRecord
{
    protected static string $resource = IssueTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
