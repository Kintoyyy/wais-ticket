<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Admin\Resources\MonitorAlertResource;
use App\Models\LibrenmsConnection;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class AlertsRelationManager extends RelationManager
{
    protected static string $relationship = 'monitorAlerts';

    protected static ?string $title = 'Alerts and faults';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-bell-alert';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return $ownerRecord->monitorAlerts()->unhandled()->count() ?: null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return 'danger';
    }

    public function table(Table $table): Table
    {
        return MonitorAlertResource::table($table)
            ->modelLabel('alert')
            ->description(fn () => $this->source())
            ->emptyStateHeading('No alerts')->emptyStateDescription(null)
            ->headerActions([
                Action::make('open')->label('Open LibreNMS')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                    ->visible(fn () => $this->connection() !== null)
                    ->url(fn () => $this->connection()?->base_url, shouldOpenInNewTab: true),
            ]);
    }

    private function connection(): ?LibrenmsConnection
    {
        return $this->getOwnerRecord()->librenmsConnection;
    }

    private function source(): string
    {
        $connection = $this->connection();

        return match (true) {
            ! $connection => 'Connect LibreNMS to see its alerts here.',
            ! $connection->is_enabled => 'Checking this LibreNMS is turned off, so this is out of date.',
            $connection->failing_since !== null => "LibreNMS stopped answering {$connection->failing_since->diffForHumans()}, so this may be out of date. {$connection->last_error}",
            ! $connection->last_success_at => 'Waiting for the first check.',
            default => "Checked every minute. Last checked {$connection->last_success_at->diffForHumans()}.",
        };
    }
}
