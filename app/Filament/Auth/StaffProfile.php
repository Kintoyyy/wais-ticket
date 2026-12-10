<?php

namespace App\Filament\Auth;

use App\Filament\Support\RingPhone;
use App\Services\Pager\Semaphore;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class StaffProfile extends Profile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            self::pictureField(),
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            self::mobileField(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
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
