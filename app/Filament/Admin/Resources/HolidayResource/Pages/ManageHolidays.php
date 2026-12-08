<?php

namespace App\Filament\Admin\Resources\HolidayResource\Pages;

use App\Filament\Admin\Resources\HolidayResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageHolidays extends ManageRecords
{
    protected static string $resource = HolidayResource::class;

    protected ?string $subheading = 'Days that do not count as working time.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
