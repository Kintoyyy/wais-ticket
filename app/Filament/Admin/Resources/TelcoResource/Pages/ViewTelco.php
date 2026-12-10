<?php

namespace App\Filament\Admin\Resources\TelcoResource\Pages;

use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource;
use App\Models\Telco;
use App\Models\ToolConnection;
use App\Models\User;
use App\Services\Companies\CompanyArchive;
use App\Services\Support\ViewAs;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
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
            Action::make('openLibrenms')->label('LibreNMS')->icon('heroicon-m-arrow-top-right-on-square')->iconPosition('after')->color('gray')
                ->url(fn (Telco $record) => $record->librenmsConnection?->base_url, shouldOpenInNewTab: true)
                ->visible(fn (Telco $record) => filled($record->librenmsConnection?->base_url)),
            Action::make('openProxmox')->label('Proxmox')->icon('heroicon-m-arrow-top-right-on-square')->iconPosition('after')->color('gray')
                ->url(fn (Telco $record) => $this->toolUrl($record, ToolConnection::PROXMOX), shouldOpenInNewTab: true)
                ->visible(fn (Telco $record) => filled($this->toolUrl($record, ToolConnection::PROXMOX))),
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

    /** The tool's own page, when it is set up and on. */
    private function toolUrl(Telco $telco, string $kind): ?string
    {
        $connection = $telco->toolConnections->firstWhere('kind', $kind);

        return $connection?->is_enabled ? $connection->base_url : null;
    }
}
