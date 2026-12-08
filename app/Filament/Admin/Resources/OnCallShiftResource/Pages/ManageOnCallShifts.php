<?php

namespace App\Filament\Admin\Resources\OnCallShiftResource\Pages;

use App\Filament\Admin\Resources\OnCallShiftResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageOnCallShifts extends ManageRecords
{
    protected static string $resource = OnCallShiftResource::class;

    protected ?string $subheading = 'Whoever is on call is told about total outages and late tickets. When nobody is, supervisors are told instead.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->using(fn (array $data) => OnCallShiftResource::createShifts($data))];
    }
}
