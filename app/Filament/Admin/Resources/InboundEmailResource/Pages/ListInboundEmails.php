<?php

namespace App\Filament\Admin\Resources\InboundEmailResource\Pages;

use App\Filament\Admin\Resources\InboundEmailResource;
use Filament\Resources\Pages\ListRecords;

class ListInboundEmails extends ListRecords
{
    protected static string $resource = InboundEmailResource::class;

    protected static ?string $title = 'Email to sort';
}
