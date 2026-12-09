<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Models\Setting;
use App\Services\Support\Settings;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

/** A form whose fields are named after the config values they change. */
abstract class SettingsPage extends Page
{
    protected static ?string $cluster = SettingsCluster::class;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    /** @return list<Component> */
    abstract protected function fields(): array;

    public function mount(): void
    {
        $this->fillForm();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(1)->components($this->fields());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')->footer([
                Actions::make([Action::make('save')->label('Save')->submit('save'), ...$this->tests()]),
            ]),
        ]);
    }

    public function getSubheading(): ?string
    {
        $last = Setting::whereIn('key', $this->keys())->with('user')->latest('updated_at')->latest('id')->first();

        return $last ? 'Last changed by '.($last->user?->name ?? 'someone').', '.$last->updated_at->timezone(config('app.display_timezone'))->format('M j, Y, g:i A') : null;
    }

    public function save(): void
    {
        $this->store();
        Notification::make()->success()->title('Saved')->send();
    }

    /** Buttons that save, then try it out. @return list<Action> */
    protected function tests(): array
    {
        return [];
    }

    /** What a field starts with. */
    protected function current(string $key): mixed
    {
        return config($key);
    }

    protected function store(): void
    {
        $state = $this->form->getState();
        $values = [];

        foreach ($this->keys() as $key) {
            if (Arr::has($state, $key)) {
                $values[$key] = Arr::get($state, $key);
            }
        }

        app(Settings::class)->save($values, auth()->user());
        $this->fillForm();
    }

    /** A password or key. What was saved never goes back to the browser. */
    protected function secret(string $key, string $label): TextInput
    {
        return TextInput::make($key)->label($label)->password()->revealable()->autocomplete('new-password')->maxLength(500)
            ->placeholder(fn () => filled(config($key)) ? 'Saved. Type here to replace it.' : null)
            ->dehydrated(fn (?string $state) => filled($state))
            ->hintAction(Action::make('remove')->label('Remove')->color('danger')->requiresConfirmation()
                ->visible(fn () => filled(config($key)))
                ->modalHeading("Remove the saved {$label}?")->modalSubmitActionLabel('Remove')
                ->action(function () use ($key): void {
                    app(Settings::class)->save([$key => null], auth()->user());
                    Notification::make()->success()->title('Removed')->send();
                }));
    }

    private function fillForm(): void
    {
        $shown = array_diff($this->keys(), Settings::SECRETS);
        $this->form->fill(Arr::undot(array_combine($shown, array_map($this->current(...), $shown))));
    }

    /** @return list<string> */
    private function keys(): array
    {
        return array_values(array_intersect(Settings::KEYS, array_map(fn ($field) => $field->getName(), array_values($this->form->getFlatFields(withHidden: true)))));
    }
}
