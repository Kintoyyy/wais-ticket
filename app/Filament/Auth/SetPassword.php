<?php

namespace App\Filament\Auth;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/** First sign-in: replace the temporary password. */
class SetPassword extends SimplePage
{
    /** @var array<string, mixed>|null */
    public ?array $data = [];

    protected static ?string $title = 'Choose your own password';

    public function mount(): void
    {
        if (! Filament::auth()->user()?->temporary_password_until) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $this->form->fill();
    }

    public function getSubheading(): string
    {
        return 'You signed in with a temporary password. Choose a new one to continue.';
    }

    // Nothing but this page until it is done.
    protected function getLayoutData(): array
    {
        return [...parent::getLayoutData(), 'hasDatabaseNotifications' => false];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('password')->label('New password')->password()->revealable()->required()
                ->autocomplete('new-password')->autofocus()
                ->rules([Password::defaults(), fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    if (Hash::check((string) $value, Filament::auth()->user()->password)) {
                        $fail('Choose a different password from the temporary one.');
                    }
                }])
                ->helperText(fn () => 'At least '.config('support.passwords.min').' characters.')
                ->same('password_confirmation')->validationMessages(['same' => 'The two passwords do not match.']),
            TextInput::make('password_confirmation')->label('Type it again')->password()->revealable()->required()
                ->autocomplete('new-password')->dehydrated(false),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')->footer([
                Actions::make([Action::make('save')->label('Save and continue')->submit('save')])->fullWidth(),
            ]),
        ]);
    }

    public function save(): void
    {
        $user = Filament::auth()->user();
        $user->forceFill(['password' => $this->form->getState()['password'], 'temporary_password_until' => null])->save();

        // Keeps this session signed in; any other session using the old password is ended.
        session()->forget('password_hash_'.Filament::getAuthGuard());
        session()->regenerate();

        Notification::make()->success()->title('Password saved')->send();
        $this->redirect(Filament::getUrl());
    }
}
