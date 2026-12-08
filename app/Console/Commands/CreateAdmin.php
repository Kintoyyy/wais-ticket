<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class CreateAdmin extends Command
{
    protected $signature = 'people:create-admin';

    protected $description = 'Create the first admin account';

    public function handle(): int
    {
        $user = new User([
            'name' => text('Name', required: true),
            'email' => text('Email', required: true, validate: ['email' => 'email|unique:users,email']),
            'password' => password('Password', required: true, validate: ['password' => 'min:12']),
        ]);
        // Whoever can run this already controls the server, and email may not be set up yet.
        $user->forceFill(['role' => Role::Admin, 'email_verified_at' => now()])->save();
        $this->info('Done. Sign in at '.url('/admin'));

        return self::SUCCESS;
    }
}
