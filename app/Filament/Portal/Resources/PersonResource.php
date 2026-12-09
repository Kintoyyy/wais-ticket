<?php

namespace App\Filament\Portal\Resources;

use App\Enums\Role;
use App\Filament\Portal\Resources\PersonResource\Pages;
use App\Filament\Support\DeletePerson;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Where a company's manager adds and removes their own staff. */
class PersonResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = 'staff member';

    protected static ?string $pluralModelLabel = 'our staff';

    protected static ?string $slug = 'staff';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 3;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('telco_id', auth()->user()->telco_id ?? 0);
    }

    public static function form(Schema $schema): Schema
    {
        $self = fn (?User $record) => $record?->is(auth()->user()) ?? false;

        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true)
                ->helperText('We email their invite here, so check that it is right.'),
            TextInput::make('phone')->tel()->maxLength(40),
            Select::make('role')->label('What can they do?')->required()->default(Role::TelcoUser->value)->disabled($self)->dehydrated()
                ->options([Role::TelcoUser->value => 'Report and follow tickets', Role::TelcoManager->value => 'Also add and remove staff']),
            Toggle::make('is_active')->label('Can sign in')->default(true)->disabled($self)->dehydrated(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            ImageColumn::make('avatar_path')->label('')->disk('public')->visibility('public')->circular()->imageSize(32)
                ->defaultImageUrl(fn (User $record) => filament()->getUserAvatarUrl($record)),
            TextColumn::make('name')->searchable()->description(fn (User $record) => $record->email),
            TextColumn::make('role')->badge(),
            TextColumn::make('email_status')->label('Email')->badge()
                ->state(fn (User $record) => $record->email_verified_at ? 'Verified' : ($record->needsVerifiedEmail() ? 'Waiting to verify' : 'Not verified'))
                ->color(fn (string $state) => ['Verified' => 'success', 'Waiting to verify' => 'warning'][$state] ?? 'gray')->visibleFrom('md'),
            TextColumn::make('last_seen_at')->label('Last active')->placeholder('Never')->visibleFrom('md')
                ->formatStateUsing(fn (User $record) => $record->isOnline() ? 'Online' : $record->last_seen_at->diffForHumans())
                ->badge(fn (User $record) => $record->isOnline())->color(fn (User $record) => $record->isOnline() ? 'success' : null),
            IconColumn::make('is_active')->label('Can sign in')->boolean(),
        ])->recordActions([DeletePerson::action()->iconButton()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListPeople::route('/'), 'create' => Pages\CreatePerson::route('/create'), 'edit' => Pages\EditPerson::route('/{record}/edit')];
    }
}
