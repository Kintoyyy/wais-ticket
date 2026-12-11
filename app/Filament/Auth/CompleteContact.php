<?php

namespace App\Filament\Auth;

use App\Filament\Support\ContactFields;
use App\Models\TelcoContact;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;

/** Asks company staff who are listed in Contacts to complete their phone and Messenger link before continuing. */
class CompleteContact extends SimplePage
{
    /** @var array<string, mixed>|null */
    public ?array $data = [];

    protected static ?string $title = 'Complete your contact details';

    public static function contactFor(User $user): ?TelcoContact
    {
        if (! $user->isTelcoUser() || ! $user->telco) {
            return null;
        }

        return $user->telco->contacts()
            ->whereRaw('lower(email) = ?', [strtolower($user->email)])
            ->orderBy('id')
            ->first();
    }

    public static function isNeededFor(User $user): bool
    {
        if (! $user->isTelcoUser() || ! $user->canUseApp()) {
            return false;
        }

        $contact = self::contactFor($user);

        return $contact !== null && (blank($contact->phone) || blank($contact->messenger));
    }

    public function mount(): void
    {
        $user = Filament::auth()->user();

        if (! self::isNeededFor($user)) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $contact = self::contactFor($user);

        $this->form->fill([
            'name' => $contact->name ?: $user->name,
            'position' => $contact->position,
            'preferred_channel' => $contact->preferred_channel,
            'phone' => $contact->phone ?: $user->phone,
            'messenger' => $contact->messenger,
            'available_hours' => $contact->available_hours,
        ]);
    }

    public function getSubheading(): string
    {
        $user = Filament::auth()->user();

        return "You are listed as a contact for {$user->telco->name}. Add your phone number and Messenger link so our team can reach you quickly during an outage.";
    }

    public function getMaxWidth(): Width|string|null
    {
        return Width::TwoExtraLarge;
    }

    // Nothing but this page until it is done.
    protected function getLayoutData(): array
    {
        return [...parent::getLayoutData(), 'hasDatabaseNotifications' => false];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('position')->maxLength(255),
            TextInput::make('phone')->label('Phone')->tel()->required()->maxLength(40),
            ContactFields::messengerField()->required(),
            Select::make('preferred_channel')->label('Best way to reach you')->options(array_combine($c = ['Call', 'Viber', 'Messenger', 'Email', 'Telegram'], $c)),
            TextInput::make('available_hours')->placeholder('Mon to Fri, 8 AM to 5 PM')->maxLength(255),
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
        $contact = self::contactFor($user);
        abort_unless($contact !== null, 403);

        $state = $this->form->getState();

        DB::transaction(function () use ($user, $contact, $state): void {
            $contact->update([
                'name' => $state['name'],
                'position' => $state['position'] ?: null,
                'phone' => $state['phone'],
                'messenger' => $state['messenger'],
                'preferred_channel' => $state['preferred_channel'] ?: null,
                'available_hours' => $state['available_hours'] ?: null,
            ]);

            if (blank($user->phone)) {
                $user->update(['phone' => $state['phone']]);
            }
        });

        Notification::make()->success()->title('Thank you. Your contact details are saved.')->send();
        $this->redirect(Filament::getUrl());
    }
}
