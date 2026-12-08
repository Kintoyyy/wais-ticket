<?php

namespace App\Filament\Admin\Resources;

use App\Enums\EmailStatus;
use App\Filament\Admin\Resources\InboundEmailResource\Pages;
use App\Models\InboundEmail;
use App\Models\IssueType;
use App\Models\Telco;
use App\Models\Ticket;
use App\Services\Mail\InboundMail;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class InboundEmailResource extends Resource
{
    protected static ?string $model = InboundEmail::class;

    protected static ?string $modelLabel = 'email';

    protected static ?string $slug = 'email';

    protected static ?string $navigationLabel = 'Email to sort';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 4;

    public static function getNavigationBadge(): ?string
    {
        return (string) (InboundEmail::where('status', EmailStatus::Triage)->count() ?: '') ?: null;
    }

    public static function table(Table $table): Table
    {
        $waiting = fn (InboundEmail $record) => $record->status === EmailStatus::Triage;

        return $table->defaultSort('id', 'desc')->poll('60s')
            ->emptyStateHeading('No email to sort')->emptyStateDescription('Emails we could not match to a company wait here.')
            ->columns([
                TextColumn::make('subject')->searchable()->wrap()->weight('medium')
                    ->description(fn (InboundEmail $record) => trim("{$record->from_name} <{$record->from_email}>")),
                TextColumn::make('reason')->label('Why it is here')->placeholder('Matched')->wrap()->visibleFrom('md'),
                TextColumn::make('status')->badge()->visibleFrom('md'),
                TextColumn::make('created_at')->label('Arrived')->since()->dateTimeTooltip()->visibleFrom('md'),
            ])
            ->filters([SelectFilter::make('status')->options(EmailStatus::class)->default(EmailStatus::Triage->value)])
            ->recordAction('read')
            ->recordActions([
                Action::make('read')->icon('heroicon-m-eye')->modalHeading(fn (InboundEmail $record) => $record->subject)
                    ->modalContent(fn (InboundEmail $record) => view('filament.email', ['email' => $record]))
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close'),
                ActionGroup::make([
                    Action::make('ticket')->label('Open a ticket')->icon('heroicon-m-ticket')->visible($waiting)
                        ->schema([
                            Select::make('telco_id')->label('Company')->required()->searchable()->options(fn () => Telco::where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                            Select::make('issue_type_id')->label('Issue')->options(fn () => IssueType::where('is_active', true)->where('in_scope', true)->orderBy('sort')->pluck('name', 'id')),
                        ])
                        ->action(function (InboundEmail $record, array $data, $livewire): void {
                            $ticket = app(InboundMail::class)->openTicket($record, $data, auth()->user());
                            $livewire->redirect(TicketResource::getUrl('view', ['record' => $ticket]));
                        }),
                    Action::make('existing')->label('Add to a ticket')->icon('heroicon-m-link')->visible($waiting)
                        ->modalDescription('It is added as an internal note, because we cannot be sure who sent it.')
                        ->schema([
                            Select::make('ticket_id')->label('Ticket')->required()->searchable()
                                ->getSearchResultsUsing(fn (string $search) => Ticket::active()->where(fn ($q) => $q->where('number', 'like', "%{$search}%")->orWhere('subject', 'like', "%{$search}%"))->with('telco')->limit(20)->get()->mapWithKeys(fn (Ticket $t) => [$t->id => "{$t->number} · {$t->telco->name} · {$t->subject}"])->all())
                                ->getOptionLabelUsing(fn ($value) => Ticket::find($value)?->number),
                        ])
                        ->action(function (InboundEmail $record, array $data, $livewire): void {
                            $ticket = Ticket::findOrFail($data['ticket_id']);
                            app(InboundMail::class)->addToTicket($record, $ticket, auth()->user());
                            $livewire->redirect(TicketResource::getUrl('view', ['record' => $ticket]));
                        }),
                    Action::make('ignore')->icon('heroicon-m-x-mark')->color('gray')->visible($waiting)
                        ->action(function (InboundEmail $record): void {
                            app(InboundMail::class)->ignore($record);
                            Notification::make()->success()->title('Ignored')->send();
                        }),
                ]),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListInboundEmails::route('/')];
    }
}
