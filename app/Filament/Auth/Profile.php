<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\EditProfile;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Schema;

class Profile extends EditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            self::pictureField(),
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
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
