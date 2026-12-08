<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BasePage;
use Filament\Schemas\Components\Component;

/**
 * Staff may have unverified emails, so a mistyped address could belong to a stranger.
 * Reset links therefore only go to verified ones; anyone else asks their manager.
 */
class RequestPasswordReset extends BasePage
{
    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()
            ->helperText('This only works if your email is verified. Otherwise, ask your manager for a new password.');
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            ...parent::getCredentialsFromFormData($data),
            'verified' => fn ($query) => $query->whereNotNull('email_verified_at'),
        ];
    }
}
