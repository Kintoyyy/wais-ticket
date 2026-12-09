<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Severity;
use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Resources\SlaTargetResource\Pages;
use App\Models\SlaTarget;
use App\Models\Telco;
use App\Models\Ticket;
use App\Services\Reports\MonthlyReports;
use App\Services\Support\SlaClock;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

class SlaTargetResource extends Resource
{
    protected static ?string $model = SlaTarget::class;

    protected static ?string $modelLabel = 'response target';

    protected static ?string $slug = 'response-targets';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $cluster = SettingsCluster::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Tickets';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        $hours = fn (string $name, string $label) => TextInput::make($name)->label($label)->numeric()->minValue(0.05)->maxValue(2000)->required()->suffix('hours');

        return $schema->components([
            Select::make('telco_id')->label('Company')->placeholder('Every company')
                ->options(fn () => Telco::orderBy('name')->pluck('name', 'id')),
            Select::make('severity')->options(Severity::class)->required()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('telco_id', $get('telco_id') ?: null))
                ->validationMessages(['unique' => 'There is already a target for this. Edit that one instead.']),
            $hours('response_hours', 'Reply within'),
            $hours('resolve_hours', 'Fix within'),
            Toggle::make('business_hours')->label('Count working hours only')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('severity')->paginated(false)->columns([
            TextColumn::make('severity')->badge(),
            TextColumn::make('telco.name')->label('Company')->placeholder('Every company'),
            TextColumn::make('response_minutes')->label('Reply within')->formatStateUsing(fn (int $state) => MonthlyReports::duration($state)),
            TextColumn::make('resolve_minutes')->label('Fix within')->formatStateUsing(fn (int $state) => MonthlyReports::duration($state)),
            IconColumn::make('business_hours')->label('Working hours only')->boolean(),
        ])->recordActions([
            EditAction::make()
                ->mutateRecordDataUsing(fn (array $data) => [...$data, 'response_hours' => round($data['response_minutes'] / 60, 2), 'resolve_hours' => round($data['resolve_minutes'] / 60, 2)])
                ->mutateDataUsing(fn (array $data) => self::toMinutes($data))
                ->after(fn () => self::refreshOpenTickets()),
            DeleteAction::make()->after(fn () => self::refreshOpenTickets()),
        ]);
    }

    /** People think in hours; the clock needs minutes. */
    public static function toMinutes(array $data): array
    {
        $data['response_minutes'] = (int) round($data['response_hours'] * 60);
        $data['resolve_minutes'] = (int) round($data['resolve_hours'] * 60);
        unset($data['response_hours'], $data['resolve_hours']);

        return $data;
    }

    public static function refreshOpenTickets(): void
    {
        Ticket::active()->eachById(fn (Ticket $ticket) => app(SlaClock::class)->refresh($ticket));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageSlaTargets::route('/')];
    }
}
