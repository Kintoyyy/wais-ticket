<?php

namespace App\Filament\Admin\Resources\AssetResource\Pages;

use App\Filament\Admin\Resources\AssetResource;
use App\Models\Asset;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewAsset extends ViewRecord
{
    protected static string $resource = AssetResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('librenms')->label('Open in LibreNMS')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                ->visible(fn (Asset $record) => $record->connection && $record->librenms_device_id)
                ->url(fn (Asset $record) => rtrim($record->connection->base_url, '/')."/device/{$record->librenms_device_id}", shouldOpenInNewTab: true),
            EditAction::make(),
        ];
    }
}
