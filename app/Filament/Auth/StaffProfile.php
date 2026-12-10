<?php

namespace App\Filament\Auth;

use App\Filament\Support\RingPhone;
use App\Filament\Support\WaysToPay;
use App\Models\User;
use App\Services\Pager\Semaphore;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class StaffProfile extends Profile
{
    public function form(Schema $schema): Schema
    {
        return $schema->inlineLabel(false)->components([
            Section::make('About you')->icon('heroicon-o-user-circle')->columns(2)->schema([
                self::pictureField()->columnSpanFull(),
                $this->getNameFormComponent(),
                self::jobTitleField(),
                $this->getEmailFormComponent(),
                self::mobileField(),
            ]),
            Section::make('Getting paid')->icon('heroicon-o-banknotes')->description('Printed on bills for retainers and projects paid to you.')->collapsible()->collapsed()->schema([
                Textarea::make('payment_details')->label('How companies pay me')->rows(3)->maxLength(1000)
                    ->placeholder("GCash 0917 123 4567, Juan D.\nBPI Savings 1234 5678 90"),
                WaysToPay::field('ways_to_pay'),
            ]),
            Section::make('Emails I get')->icon('heroicon-o-envelope')->description('You still see everything in the bell and on Telegram. Invitations and password resets always come.')->schema([
                CheckboxList::make('emails')->hiddenLabel()->options(User::EMAIL_KINDS),
            ]),
            $this->passwordSection(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            RingPhone::section(),
            ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
        ]);
    }

    protected function isTwoStepRequired(): bool
    {
        return (bool) config('app.require_staff_mfa');
    }

    /** @param  array<string, mixed>  $data */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['emails'] = array_values(array_diff(array_keys(User::EMAIL_KINDS), $this->getUser()->muted_emails ?? []));

        return parent::mutateFormDataBeforeFill($data);
    }

    /** Stores what they turned off, so a new kind of email reaches everyone until they turn it off. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['muted_emails'] = array_values(array_diff(array_keys(User::EMAIL_KINDS), $data['emails'] ?? []));
        unset($data['emails']);

        return parent::mutateFormDataBeforeSave($data);
    }

    /** Signs our emails to companies, under the name. */
    public static function jobTitleField(): TextInput
    {
        return TextInput::make('job_title')->label('Job title')->maxLength(80)->placeholder('Network Engineer')
            ->datalist(['Network Engineer', 'Systems Engineer', 'NOC Engineer', 'Server Administrator', 'Support Lead', 'Technical Support', 'Project Manager', 'Account Manager'])
            ->helperText('Signs your emails to companies, under your name.');
    }

    /** Where urgent tickets are texted. */
    public static function mobileField(): TextInput
    {
        return TextInput::make('phone')->label('Mobile number')->tel()->maxLength(40)->placeholder('0917 123 4567')
            ->helperText('Urgent tickets can be texted here.')
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && Semaphore::number($value) === null) {
                    $fail('Enter a Philippine mobile number, like 0917 123 4567.');
                }
            });
    }
}
