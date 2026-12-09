<?php

namespace App\Filament\Admin\Resources\MonitorAlertResource\Pages;

use App\Filament\Admin\Resources\MonitorAlertResource;
use Filament\Resources\Pages\ListRecords;

class ListMonitorAlerts extends ListRecords
{
    protected static string $resource = MonitorAlertResource::class;

    protected static ?string $title = 'Alerts and faults';
}
