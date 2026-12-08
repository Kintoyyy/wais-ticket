<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Filament\Admin\Resources\OnCallShiftResource\Pages;
use App\Models\OnCallShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OnCallShiftResource extends Resource
{
    protected static ?string $model = OnCallShift::class;

    protected static ?string $modelLabel = 'on-call shift';

    protected static ?string $slug = 'on-call';

    protected static ?string $navigationLabel = 'On-call';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-phone-arrow-up-right';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('user_id')->label('Who')->required()->searchable()->columnSpanFull()
                ->options(fn () => User::whereNull('telco_id')->whereIn('role', Role::staff())->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
            DateTimePicker::make('starts_at')->label('From')->required()->seconds(false),
            DateTimePicker::make('ends_at')->label('Until')->required()->seconds(false)->after('starts_at'),
            TextInput::make('weeks')->label('Repeat every week, how many times?')->integer()->minValue(1)->maxValue(26)->default(1)->required()
                ->visibleOn('create')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('starts_at')
            ->modifyQueryUsing(fn (Builder $query) => $query->where('ends_at', '>=', now()->subDay()))
            ->emptyStateHeading('Nobody is on call')
            ->columns([
                TextColumn::make('user.name')->label('Who')
                    ->description(fn (OnCallShift $record) => now()->between($record->starts_at, $record->ends_at) ? 'On call now' : null),
                TextColumn::make('starts_at')->label('From')->dateTime('D, M j, g:i A'),
                TextColumn::make('ends_at')->label('Until')->dateTime('D, M j, g:i A'),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function createShifts(array $data): OnCallShift
    {
        $weeks = (int) ($data['weeks'] ?? 1);
        unset($data['weeks']);
        $zone = config('app.display_timezone');

        foreach (range(0, $weeks - 1) as $week) {
            $at = fn (string $key) => CarbonImmutable::parse($data[$key])->setTimezone($zone)->addWeeks($week)->utc();
            $shift = OnCallShift::create(['user_id' => $data['user_id'], 'starts_at' => $at('starts_at'), 'ends_at' => $at('ends_at')]);
            $first ??= $shift;
        }

        return $first;
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageOnCallShifts::route('/')];
    }
}
