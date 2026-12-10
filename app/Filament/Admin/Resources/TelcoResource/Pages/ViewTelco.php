<?php

namespace App\Filament\Admin\Resources\TelcoResource\Pages;

use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource;
use App\Jobs\SyncLibreNmsDevices;
use App\Models\Telco;
use App\Models\ToolConnection;
use App\Models\User;
use App\Services\Companies\CompanyArchive;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use App\Services\Support\ViewAs;
use App\Services\Tools\OxidizedClient;
use App\Services\Tools\ProxmoxClient;
use App\Services\Tools\ToolClient;
use App\Services\Tools\ToolException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

class ViewTelco extends ViewRecord
{
    protected static string $resource = TelcoResource::class;

    /** The summary is a tab beside Notes, Contacts and the rest, so none of them sits below a long page. */
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Overview';
    }

    public function getContentTabIcon(): string|BackedEnum|Htmlable|null
    {
        return 'heroicon-m-squares-2x2';
    }

    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }

    /**
     * Who an admin can view the portal as: the company's people who can sign in, managers first.
     *
     * @return Collection<int, User>
     */
    private function portalPeople(Telco $telco): Collection
    {
        return User::where('telco_id', $telco->id)->where('is_active', true)->orderByRaw('role = ? desc', [Role::TelcoManager->value])->orderBy('name')->get()
            ->filter(fn (User $u) => app(ViewAs::class)->canView(auth()->user(), $u))->values();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewAs')->label('View as')->icon('heroicon-m-eye')->color('gray')
                ->visible(fn (Telco $record) => auth()->user()->isAdmin() && $this->portalPeople($record)->isNotEmpty())
                ->modalHeading('See the portal as one of them')
                ->modalDescription('You see exactly what they see. Anything you do is done as them, and logged under your name. Use "Back to my account" at the top to return.')
                ->modalSubmitActionLabel('View as them')
                ->schema([Select::make('person')->label('Who')->required()
                    ->options(fn (Telco $record) => $this->portalPeople($record)->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->role->getLabel()})"])->all())
                    ->default(fn (Telco $record) => $this->portalPeople($record)->first()?->id)])
                ->action(fn (array $data, Telco $record) => $this->redirect(app(ViewAs::class)->start(auth()->user(), $this->portalPeople($record)->firstWhere('id', (int) $data['person'])))),
            Action::make('librenms')->label('LibreNMS')->icon('heroicon-m-signal')->color('gray')
                ->visible(fn () => auth()->user()->isAdmin())
                ->modalDescription('Use a token from a LibreNMS user who can view every device but change nothing.')
                ->modalSubmitActionLabel('Save and test')
                ->fillForm(fn (Telco $record) => $record->librenmsConnection?->only(
                    ['base_url', 'allow_http', 'is_enabled', 'hold_minutes', 'recovery_minutes', 'mass_outage_devices'])
                    ?? ['is_enabled' => true, 'allow_http' => false, 'hold_minutes' => 5, 'recovery_minutes' => 10, 'mass_outage_devices' => 10])
                ->schema([
                    TextInput::make('base_url')->label('LibreNMS address')->placeholder('https://nms.example.com')->required()->url()->maxLength(255),
                    TextInput::make('api_token')->label('API token')->password()->autocomplete('new-password')
                        ->required(fn (Telco $record) => ! $record->librenmsConnection)
                        ->helperText(fn (Telco $record) => $record->librenmsConnection ? 'Leave blank to keep the saved token.' : null),
                    Toggle::make('is_enabled')->label('Check this server for alerts'),
                    Toggle::make('allow_http')->label('Allow plain HTTP')->helperText('Only for servers reached over a VPN: the token is sent unencrypted.'),
                    TextInput::make('hold_minutes')->label('Minutes before a critical alert opens a ticket')->integer()->minValue(0)->maxValue(120)->required(),
                    TextInput::make('recovery_minutes')->label('Minutes back up before a ticket resolves itself')->integer()->minValue(1)->maxValue(1440)->required(),
                    TextInput::make('mass_outage_devices')->label('Devices down together that count as one outage')->integer()->minValue(2)->maxValue(1000)->required(),
                ])
                ->action(fn (array $data, Telco $record, Action $action) => $this->saveConnection($record, $data, $action)),
            $this->toolAction(ToolConnection::OXIDIZED, 'Oxidized', OxidizedClient::class, 'Shows what changed on a router, on its tickets.', 'Username, if it has one', 'Password'),
            $this->toolAction(ToolConnection::PROXMOX, 'Proxmox', ProxmoxClient::class, 'Shows VM and container health and task logs. Use a token that can only view: give the token itself the PVEAuditor role on /, since a token with Privilege Separation ticked does not get its user\'s permissions.', 'Token ID, such as wais@pve!tickets', 'Token secret'),
            EditAction::make(),
            Action::make('archive')->icon('heroicon-m-archive-box')->color('danger')->requiresConfirmation()
                ->visible(fn (Telco $record) => $record->is_active && auth()->user()->can('archive', $record))
                ->modalHeading(fn (Telco $record) => "Archive {$record->name}?")
                ->modalDescription(fn (Telco $record) => $this->archiveWarning($record))
                ->modalSubmitActionLabel('Archive')
                ->action(function (Telco $record): void {
                    app(CompanyArchive::class)->archive($record, auth()->user());
                    Notification::make()->success()->title("{$record->name} is archived")->send();
                    $this->redirect(TelcoResource::getUrl());
                }),
            Action::make('restore')->icon('heroicon-m-arrow-uturn-left')->color('success')->requiresConfirmation()
                ->visible(fn (Telco $record) => ! $record->is_active && auth()->user()->can('archive', $record))
                ->modalHeading(fn (Telco $record) => "Restore {$record->name}?")
                ->modalDescription('Its people can sign in again, and tickets, LibreNMS alerts and charges continue.')
                ->modalSubmitActionLabel('Restore')
                ->action(function (Telco $record): void {
                    app(CompanyArchive::class)->restore($record, auth()->user());
                    Notification::make()->success()->title("{$record->name} is back")->send();
                }),
        ];
    }

    public function getSubheading(): ?string
    {
        return $this->getRecord()->is_active ? null : 'Archived. Nobody from this company can sign in.';
    }

    private function archiveWarning(Telco $telco): string
    {
        $people = $telco->users()->where('is_active', true)->count();
        $tickets = $telco->tickets()->active()->count();

        return implode(' ', array_filter([
            $people ? str('account')->plural($people, prependCount: true).' will be disabled.' : null,
            $tickets ? str('open ticket')->plural($tickets, prependCount: true).' will leave the queue.' : null,
            'LibreNMS checks and new charges stop. Nothing is deleted, and you can restore it later.',
        ]));
    }

    /** @param  class-string<ToolClient>  $client */
    private function toolAction(string $kind, string $name, string $client, string $description, string $userLabel, string $secretLabel): Action
    {
        $saved = fn (Telco $record): ?ToolConnection => $record->toolConnections()->where('kind', $kind)->first();

        return Action::make($kind)->label($name)->icon('heroicon-m-link')->color('gray')
            ->visible(fn () => auth()->user()->isAdmin())
            ->modalDescription($description)
            ->modalSubmitActionLabel('Save and test')
            ->fillForm(fn (Telco $record) => $saved($record)?->only(['base_url', 'username', 'allow_insecure', 'is_enabled']) ?? ['is_enabled' => true])
            ->schema([
                TextInput::make('base_url')->label("{$name} address")->placeholder("https://{$kind}.example.com")->required()->url()->maxLength(255),
                TextInput::make('username')->label($userLabel)->maxLength(255)->autocomplete('off')->required($kind === ToolConnection::PROXMOX),
                TextInput::make('secret')->label($secretLabel)->password()->autocomplete('new-password')
                    ->required(fn (Telco $record) => $kind === ToolConnection::PROXMOX && ! $saved($record))
                    ->helperText(fn (Telco $record) => filled($saved($record)?->secret) ? 'Leave blank to keep the saved one.' : null),
                Toggle::make('is_enabled')->label('Use this connection'),
                Toggle::make('allow_insecure')->label('Allow an insecure connection')->helperText('For plain HTTP or a self-signed certificate. Only over a VPN: anyone in between could read the secret.'),
            ])
            ->action(function (array $data, Telco $record, Action $action) use ($saved, $kind, $name, $client): void {
                $connection = $saved($record) ?? new ToolConnection(['telco_id' => $record->id, 'kind' => $kind]);
                $moved = $connection->exists && rtrim($connection->base_url, '/') !== rtrim($data['base_url'], '/');

                if (blank($data['secret'] ?? null)) {
                    // Otherwise a changed address would send the saved secret to a different server.
                    if ($moved && filled($connection->secret)) {
                        Notification::make()->danger()->title('Enter the secret again because the address changed.')->send();
                        $action->halt();
                    }
                    unset($data['secret']);
                }

                $connection->fill($data)->save();

                if (! $connection->is_enabled) {
                    Notification::make()->success()->title("Saved. {$name} is off for this company.")->send();

                    return;
                }

                try {
                    (new $client($connection))->test();
                    Notification::make()->success()->title("Connected to {$name}")->send();
                } catch (ToolException $e) {
                    Notification::make()->danger()->title('Saved, but the test failed')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    private function saveConnection(Telco $telco, array $data, Action $action): void
    {
        $connection = $telco->librenmsConnection()->firstOrNew();
        $moved = $connection->exists && rtrim($connection->base_url, '/') !== rtrim($data['base_url'], '/');

        if (blank($data['api_token'] ?? null)) {
            // Otherwise a changed address would send the saved token to a different server.
            if ($moved) {
                Notification::make()->danger()->title('Enter the API token again because the address changed.')->send();
                $action->halt();
            }
            unset($data['api_token']);
        }

        $connection->fill([...$data, 'api_style' => null])->save();

        if (! $connection->is_enabled) {
            Notification::make()->success()->title('Saved. Monitoring is off for this company.')->send();

            return;
        }

        try {
            (new LibreNmsClient($connection))->connect();
        } catch (LibreNmsException $e) {
            Notification::make()->danger()->title('Saved, but the test failed')->body($e->getMessage())->persistent()->send();

            return;
        }

        SyncLibreNmsDevices::dispatch($connection->id);
        Notification::make()->success()->title('Connected to LibreNMS')->body('Devices are being imported now.')->send();
    }
}
