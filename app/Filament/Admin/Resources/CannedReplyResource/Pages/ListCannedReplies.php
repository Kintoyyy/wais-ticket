<?php

namespace App\Filament\Admin\Resources\CannedReplyResource\Pages;

use App\Filament\Admin\Resources\CannedReplyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCannedReplies extends ListRecords
{
    protected static string $resource = CannedReplyResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
