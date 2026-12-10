<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Resources\CannedReplyResource\Pages;
use App\Filament\Support\Improve;
use App\Models\CannedReply;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CannedReplyResource extends Resource
{
    protected static ?string $model = CannedReply::class;

    protected static ?string $modelLabel = 'saved reply';

    protected static ?string $pluralModelLabel = 'saved replies';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $cluster = SettingsCluster::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Tickets';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('title')->hintActions(Improve::actions())->required()->maxLength(255)
                ->aiGuide('A short name our team picks this saved reply by: what the reply is for.'),
            Textarea::make('body')->required()->rows(8)->maxLength(10000)
                ->aiGuide('A saved reply our team sends to many companies in ticket chats. Friendly and short. Leave out details that only fit one ticket, such as names and dates.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('title')->searchable(), TextColumn::make('body')->limit(100)]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCannedReplies::route('/'), 'create' => Pages\CreateCannedReply::route('/create'), 'edit' => Pages\EditCannedReply::route('/{record}/edit')];
    }
}
