<?php

namespace App\Filament\Admin\Resources;

use App\Enums\EmailStatus;
use App\Filament\Admin\Resources\InboundEmailResource\Pages;
use App\Filament\Support\SortEmail;
use App\Models\InboundEmail;
use App\Services\Mail\InboundMail;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 5;

    /** Everything in the Resend inbox is sorted there. */
    public static function shouldRegisterNavigation(): bool
    {
        return filled(config('imap.mailboxes.default.host')) || InboundEmail::where('status', EmailStatus::Triage)->whereNull('thread_id')->exists();
    }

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
                    SortEmail::openTicket(fn (InboundEmail $record) => $record)->visible($waiting),
                    SortEmail::addToTicket(fn (InboundEmail $record) => $record)->visible($waiting),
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
