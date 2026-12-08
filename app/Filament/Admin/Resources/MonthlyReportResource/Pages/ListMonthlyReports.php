<?php

namespace App\Filament\Admin\Resources\MonthlyReportResource\Pages;

use App\Filament\Admin\Resources\MonthlyReportResource;
use App\Models\MonthlyReport;
use App\Models\Telco;
use App\Services\Reports\MonthlyReports;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;

class ListMonthlyReports extends ListRecords
{
    protected static string $resource = MonthlyReportResource::class;

    protected function getHeaderActions(): array
    {
        $now = fn () => CarbonImmutable::now(config('app.display_timezone'))->startOfMonth();

        return [
            Action::make('make')->label('Make a report')->icon('heroicon-m-plus')
                ->visible(fn () => auth()->user()->can('create', MonthlyReport::class))
                ->schema([
                    Select::make('telco_id')->label('Company')->required()->searchable()->options(fn () => Telco::orderBy('name')->pluck('name', 'id')),
                    Select::make('month')->required()->options(fn () => collect(range(0, 11))->mapWithKeys(fn (int $n) => [$now()->subMonths($n)->format('Y-m') => $now()->subMonths($n)->format('F Y').($n === 0 ? ' (so far)' : '')])),
                ])
                ->action(function (array $data): void {
                    $report = app(MonthlyReports::class)->draft(Telco::findOrFail($data['telco_id']), CarbonImmutable::createFromFormat('!Y-m', $data['month']));
                    $this->redirect(MonthlyReportResource::getUrl('view', ['record' => $report]));
                }),
        ];
    }
}
