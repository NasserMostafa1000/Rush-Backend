<?php

namespace App\Filament\Support;

use App\Business\Services\CloudflareR2Service;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;

/**
 * Resolves driver media URLs + vehicle summaries for Filament admin cards.
 */
final class DriverAdminPresenter
{
    public static function r2(): CloudflareR2Service
    {
        return app(CloudflareR2Service::class);
    }

    public static function url(?string $path): ?string
    {
        return self::r2()->url($path);
    }

    public static function personalPhotoUrl(User $user): ?string
    {
        $path = $user->driverProfile?->personal_photo_path ?: $user->profile_image_path;

        return self::url($path);
    }

    public static function licenseUrl(User $user): ?string
    {
        $path = $user->driverProfile?->driving_license_front_path ?: $user->license_image_path;

        return self::url($path);
    }

    public static function idFrontUrl(User $user): ?string
    {
        return self::url($user->driverProfile?->national_id_front_path);
    }

    public static function idBackUrl(User $user): ?string
    {
        return self::url($user->driverProfile?->national_id_back_path);
    }

    public static function currentVehicle(User $user): ?DriverVehicle
    {
        $vehicles = $user->relationLoaded('driverVehicles')
            ? $user->driverVehicles
            : $user->driverVehicles()->with('transportation')->get();

        return $vehicles->firstWhere('is_current', true) ?? $vehicles->first();
    }

    public static function vehicleImageUrl(User $user): ?string
    {
        return self::url(self::currentVehicle($user)?->vehicle_image_path);
    }

    public static function vehicleDocumentUrl(User $user): ?string
    {
        return self::url(self::currentVehicle($user)?->document_path);
    }

    public static function vehicleTypeCode(User $user): ?string
    {
        $vehicle = self::currentVehicle($user);
        if (! $vehicle) {
            return null;
        }

        return $vehicle->transportation?->code
            ?? match ((int) $vehicle->service_transportation_id) {
                ServiceTransportation::CAR => 'car',
                ServiceTransportation::MOTORCYCLE => 'motorcycle',
                default => null,
            };
    }

    public static function vehicleTypeLabel(User $user): string
    {
        $vehicle = self::currentVehicle($user);

        return $vehicle?->transportation?->label
            ?? $vehicle?->transportation?->code
            ?? '—';
    }

    public static function plateNumber(User $user): string
    {
        return self::currentVehicle($user)?->plate_number ?: '—';
    }

    public static function statusBadgeColor(?string $status): string
    {
        return match ($status) {
            DriverProfile::STATUS_APPROVED => 'success',
            DriverProfile::STATUS_UNDER_REVIEW => 'warning',
            DriverProfile::STATUS_REJECTED => 'danger',
            default => 'gray',
        };
    }
}
