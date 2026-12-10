<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\MonthlyReportResource\Pages;
use App\Models\MonthlyReport;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class MonthlyReportResource extends Resource
{
    protected static ?string $model = MonthlyReport::class;

    protected static ?string $modelLabel = 'report';

    protected static ?string $slug = 'reports';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Companies';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Textarea::make('summary')->label('Summary for the company')->placeholder('What went well, what kept breaking, and what you suggest')->rows(6)->maxLength(5000)
                ->aiGuide('A summary of the month for the company\'s managers, printed on their monthly report. Short paragraphs: what went well, what kept breaking, then what we suggest. Plain words, no blame, no jargon they would not know.'),
            Toggle::make('show_time')->label('Show how much time we spent'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([Section::make()->schema([View::make('filament.report')])]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('month', 'desc')
            ->emptyStateHeading('No reports yet')->emptyStateDescription('They are drafted on the 1st of each month.')
            ->columns([
                TextColumn::make('telco.name')->label('Company')->searchable()->weight('medium'),
                TextColumn::make('month')->date('F Y', timezone: 'UTC')->sortable(),
                TextColumn::make('shared_at')->label('Shared')->badge()->state(fn (MonthlyReport $record) => $record->shared_at ? 'Shared' : 'Draft')->color(fn (string $state) => $state === 'Shared' ? 'success' : 'warning'),
            ])
            ->filters([SelectFilter::make('telco_id')->label('Company')->relationship('telco', 'name')])
            ->recordUrl(fn (MonthlyReport $record) => self::getUrl('view', ['record' => $record]));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListMonthlyReports::route('/'), 'view' => Pages\ViewMonthlyReport::route('/{record}')];
    }
}
