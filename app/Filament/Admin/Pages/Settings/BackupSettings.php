<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Services\Audit\Audit;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\Backups;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;

class BackupSettings extends SettingsPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Backups';

    protected static ?string $slug = 'backups';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box-arrow-down';

    protected static ?int $navigationSort = 9;

    protected function fields(): array
    {
        return [
            Section::make('Automatic backups')->icon('heroicon-o-clock')->collapsible()->collapsed()
                ->description('Every day, everything is saved on the server: the database, uploaded files, and the key for saved passwords and tokens.')
                ->columns(2)->schema([
                    TextInput::make('support.backup.at')->label('Every day at')->type('time')->required()->rule('date_format:H:i'),
                    TextInput::make('support.backup.keep_days')->label('Keep them for')->integer()->minValue(1)->maxValue(365)->required()->suffix('days')->helperText('The newest three are always kept.'),
                    $this->secret('support.backup.password', 'Backup password')->minLength(12)->columnSpanFull()
                        ->helperText('Keep a copy in your password vault: without it, nobody can open the backups. Only locked backups carry the key for saved secrets, so a new server can read them. Older backups keep the password they were made with.'),
                ]),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.backup-status')->viewData(fn () => ['status' => app(BackupRequests::class)->status(), 'busy' => app(BackupRequests::class)->isBusy()]),
            Section::make('Saved backups')->icon('heroicon-o-archive-box')
                ->description(new HtmlString('Each one can bring this app back exactly as it was. Download them now and then, and keep them somewhere other than this server.<br>'
                    .'On a new server, install the app, copy the file into its <code>backups</code> folder, and run <code>sudo ./deploy.sh restore</code> with the file name.'))
                ->schema([EmbeddedTable::make()]),
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')->footer([
                Actions::make([Action::make('save')->label('Save')->submit('save')]),
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        $backups = app(Backups::class);
        $busy = fn () => app(BackupRequests::class)->isBusy();

        return $table
            ->records(fn () => collect($backups->all())->keyBy('name')->all())
            ->paginated(false)
            ->emptyStateHeading('No backups yet')->emptyStateDescription('Make one now, or wait for tonight\'s.')
            ->headerActions([
                Action::make('backUpNow')->label('Back up now')->icon('heroicon-m-arrow-down-tray')->disabled($busy)
                    ->requiresConfirmation()->modalHeading('Make a backup now?')->modalIcon('heroicon-o-archive-box-arrow-down')
                    ->modalDescription('It starts within a minute and runs in the background. This page shows when it\'s done.')->modalSubmitActionLabel('Back up')
                    ->action(function (): void {
                        app(BackupRequests::class)->backUp(auth()->user());
                        Notification::make()->success()->title('Backing up within a minute')->send();
                    }),
            ])
            ->columns([
                TextColumn::make('made_at')->label('Made')->dateTime('M j, Y g:i A', config('app.display_timezone'))->weight('medium')
                    ->description(fn (array $record) => $record['made_at']->diffForHumans()),
                TextColumn::make('label')->label('Kind')->badge()->color(fn (array $record) => $record['label'] ? 'warning' : 'gray')
                    ->state(fn (array $record) => $record['label'] ? ucfirst($record['label']) : 'Backup'),
                TextColumn::make('size')->formatStateUsing(fn (int $state) => Number::fileSize($state, 1)),
                IconColumn::make('locked')->label('Locked')->boolean()->trueIcon('heroicon-o-lock-closed')->falseIcon('heroicon-o-lock-open')
                    ->trueColor('success')->falseColor('warning')->tooltip(fn (array $record) => $record['locked'] ? 'Needs the backup password to open' : 'Anyone with the file can read it'),
                TextColumn::make('name')->label('File')->fontFamily('mono')->size('xs')->color('gray')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('download')->label('Download')->icon('heroicon-m-arrow-down-tray')->color('gray')->iconButton()->tooltip('Download')
                    ->url(fn (array $record) => route('backups.download', $record['name'])),
                ActionGroup::make([
                    $this->restoreAction($busy),
                    Action::make('delete')->label('Delete')->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()
                        ->modalHeading('Delete this backup?')->modalDescription(fn (array $record) => "{$record['name']} is removed from the server for good.")
                        ->modalSubmitActionLabel('Delete')
                        ->action(function (array $record) use ($backups): void {
                            $backups->delete($record['name']);
                            app(Audit::class)->record('deleted a backup', label: $record['name']);
                            Notification::make()->success()->title('Deleted')->send();
                        }),
                ]),
            ]);
    }

    private function restoreAction(\Closure $busy): Action
    {
        $backups = app(Backups::class);

        return Action::make('restore')->label('Restore')->icon('heroicon-m-arrow-uturn-left')->color('danger')->disabled($busy)
            ->modalHeading(fn (array $record) => 'Restore the backup from '.$record['made_at']->timezone(config('app.display_timezone'))->format('M j, Y g:i A').'?')
            ->modalIcon('heroicon-o-exclamation-triangle')->modalIconColor('danger')
            ->modalDescription('Every ticket, company, person, setting and uploaded file goes back to how it was then. Anything added since is lost, so a backup of how things are now is made first. Everyone is signed out. It starts within a minute.')
            ->modalSubmitActionLabel('Restore')
            ->schema(fn (array $record) => array_values(array_filter([
                $backups->opens($record['name']) ? null : TextInput::make('password')->label('This backup\'s password')->password()->revealable()->required()
                    ->helperText('The backup password in Settings does not open it, so it was made with another.'),
                TextInput::make('confirm')->label('Type RESTORE to go ahead')->required()->in(['RESTORE'])->validationMessages(['in' => 'Type RESTORE in capitals.'])->autocomplete('off'),
            ])))
            ->action(function (array $record, array $data, Action $action) use ($backups): void {
                if (! $backups->opens($record['name'], $data['password'] ?? null)) {
                    Notification::make()->danger()->title('That password does not open the backup')->send();
                    $action->halt();
                }

                try {
                    app(BackupRequests::class)->restore($record['name'], $data['password'] ?? null, auth()->user());
                } catch (BackupException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                Notification::make()->warning()->title('Restoring within a minute')->body('Everyone is signed out when it\'s done.')->persistent()->send();
            });
    }

    /** Whether the page should keep checking on a backup or restore. */
    public function isBackupBusy(): bool
    {
        return app(BackupRequests::class)->isBusy() || Cache::has('backup.request');
    }
}
