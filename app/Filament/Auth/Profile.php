<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\EditProfile;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;

/** The profile companies' people see. Our team's adds more; see StaffProfile. */
class Profile extends EditProfile
{
    public function getMaxContentWidth(): Width
    {
        return Width::FourExtraLarge;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->inlineLabel(false)->components([
            Section::make('About you')->icon('heroicon-o-user-circle')->columns(2)->schema([
                self::pictureField()->columnSpanFull(),
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
            ]),
            $this->passwordSection(),
        ]);
    }

    /** All three boxes show at once. They're only required when a new password is typed. */
    protected function passwordSection(): Section
    {
        $changing = fn (Get $get): bool => filled($get('password'));

        return Section::make('Password')->icon('heroicon-o-key')->collapsible()->collapsed()
            ->description('To change it, enter your current password, then the new one twice. Leave them empty to keep it.')
            ->columns(2)->schema([
                $this->getCurrentPasswordFormComponent()->label('Current password')->belowContent(null)->columnSpanFull()
                    ->visible(true)->nullable()
                    // Also needed to change the email address.
                    ->required(fn (Get $get): bool => $changing($get) || $get('email') !== $this->getUser()->getAttributeValue('email')),
                $this->getPasswordFormComponent()->label('New password'),
                $this->getPasswordConfirmationFormComponent()->label('Confirm new password')
                    ->visible(true)->required($changing),
            ]);
    }

    /** Filament's two-step section, said plainly to be optional unless the team must use it. */
    public function getMultiFactorAuthenticationContentComponent(): ?Component
    {
        $required = $this->isTwoStepRequired();

        return parent::getMultiFactorAuthenticationContentComponent()?->label(null)->heading('Two-step sign-in'.($required ? '' : ' (optional)'))
            ->icon('heroicon-o-shield-check')->compact(false)->secondary(false)
            ->description($required
                ? 'Our team must use it: you enter a code from an app on your phone as well as your password.'
                : 'Adds a code from an app on your phone to your password, so a stolen password alone can\'t get in. You can turn it on or off here at any time.');
    }

    protected function isTwoStepRequired(): bool
    {
        return false;
    }

    /** Shrunk and cropped square in the browser before it is sent. */
    public static function pictureField(): FileUpload
    {
        return FileUpload::make('avatar_path')->label('Profile picture')->avatar()->image()
            ->disk('public')->directory('avatars')->visibility('public')
            // Not SVG: it can carry scripts, and these are served as they are.
            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(5120)
            ->imageCropAspectRatio('1:1')->imageResizeMode('cover')->imageResizeTargetWidth('256')->imageResizeTargetHeight('256');
    }
}
