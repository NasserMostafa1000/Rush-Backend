<?php

namespace Database\Seeders;

use App\Business\Support\InviteCode;
use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Ensures demo personal + store accounts exist for mobile ↔ API testing.
 *
 * Personal: +971501234567 / stored as 971501234567
 * Store:    +971509998877 / stored as 971509998877
 */
class DemoCustomerSeeder extends Seeder
{
    public function run(): void
    {
        $this->upsert(
            phone: '971501234567',
            name: 'Demo Person',
            roleId: UserRole::PERSONAL,
            email: 'person@rush.test',
            invite: 'PERSON01',
        );

        $this->upsert(
            phone: '971509998877',
            name: 'Demo Store',
            roleId: UserRole::STORE,
            email: 'store@rush.test',
            invite: 'STORE01',
            loyalty: 100,
        );
    }

    private function upsert(
        string $phone,
        string $name,
        int $roleId,
        string $email,
        string $invite,
        int $loyalty = 0,
    ): void {
        $user = User::query()->where('phone', $phone)->first();

        if ($user) {
            $user->forceFill([
                'name' => $name,
                'email' => $user->email ?: $email,
                'user_role_id' => $roleId,
                'loyalty_points' => max((int) $user->loyalty_points, $loyalty),
                'phone_verified_at' => $user->phone_verified_at ?? now(),
            ])->save();

            return;
        }

        User::query()->create([
            'public_id' => (string) Str::ulid(),
            'invite_code' => $invite ?: InviteCode::generate(),
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'user_role_id' => $roleId,
            'preferred_language' => 'en',
            'os_provider_id' => OsProvider::PHONE,
            'phone_verified_at' => now(),
            'loyalty_points' => $loyalty,
        ]);
    }
}
