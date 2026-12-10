<?php

namespace App\Filament\Admin\Resources;

use App\Enums\OutageStatus;
use App\Filament\Admin\Resources\OutageResource\Pages;
use App\Filament\Support\Improve;
use App\Models\Outage;
use App\Models\Ticket;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class OutageResource extends Resource
{
    protected static ?string $model = Outage::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-megaphone';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getNavigationBadge(): ?string
    {
        return (string) (Outage::where('status', '!=', OutageStatus::Resolved)->count() ?: '') ?: null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->schema([
                TextInput::make('title')->hintActions(Improve::actions())->label('What is happening? Only we see this.')->placeholder('Upstream down in the north')->required()->maxLength(255)
                    ->aiGuide('A short title for an outage, for our own team: what is down and where.'),
                self::ticketSelect()->label('Which tickets are part of it?')->required(),
                self::updateField()->label('First update, sent to all of them'),
            ]),
        ]);
    }

    public static function ticketSelect(): Select
    {
        return Select::make('ticket_ids')->multiple()->searchable()
            ->options(fn () => Ticket::active()->whereNull('merged_into_id')->whereNull('outage_id')->with('telco')->latest('id')->limit(200)->get()
                ->mapWithKeys(fn (Ticket $t) => [$t->id => "{$t->number} · {$t->telco->name} · {$t->subject}"]));
    }

    public static function updateField(): Textarea
    {
        return Textarea::make('body')->required()->rows(4)->maxLength(5000)
            ->helperText('Every affected company reads the same words, so do not name any of them.')
            ->aiGuide('An update on an outage, sent to every affected company. Say what is affected, what we are doing about it, and when the next update or fix is expected, if the text says. Two to four sentences, calm and plain. Never name a company.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(['default' => 2, 'md' => 4])->schema([
                TextEntry::make('status')->badge(),
                TextEntry::make('created_at')->label('Started')->dateTime('M j, g:i A'),
                TextEntry::make('resolved_at')->label('Resolved')->dateTime('M j, g:i A')->placeholder('Not yet'),
                TextEntry::make('createdBy.name')->label('Opened by')->placeholder('System'),
                TextEntry::make('root_cause')->label('Cause')->columnSpanFull()->visible(fn ($state) => filled($state)),
            ]),
            Section::make('Updates')->schema([View::make('filament.outage-updates')]),
            Section::make('Tickets')->schema([View::make('filament.outage-tickets')]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')
            ->emptyStateHeading('No outages')->emptyStateDescription('Use this when one problem is behind several tickets.')
            ->columns([
                TextColumn::make('title')->searchable()->wrap()->weight('medium'),
                TextColumn::make('status')->badge(),
                TextColumn::make('tickets_count')->label('Tickets')->counts('tickets'),
                TextColumn::make('created_at')->label('Started')->since()->dateTimeTooltip()->visibleFrom('md'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListOutages::route('/'), 'create' => Pages\CreateOutage::route('/create'), 'view' => Pages\ViewOutage::route('/{record}')];
    }
}
