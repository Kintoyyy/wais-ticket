<?php

namespace App\Filament\Admin\Resources\SlaTargetResource\Pages;

use App\Filament\Admin\Resources\SlaTargetResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSlaTargets extends ManageRecords
{
    protected static string $resource = SlaTargetResource::class;

    protected ?string $subheading = 'How fast we promise to reply and to fix things. Give a company its own target to override the default.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->mutateDataUsing(fn (array $data) => SlaTargetResource::toMinutes($data))->after(fn () => SlaTargetResource::refreshOpenTickets())];
    }
}
