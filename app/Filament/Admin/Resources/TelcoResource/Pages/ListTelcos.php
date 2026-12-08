<?php

namespace App\Filament\Admin\Resources\TelcoResource\Pages;

use App\Filament\Admin\Resources\TelcoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListTelcos extends ListRecords
{
    protected static string $resource = TelcoResource::class;

    public function getTabs(): array
    {
        return [
            'active' => Tab::make('Active')->modifyQueryUsing(fn (Builder $query) => $query->where('is_active', true)),
            'archived' => Tab::make('Archived')->modifyQueryUsing(fn (Builder $query) => $query->where('is_active', false)),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
