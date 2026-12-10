<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Enums\Severity;
use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Resources\IssueTypeResource\Pages;
use App\Filament\Support\Improve;
use App\Models\IssueType;
use App\Models\User;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class IssueTypeResource extends Resource
{
    protected static ?string $model = IssueType::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?string $cluster = SettingsCluster::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Tickets';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Issue')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('slug')->required()->alphaDash()->unique(ignoreRecord: true)->disabledOn('edit')->helperText('A short fixed name. It cannot be changed later.'),
                TextInput::make('description')->hintActions(Improve::actions())->maxLength(255)->helperText('Shown to company staff when they choose an issue.')->columnSpanFull()
                    ->aiGuide('One sentence that helps company staff tell whether this is the right issue to choose.'),
                Select::make('default_severity')->options(Severity::class)->required()->default('s3'),
                TextInput::make('sort')->integer()->default(0),
                Toggle::make('is_active')->label('Show this issue')->default(true),
                Toggle::make('in_scope')->label('We handle this')->default(true)->live(),
                Textarea::make('out_of_scope_message')->label('What to tell them instead')->visible(fn (Get $get) => ! $get('in_scope'))->columnSpanFull()
                    ->aiGuide('Shown to company staff who choose an issue we do not handle. Politely say we do not handle it and who they should contact instead, if the text says. Two or three sentences.'),
            ]),
            Section::make('Who gets it')->columns(2)->schema([
                Select::make('team_id')->relationship('team', 'name')->preload()->helperText('Goes to the least busy available member.'),
                Select::make('default_assignee_id')->label('Always this person')->searchable()->helperText('Optional. The team takes over when they are unavailable.')
                    ->options(fn () => User::whereNull('telco_id')->whereIn('role', Role::staff())->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
            ]),
            Section::make('Questions to ask')->schema([
                Repeater::make('questions')->hiddenLabel()->columns(2)->defaultItems(0)->reorderable()->addActionLabel('Add a question')->schema([
                    TextInput::make('label')->hintActions(Improve::actions())->label('Question')->required()->maxLength(255),
                    TextInput::make('key')->label('Short name')->required()->regex('/^[a-z][a-z0-9_]*$/')->distinct()->helperText('Lowercase, no spaces'),
                    Select::make('type')->options(['text' => 'Short answer', 'long' => 'Long answer', 'number' => 'Number', 'select' => 'Pick from a list'])->default('text')->required()->live(),
                    Toggle::make('required')->inline(false),
                    Toggle::make('device')->label('Skip if they picked a device'),
                    TagsInput::make('options')->label('Choices')->visible(fn (Get $get) => $get('type') === 'select')->required()->columnSpanFull(),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('sort')->reorderable('sort')->columns([
            TextColumn::make('name')->description(fn (IssueType $record) => $record->description)->wrap(),
            TextColumn::make('team.name')->placeholder('None'),
            TextColumn::make('defaultAssignee.name')->label('Always goes to')->placeholder('Least busy'),
            TextColumn::make('default_severity')->badge(),
            IconColumn::make('in_scope')->label('We handle it')->boolean(),
            IconColumn::make('is_active')->label('Shown')->boolean(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListIssueTypes::route('/'), 'create' => Pages\CreateIssueType::route('/create'), 'edit' => Pages\EditIssueType::route('/{record}/edit')];
    }
}
