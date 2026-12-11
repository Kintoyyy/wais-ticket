<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Resources\TeamResource\Pages;
use App\Models\Team;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TeamResource extends Resource
{
    protected static ?string $model = Team::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $cluster = SettingsCluster::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Tickets';

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('telegram_chat_id')->label('Telegram group chat ID')->maxLength(64)->regex('/^-?\d+$/')
                ->placeholder('-1001234567890')
                ->validationMessages(['regex' => 'Enter a numeric chat ID, like -1001234567890.'])
                ->helperText('Optional. Urgent tickets and acknowledgements for this team are posted here instead of the default group.'),
            CheckboxList::make('users')->label('Members')->columns(2)
                ->relationship('users', 'name', fn (Builder $query) => $query->whereNull('telco_id')->whereIn('role', Role::staff())),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name'),
            TextColumn::make('users.name')->label('Members')->badge()->color('gray'),
            TextColumn::make('telegram_chat_id')->label('Telegram group')->placeholder('Default')->badge()->color('info'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListTeams::route('/'), 'create' => Pages\CreateTeam::route('/create'), 'edit' => Pages\EditTeam::route('/{record}/edit')];
    }
}
