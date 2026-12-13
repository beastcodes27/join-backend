<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('admin:make {email : The email address of the user to promote to administrator}')]
#[Description('Promote an existing user to administrator')]
class AdminMakeCommand extends Command
{
    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error("No user found with email: {$this->argument('email')}");

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => true])->save();

        $this->info("User {$user->name} ({$user->email}) is now an administrator.");

        return self::SUCCESS;
    }
}
