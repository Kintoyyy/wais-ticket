<?php

namespace App\Filament\Admin\Resources\MonthlyReportResource\Pages;

use App\Filament\Admin\Resources\MonthlyReportResource;
use App\Models\MonthlyReport;
use App\Services\Reports\MonthlyReports;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewMonthlyReport extends ViewRecord
{
    protected static string $resource = MonthlyReportResource::class;

    public function getTitle(): string
    {
        return "{$this->getRecord()->telco->name}, {$this->getRecord()->month->format('F Y')}";
    }

    public function getSubheading(): string
    {
        return $this->getRecord()->shared_at ? 'Shared with the company' : 'Draft: only we can see this';
    }

    protected function getHeaderActions(): array
    {
        $draft = fn (MonthlyReport $record) => auth()->user()->can('update', $record);

        return [
            Action::make('share')->label('Share with the company')->icon('heroicon-m-paper-airplane')->requiresConfirmation()
                ->modalDescription('Their managers get an email and can open it in the portal. It can no longer be changed.')
                ->visible($draft)
                ->action(function (MonthlyReport $record): void {
                    app(MonthlyReports::class)->share($record, auth()->user());
                    Notification::make()->success()->title('Shared')->send();
                }),
            EditAction::make()->label('Write the summary')->color('gray')->modalHeading('Summary')->visible($draft)->url(null),
            ActionGroup::make([
                Action::make('pdf')->label('Download PDF')->icon('heroicon-m-arrow-down-tray')->url(fn (MonthlyReport $record) => route('reports.pdf', $record)),
                Action::make('refresh')->label('Recalculate')->icon('heroicon-m-arrow-path')->visible($draft)
                    ->action(function (MonthlyReport $record): void {
                        app(MonthlyReports::class)->draft($record->telco, CarbonImmutable::parse($record->month->toDateString()));
                        $record->refresh();
                        Notification::make()->success()->title('Recalculated')->send();
                    }),
            ]),
        ];
    }
}
