<?php

namespace App\Filament\Admin\Resources\TelcoResource\Pages;

use App\Filament\Admin\Resources\TelcoResource;
use App\Jobs\SyncLibreNmsDevices;
use App\Models\Telco;
use App\Models\ToolConnection;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use App\Services\Tools\OxidizedClient;
use App\Services\Tools\ProxmoxClient;
use App\Services\Tools\ToolClient;
use App\Services\Tools\ToolException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class EditTelco extends EditRecord
{
    protected static string $resource = TelcoResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            Section::make('Connections')->icon('heroicon-o-signal')->visible(fn () => auth()->user()->isAdmin())
                ->description('Their servers we read from. Only our admins see this. The company page links to LibreNMS and Proxmox once they are set up.')
                ->schema([View::make('filament.company-connections')]),
        ]);
    }

    /**
     * Each tool's state, for the Connections section.
     *
     * @return list<array{action: string, name: string, what: string, state: string, color: string, address: ?string}>
     */
    public function connections(): array
    {
        $telco = $this->telco();
        $nms = $telco->librenmsConnection;
        $tool = fn (string $kind) => $telco->toolConnections->firstWhere('kind', $kind);
        $toolState = fn (?ToolConnection $c) => match (true) {
            ! $c => ['Not set up', 'gray'],
            ! $c->is_enabled => ['Off', 'gray'],
            default => ['On', 'success'],
        };

        return [
            ['action' => 'librenms', 'name' => 'LibreNMS', 'what' => 'Alerts and devices. Critical alerts open tickets.', 'address' => $nms?->base_url,
                ...array_combine(['state', 'color'], match (true) {
                    ! $nms => ['Not set up', 'gray'],
                    ! $nms->is_enabled => ['Off', 'gray'],
                    $nms->failing_since !== null => ['Not answering', 'danger'],
                    default => ['On', 'success'],
                })],
            ['action' => 'oxidized', 'name' => 'Oxidized', 'what' => 'What changed on a router, shown on its tickets.', 'address' => $tool(ToolConnection::OXIDIZED)?->base_url,
                ...array_combine(['state', 'color'], $toolState($tool(ToolConnection::OXIDIZED)))],
            ['action' => 'proxmox', 'name' => 'Proxmox', 'what' => 'VM and container health and task logs.', 'address' => $tool(ToolConnection::PROXMOX)?->base_url,
                ...array_combine(['state', 'color'], $toolState($tool(ToolConnection::PROXMOX)))],
        ];
    }

    private function telco(): Telco
    {
        /** @var Telco $telco */
        $telco = $this->getRecord();
        $telco->loadMissing(['librenmsConnection', 'toolConnections']);

        return $telco;
    }

    public function librenmsAction(): Action
    {
        return Action::make('librenms')->label(fn () => $this->telco()->librenmsConnection ? 'Change' : 'Set up')->color('gray')->size('sm')
            ->visible(fn () => auth()->user()->isAdmin())
            ->modalHeading('LibreNMS')
            ->modalDescription('Use a token from a LibreNMS user who can view every device but change nothing.')
            ->modalSubmitActionLabel('Save and test')
            ->fillForm(function (): array {
                $connection = $this->telco()->librenmsConnection;

                return [
                    'base_url' => $connection?->base_url,
                    'allow_http' => $connection?->allow_http ?? false,
                    'is_enabled' => $connection?->is_enabled ?? true,
                    'hold_minutes' => $connection?->hold_minutes ?? 5,
                    'recovery_minutes' => $connection?->recovery_minutes ?? 10,
                    'mass_outage_devices' => $connection?->mass_outage_devices ?? 10,
                ];
            })
            ->schema([
                TextInput::make('base_url')->label('LibreNMS address')->placeholder('https://nms.example.com')->required()->url()->maxLength(255),
                TextInput::make('api_token')->label('API token')->password()->autocomplete('new-password')
                    ->required(fn () => ! $this->telco()->librenmsConnection)
                    ->helperText(fn () => $this->telco()->librenmsConnection ? 'Leave blank to keep the saved token.' : null),
                Toggle::make('is_enabled')->label('Check this server for alerts')->default(true),
                Toggle::make('allow_http')->label('Allow plain HTTP')->default(false)->helperText('Only for servers reached over a VPN: the token is sent unencrypted.'),
                TextInput::make('hold_minutes')->label('Minutes before a critical alert opens a ticket')->integer()->minValue(0)->maxValue(120)->default(5)->required(),
                TextInput::make('recovery_minutes')->label('Minutes back up before a ticket resolves itself')->integer()->minValue(1)->maxValue(1440)->default(10)->required(),
                TextInput::make('mass_outage_devices')->label('Devices down together that count as one outage')->integer()->minValue(2)->maxValue(1000)->default(10)->required(),
            ])
            ->action(fn (array $data, Action $action) => $this->saveLibreNms($data, $action));
    }

    public function oxidizedAction(): Action
    {
        return $this->toolAction(ToolConnection::OXIDIZED, 'Oxidized', OxidizedClient::class, 'Shows what changed on a router, on its tickets.', 'Username, if it has one', 'Password');
    }

    public function proxmoxAction(): Action
    {
        return $this->toolAction(ToolConnection::PROXMOX, 'Proxmox', ProxmoxClient::class, 'Shows VM and container health and task logs. Use a token that can only view: give the token itself the PVEAuditor role on /, since a token with Privilege Separation ticked does not get its user\'s permissions.', 'Token ID, such as wais@pve!tickets', 'Token secret');
    }

    /** @param  class-string<ToolClient>  $client */
    private function toolAction(string $kind, string $name, string $client, string $description, string $userLabel, string $secretLabel): Action
    {
        $saved = fn (): ?ToolConnection => $this->telco()->toolConnections()->where('kind', $kind)->first();

        return Action::make($kind)->label(fn () => $saved() ? 'Change' : 'Set up')->color('gray')->size('sm')
            ->visible(fn () => auth()->user()->isAdmin())
            ->modalHeading($name)
            ->modalDescription($description)
            ->modalSubmitActionLabel('Save and test')
            ->fillForm(fn () => $saved()?->only(['base_url', 'username', 'allow_insecure', 'is_enabled']) ?? ['is_enabled' => true])
            ->schema([
                TextInput::make('base_url')->label("{$name} address")->placeholder("https://{$kind}.example.com")->required()->url()->maxLength(255),
                TextInput::make('username')->label($userLabel)->maxLength(255)->autocomplete('off')->required($kind === ToolConnection::PROXMOX),
                TextInput::make('secret')->label($secretLabel)->password()->autocomplete('new-password')
                    ->required(fn () => $kind === ToolConnection::PROXMOX && ! $saved())
                    ->helperText(fn () => filled($saved()?->secret) ? 'Leave blank to keep the saved one.' : null),
                Toggle::make('is_enabled')->label('Use this connection'),
                Toggle::make('allow_insecure')->label('Allow an insecure connection')->helperText('For plain HTTP or a self-signed certificate. Only over a VPN: anyone in between could read the secret.'),
            ])
            ->action(function (array $data, Action $action) use ($saved, $kind, $name, $client): void {
                $connection = $saved() ?? new ToolConnection(['telco_id' => $this->getRecord()->getKey(), 'kind' => $kind]);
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
                $this->getRecord()->unsetRelation('toolConnections');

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

    /** @param  array<string, mixed>  $data */
    private function saveLibreNms(array $data, Action $action): void
    {
        $connection = $this->telco()->librenmsConnection()->firstOrNew();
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
        $this->getRecord()->unsetRelation('librenmsConnection');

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
