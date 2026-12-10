<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Models\PaymentSubmission;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** Proof of payment the company sent from the portal. Accepting it records the payment. */
class PaymentSubmissionsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentSubmissions';

    protected static ?string $title = 'Proof sent';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-document-check';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('viewAny', Transaction::class) ?? false;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        $pending = $ownerRecord->paymentSubmissions()->where('status', PaymentSubmission::PENDING)->count();

        return $pending ? (string) $pending : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return 'warning';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('proof')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['retainer.payee', 'project', 'submittedBy', 'reviewedBy'])->orderByRaw('status = ? desc', [PaymentSubmission::PENDING]))
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('No proof sent yet')->emptyStateDescription('Their managers can send proof of payment from the portal under Billing.')
            ->columns([
                TextColumn::make('paid_on')->label('Paid')->date('M j, Y')->description(fn (PaymentSubmission $record) => 'Sent by '.($record->submittedBy?->name ?? 'someone')),
                TextColumn::make('amount')->alignEnd()->formatStateUsing(fn (int $state) => Ledger::pesos($state)),
                TextColumn::make('for')->label('For')->state(fn (PaymentSubmission $record) => $record->forWhat())->wrap()
                    ->description(fn (PaymentSubmission $record) => collect([$record->method->getLabel(), $record->reference ? "Ref. {$record->reference}" : null, $record->note])->filter()->implode(' · ')),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => ucfirst($state))
                    ->color(fn (string $state) => match ($state) {
                        PaymentSubmission::ACCEPTED => 'success', PaymentSubmission::REJECTED => 'danger', default => 'warning'
                    })
                    ->description(fn (PaymentSubmission $record) => $record->reviewed_at ? ($record->reviewedBy?->name ?? 'Someone').($record->reject_reason ? ": {$record->reject_reason}" : '') : null),
            ])
            ->recordActions([
                Action::make('proof')->icon('heroicon-m-paper-clip')->color('gray')
                    ->url(fn (PaymentSubmission $record) => route('payments.sent-proof', $record), shouldOpenInNewTab: true),
                Action::make('accept')->icon('heroicon-m-check')->color('success')
                    ->visible(fn (PaymentSubmission $record) => $record->status === PaymentSubmission::PENDING)
                    ->modalHeading('Accept this payment?')->modalSubmitActionLabel('Record the payment')
                    ->modalDescription(fn (PaymentSubmission $record) => 'Check the proof first. This records the payment '.($record->retainer_id || $record->project_id ? "for {$record->forWhat()}." : 'against the oldest unpaid bills.'))
                    ->fillForm(fn (PaymentSubmission $record) => ['amount' => $record->amount / 100])
                    ->schema([
                        TextInput::make('amount')->label('Amount received')->prefix('₱')->numeric()->required()->minValue(0.01)->maxValue(99999999.99)->rule('decimal:0,2')
                            ->helperText('Change it if what arrived differs from what they said.'),
                    ])
                    ->action(function (array $data, Action $action, PaymentSubmission $record): void {
                        try {
                            app(Ledger::class)->accept($record, auth()->user(), $data['amount']);
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                            $action->halt();
                        }

                        Notification::make()->success()->title('Payment recorded')->send();
                    }),
                Action::make('reject')->icon('heroicon-m-x-mark')->color('danger')
                    ->visible(fn (PaymentSubmission $record) => $record->status === PaymentSubmission::PENDING)
                    ->modalHeading('Reject this proof?')->modalSubmitActionLabel('Reject')
                    ->schema([TextInput::make('reason')->label('Why? They will see this.')->required()->maxLength(200)->placeholder('No payment with this reference arrived')])
                    ->action(function (array $data, Action $action, PaymentSubmission $record): void {
                        try {
                            app(Ledger::class)->reject($record, $data['reason'], auth()->user());
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                            $action->halt();
                        }

                        Notification::make()->success()->title('Proof rejected')->send();
                    }),
            ]);
    }
}
