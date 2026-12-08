<?php

namespace App\Filament\Portal\Resources;

use App\Filament\Portal\Resources\ReportResource\Pages;
use App\Models\MonthlyReport;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReportResource extends Resource
{
    protected static ?string $model = MonthlyReport::class;

    protected static ?string $modelLabel = 'report';

    protected static ?string $slug = 'reports';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 4;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('telco_id', auth()->user()->telco_id)->whereNotNull('shared_at');
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('month', 'desc')->emptyStateHeading('No reports yet')
            ->columns([TextColumn::make('month')->date('F Y', timezone: 'UTC')->weight('medium')])
            ->recordActions([Action::make('pdf')->label('Download')->icon('heroicon-m-arrow-down-tray')->url(fn (MonthlyReport $record) => route('reports.pdf', $record))]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListReports::route('/')];
    }
}
