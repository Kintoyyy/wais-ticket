<?php

namespace App\Filament\Auth;

use App\Enums\Role;
use App\Filament\Support\ContactFields;
use App\Models\User;
use App\Services\People\UserAccounts;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** A manager's first step: the people we should call at their company. */
class AddContacts extends SimplePage
{
    /** One may be away, so we always have someone else to try. */
    public const MINIMUM = 2;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    protected static ?string $title = 'Who should we call?';

    private UserAccounts $accounts;

    public static function isNeededFor(User $user): bool
    {
        return $user->isTelcoManager() && $user->canUseApp() && self::missing($user) > 0;
    }

    /** How many more contacts the company still needs. */
    private static function missing(User $user): int
    {
        return max(0, self::MINIMUM - $user->telco->contacts()->count());
    }

    public function boot(UserAccounts $accounts): void
    {
        $this->accounts = $accounts;
    }

    public function mount(): void
    {
        if (! self::isNeededFor(Filament::auth()->user())) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $this->form->fill(['contacts' => array_fill(0, self::missing(Filament::auth()->user()), ['escalation_level' => 1])]);
    }

    public function getSubheading(): string
    {
        $user = Filament::auth()->user();
        $have = $user->telco->contacts()->count();

        return "When {$user->telco->name} has an urgent problem, we call these people. Add at least ".self::MINIMUM.($have ? " (you have {$have} already)" : '').', so we can reach someone when the first is away. You can change them later under Contacts.';
    }

    public function getMaxWidth(): Width|string|null
    {
        return Width::FourExtraLarge;
    }

    // Nothing but this page until it is done.
    protected function getLayoutData(): array
    {
        return [...parent::getLayoutData(), 'hasDatabaseNotifications' => false];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Repeater::make('contacts')->hiddenLabel()->columns(2)->addActionLabel('Add another person')
                ->minItems(fn () => self::missing(Filament::auth()->user()))->maxItems(10)
                ->itemLabel(fn (array $state): string => filled($state['name'] ?? null) ? $state['name'] : 'New contact')
                ->schema([
                    ...array_map(fn ($field) => match ($field instanceof TextInput ? $field->getName() : null) {
                        // Without a number, a contact is no use at 2 AM.
                        'phone' => $field->required(),
                        // The invite goes here, and it must not belong to someone who already signs in.
                        'email' => $field->required(fn (Get $get): bool => (bool) $get('invite'))
                            ->rules(fn (Get $get): array => $get('invite') ? [Rule::unique('users', 'email')] : [])
                            ->validationMessages(['unique' => 'Someone already signs in with this email.']),
                        default => $field,
                    }, ContactFields::make()),
                    Checkbox::make('invite')->label('Also invite them to sign in')->live()->columnSpanFull()
                        ->helperText('They can then report and follow tickets for your company. We email them a link to choose a password. You can manage everyone who signs in later under Our staff.'),
                    Checkbox::make('manager')->label('They can also add and remove your staff')->columnSpanFull()
                        ->visible(fn (Get $get): bool => (bool) $get('invite')),
                ]),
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
        abort_unless($user->isTelcoManager(), 403);
        $contacts = $this->form->getState()['contacts'];

        $invited = DB::transaction(function () use ($contacts, $user): int {
            $invited = [];

            foreach ($contacts as $contact) {
                $user->telco->contacts()->create([
                    ...collect($contact)->only(['name', 'position', 'escalation_level', 'preferred_channel', 'phone', 'email', 'messenger', 'available_hours'])->all(),
                    'added_by_company' => true,
                ]);

                // The same address twice gets one account.
                $email = strtolower((string) ($contact['email'] ?? ''));
                if (($contact['invite'] ?? false) && $email !== '' && ! isset($invited[$email])) {
                    $this->accounts->create(['name' => $contact['name'], 'email' => $contact['email'], 'phone' => $contact['phone'] ?? null, 'role' => ($contact['manager'] ?? false) ? Role::TelcoManager : Role::TelcoUser], $user);
                    $invited[$email] = true;
                }
            }

            return count($invited);
        });

        Notification::make()->success()->title('Thank you. We know whom to call now.')
            ->body($invited ? trans_choice('{1} We emailed 1 invite.|[2,*] We emailed :count invites.', $invited) : null)->send();
        $this->redirect(Filament::getUrl());
    }
}
