<?php

namespace App\Console\Commands;

use App\Business\Support\InviteCode;
use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateAdminUser extends Command
{
    protected $signature = 'rush:create-admin
        {--email=admin@rush.local : Admin email}
        {--password=password : Admin password}
        {--name=Rush Admin : Display name}';

    protected $description = 'Create or update a Filament admin user for the Rush dashboard';

    public function handle(): int
    {
        $email = (string) $this->option('email');
        $password = (string) $this->option('password');
        $name = (string) $this->option('name');

        $user = User::query()->where('email', $email)->first();

        if ($user) {
            $user->forceFill([
                'name' => $name,
                'password' => $password,
                'user_role_id' => UserRole::ADMIN,
            ])->save();
            $this->info("Updated existing admin: {$email}");
        } else {
            User::query()->create([
                'public_id' => (string) Str::ulid(),
                'invite_code' => InviteCode::generate(),
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'user_role_id' => UserRole::ADMIN,
                'preferred_language' => 'en',
                'os_provider_id' => OsProvider::PHONE,
                'push_notifications_enabled' => false,
            ]);
            $this->info("Created admin: {$email}");
        }

        $this->line('Login at /admin with the email and password you provided.');

        return self::SUCCESS;
    }
}
