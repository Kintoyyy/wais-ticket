<?php

namespace App\Filament\Admin\Resources;

use App\Models\AuditLog;
use App\Models\Telco;
use App\Models\User;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Schemas\Components\View;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Who did what, and when. Admins read it; nobody can change it. */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static ?string $modelLabel = 'audit entry';

    protected static ?string $pluralModelLabel = 'audit log';

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $slug = 'audit-log';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static string|\UnitEnum|null $navigationGroup = 'Manage';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'telco']))
            ->emptyStateHeading('Nothing recorded yet')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('M j, Y, g:i:s A')->sortable()->description(fn (AuditLog $record) => $record->created_at->diffForHumans()),
                TextColumn::make('user_name')->label('Who')->placeholder('The system')->searchable()
                    ->description(fn (AuditLog $record) => $record->ip),
                TextColumn::make('action')->badge()->color(fn (string $state) => match (true) {
                    str_contains($state, 'delete') || $state === 'sign-in failed' => 'danger',
                    $state === 'created' => 'success',
                    str_contains($state, 'sign') => 'gray',
                    default => 'warning',
                }),
                TextColumn::make('subject_label')->label('What')->wrap()->searchable(['subject_label', 'subject_type', 'note'])
                    ->state(fn (AuditLog $record) => $record->subject_label ?? ($record->subject_type ? "{$record->subject_type} #{$record->subject_id}" : null))
                    ->description(fn (AuditLog $record) => collect([$record->kind(), self::summary($record)])->filter()->implode(' · ')),
                TextColumn::make('telco.name')->label('Company')->placeholder('')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('action')->options(fn () => AuditLog::query()->distinct()->orderBy('action')->pluck('action', 'action')->all()),
                SelectFilter::make('subject_type')->label('Kind of record')->options(fn () => AuditLog::query()->whereNotNull('subject_type')->distinct()->orderBy('subject_type')->pluck('subject_type', 'subject_type')->map(fn ($type) => (new AuditLog(['subject_type' => $type]))->kind())->sort()->all()),
                SelectFilter::make('user_id')->label('Who')->searchable()->options(fn () => User::withTrashed()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('telco_id')->label('Company')->searchable()->options(fn () => Telco::orderBy('name')->pluck('name', 'id')->all()),
                Filter::make('when')->schema([DatePicker::make('from'), DatePicker::make('until')])->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '>=', Carbon::parse($date, config('app.display_timezone'))->startOfDay()->utc()))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->where('created_at', '<=', Carbon::parse($date, config('app.display_timezone'))->endOfDay()->utc()))),
            ])
            ->recordActions([
                Action::make('details')->icon('heroicon-m-magnifying-glass')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth('3xl')
                    ->modalHeading(fn (AuditLog $record) => Str::ucfirst($record->action).': '.($record->subject_label ?? $record->subject_type ?? 'nothing in particular'))
                    ->schema(fn (AuditLog $record) => [View::make('filament.audit-entry')->viewData(['entry' => $record])]),
            ])
            ->recordAction('details');
    }

    /** Which fields changed, in a few words. */
    private static function summary(AuditLog $entry): ?string
    {
        if ($entry->note) {
            return Str::limit($entry->note, 80);
        }

        if ($entry->action !== 'updated' || ! $entry->changes) {
            return null;
        }

        $fields = array_map(fn ($key) => str_replace('_', ' ', $key), array_keys($entry->changes));

        return 'Changed '.Str::limit(implode(', ', $fields), 80);
    }

    public static function getPages(): array
    {
        return ['index' => AuditLogResource\Pages\ListAuditLogs::route('/')];
    }
}
