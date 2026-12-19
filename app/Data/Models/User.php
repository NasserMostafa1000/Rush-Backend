<?php

namespace App\Data\Models;

use App\Business\Services\LoyaltyPointsService;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        // Admin accounts can never be deleted (panel, bulk actions or code).
        static::deleting(function (User $user) {
            if ((int) $user->user_role_id === UserRole::ADMIN) {
                return false;
            }
        });

        // LoyaltyPointsService saves quietly, so this only sees manual edits (admin panel).
        static::updated(function (User $user) {
            if (! $user->wasChanged('loyalty_points')) {
                return;
            }
            $balance = (int) $user->loyalty_points;
            LoyaltyPointsService::record(
                $user->id,
                LoyaltyTransaction::ADJUSTMENT,
                $balance - (int) $user->getOriginal('loyalty_points'),
                $balance,
            );
        });
    }

    /** Orders this driver is carrying right now; having one makes them unavailable. */
    /**
     * A deleted account keeps its row, but its phone / email / social id
     * are unique columns. Free them so the same person can sign up again.
     */
    public static function releaseDeletedIdentity(?string $phone, ?string $email = null, ?string $column = null, ?string $providerId = null): void
    {
        if ($phone) {
            static::onlyTrashed()->where('phone', $phone)->update(['phone' => null]);
        }
        if ($email) {
            static::onlyTrashed()->whereRaw('LOWER(email) = ?', [strtolower($email)])->update(['email' => null]);
        }
        if ($column && $providerId && in_array($column, ['google_id', 'apple_id'], true)) {
            static::onlyTrashed()->where($column, $providerId)->update([$column => null]);
        }
    }

    public function activeDriverOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'driver_id')
            ->whereIn('status_id', [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP]);
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    protected $fillable = [
        'stripe_customer_id',
        'public_id',
        'invite_code',
        'invited_by_user_id',
        'loyalty_points',
        'license_image_path',
        'license_number',
        'profile_image_path',
        'push_notifications_enabled',
        'terms_accepted_at',
        'invite_reward_granted',
        'name',
        'email',
        'phone',
        'password',
        'user_role_id',
        'preferred_language',
        'os_provider_id',
        'google_id',
        'apple_id',
        'phone_verified_at',
        'last_login_at',
        'latitude',
        'longitude',
        'h3_index',
        'location_updated_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
        'apple_id',
    ];

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'location_updated_at' => 'datetime',
            'password' => 'hashed',
            'user_role_id' => 'integer',
            'os_provider_id' => 'integer',
            'loyalty_points' => 'integer',
            'deleted_identity' => 'array',
            'push_notifications_enabled' => 'boolean',
            'terms_accepted_at' => 'datetime',
            'invite_reward_granted' => 'boolean',
            'invite_qualified_at' => 'datetime',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(UserRole::class, 'user_role_id');
    }

    public function osProvider(): BelongsTo
    {
        return $this->belongsTo(OsProvider::class, 'os_provider_id');
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invited_by_user_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(AppNotification::class);
    }

    public function savedCards(): HasMany
    {
        return $this->hasMany(SavedCard::class);
    }

    public function savedAddresses(): HasMany
    {
        return $this->hasMany(SavedAddress::class);
    }

    public function driverProfile(): HasOne
    {
        return $this->hasOne(DriverProfile::class);
    }

    public function driverVehicles(): HasMany
    {
        return $this->hasMany(DriverVehicle::class);
    }

    public function userTypeCode(): string
    {
        return UserRole::codeFromId((int) $this->user_role_id);
    }

    public function isDriver(): bool
    {
        return (int) $this->user_role_id === UserRole::DRIVER;
    }

    public function isAdmin(): bool
    {
        return (int) $this->user_role_id === UserRole::ADMIN;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isAdmin();
    }

    public function authProviderCode(): string
    {
        return OsProvider::codeFromId((int) $this->os_provider_id);
    }
}
