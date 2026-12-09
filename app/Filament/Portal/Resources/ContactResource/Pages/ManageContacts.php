<?php

namespace App\Filament\Portal\Resources\ContactResource\Pages;

use App\Filament\Portal\Resources\ContactResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageContacts extends ManageRecords
{
    protected static string $resource = ContactResource::class;

    public function getSubheading(): string
    {
        return 'The people we should call when something is urgent.';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add a contact')->modalHeading('Add a contact')
            ->mutateDataUsing(fn (array $data) => [...$data, 'added_by_company' => true])];
    }
}
