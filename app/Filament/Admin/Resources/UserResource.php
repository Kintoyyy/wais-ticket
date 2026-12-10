<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Filament\Admin\Resources\UserResource\Pages;
use App\Filament\Auth\StaffProfile;
use App\Filament\Support\DeletePerson;
use App\Models\Telco;
use App\Models\User;
use App\Services\Support\ViewAs;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = 'person';

    protected static ?string $pluralModelLabel = 'people';

    protected static ?string $slug = 'people';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|\UnitEnum|null $navigationGroup = 'Manage';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        $isStaff = fn (Get $get) => self::role($get('role'))?->isStaff() ?? false;

        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true)
                ->helperText('We email their invite here, so check that it is right.'),
            Select::make('role')->options(collect(Role::cases())->mapWithKeys(fn (Role $r) => [$r->value => $r->getLabel()])->all())->required()->live()
                ->disabled(fn (?User $record) => $record?->is(auth()->user()) ?? false)->dehydrated(),
            Select::make('telco_id')->label('Company')->searchable()->required(fn (Get $get) => ! $isStaff($get))
                ->visible(fn (Get $get) => $get('role') && ! $isStaff($get))
                ->options(fn (?User $record) => Telco::where('is_active', true)->orWhere('id', $record?->telco_id)->orderBy('name')->pluck('name', 'id')),
            TextInput::make('phone')->tel()->maxLength(40),
            StaffProfile::jobTitleField()->visible($isStaff)->helperText('Signs their emails to companies.'),
            TextInput::make('telegram_chat_id')->label('Telegram chat ID')->maxLength(40)->visible($isStaff)->helperText('Where their ticket alerts go.'),
            Toggle::make('is_active')->label('Can sign in')->default(true)->disabled(fn (?User $record) => $record?->is(auth()->user()) ?? false)->dehydrated(),
            Toggle::make('is_available')->label('Available for new tickets')->default(true)->visible($isStaff),
            CheckboxList::make('teams')->relationship('teams', 'name')->visible($isStaff)->columnSpanFull(),
        ]);
    }

    private static function role(mixed $value): ?Role
    {
        return $value instanceof Role ? $value : Role::tryFrom((string) $value);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            ImageColumn::make('avatar_path')->label('')->disk('public')->visibility('public')->circular()->imageSize(32)
                ->defaultImageUrl(fn (User $record) => filament()->getUserAvatarUrl($record)),
            TextColumn::make('name')->searchable()->description(fn (User $record) => $record->email),
            TextColumn::make('role')->badge(),
            TextColumn::make('telco.name')->label('Company')->placeholder('Our team'),
            TextColumn::make('email_status')->label('Email')->badge()
                ->state(fn (User $record) => $record->email_verified_at ? 'Verified' : ($record->needsVerifiedEmail() ? 'Waiting to verify' : 'Not verified'))
                ->color(fn (string $state) => ['Verified' => 'success', 'Waiting to verify' => 'warning'][$state] ?? 'gray')->visibleFrom('md'),
            TextColumn::make('last_seen_at')->label('Last active')->placeholder('Never')->visibleFrom('md')
                ->formatStateUsing(fn (User $record) => $record->isOnline() ? 'Online' : $record->last_seen_at->diffForHumans())
                ->badge(fn (User $record) => $record->isOnline())->color(fn (User $record) => $record->isOnline() ? 'success' : null),
            IconColumn::make('is_active')->label('Can sign in')->boolean(),
            IconColumn::make('is_available')->label('Available')->boolean(),
        ])->filters([SelectFilter::make('telco_id')->label('Company')->relationship('telco', 'name')])
            ->recordActions([
                Action::make('viewAs')->label('View as')->icon('heroicon-m-eye')->color('gray')
                    ->visible(fn (User $record) => app(ViewAs::class)->canView(auth()->user(), $record))
                    ->requiresConfirmation()->modalIcon('heroicon-o-eye')->modalHeading(fn (User $record) => "See the app as {$record->name}?")
                    ->modalDescription('You see exactly what they see. Anything you do is done as them, and logged under your name. Use "Back to my account" at the top to return.')
                    ->modalSubmitActionLabel('View as them')
                    ->action(fn (User $record, $livewire) => $livewire->redirect(app(ViewAs::class)->start(auth()->user(), $record))),
                DeletePerson::action()->iconButton(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListUsers::route('/'), 'create' => Pages\CreateUser::route('/create'), 'edit' => Pages\EditUser::route('/{record}/edit')];
    }
}
