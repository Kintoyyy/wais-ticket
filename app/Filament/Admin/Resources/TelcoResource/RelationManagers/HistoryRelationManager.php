<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;

/** A tab rather than a table: it shows tickets, alerts, outages and planned work in one list. */
class HistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'tickets';

    protected static ?string $title = 'History';

    protected string $view = 'filament.history-tab';
}
