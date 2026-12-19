<?php

namespace App\Business\Support;

use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\Service;

/** Shared knobs for offer radius, geofence, wait-to-cancel, and app fee. */
final class TripRules
{
    public const APP_COMMISSION_AED = 5.0;

    public const DEFAULT_OFFER_RADIUS_M = 5000;

    public const DEFAULT_EXPAND_STEP_M = 5000;

    public const DEFAULT_EXPAND_INTERVAL_SECONDS = 30;

    /** Offers never search further than this (global apps cap around 15–25 km). */
    public const DEFAULT_MAX_OFFER_RADIUS_M = 20000;

    public const DEFAULT_ARRIVAL_GEOFENCE_M = 500;

    public const DEFAULT_DROPOFF_WAIT_MINUTES = 15;

    public const MIN_BILLABLE_KM = 1.0;

    public static function offerExpandStepMeters(): int
    {
        return max(1000, AppSetting::intValue('order.offer_expand_step_meters', self::DEFAULT_EXPAND_STEP_M));
    }

    public static function maxOfferRadiusMeters(): int
    {
        return max(self::DEFAULT_OFFER_RADIUS_M, AppSetting::intValue('order.max_offer_radius_meters', self::DEFAULT_MAX_OFFER_RADIUS_M));
    }

    public static function offerExpandIntervalSeconds(): int
    {
        return max(10, AppSetting::intValue('order.offer_expand_interval_seconds', self::DEFAULT_EXPAND_INTERVAL_SECONDS));
    }

    public static function arrivalGeofenceMeters(): int
    {
        return max(50, AppSetting::intValue('order.arrival_geofence_meters', self::DEFAULT_ARRIVAL_GEOFENCE_M));
    }

    public static function dropoffWaitMinutes(): int
    {
        return max(1, AppSetting::intValue('order.dropoff_wait_minutes', self::DEFAULT_DROPOFF_WAIT_MINUTES));
    }

    /** Fixed fee added to every order on top of the per-km price (dashboard). */
    public static function minOrderFee(): float
    {
        $raw = AppSetting::getValue('order.min_order_fee');

        return $raw === null || $raw === '' ? 0.0 : max(0.0, round((float) $raw, 2));
    }

    /** Flat Rush In Minutes surcharge (dashboard). Kept by the app, deducted from the driver. */
    public static function rushFee(): float
    {
        $raw = AppSetting::getValue('order.rush_fee_aed');

        return $raw === null || $raw === '' ? 0.0 : max(0.0, round((float) $raw, 2));
    }

    public static function appCommission(): float
    {
        $raw = AppSetting::getValue('order.app_commission_aed');
        if ($raw === null || $raw === '') {
            return self::APP_COMMISSION_AED;
        }

        return max(0.0, round((float) $raw, 2));
    }

    /** Per-km rate from the order's service + delivery speed on the first detail. */
    public static function perKmRateFor(Order $order): float
    {
        if ($order->per_km_rate !== null) {
            return (float) $order->per_km_rate;
        }

        $order->loadMissing(['service', 'details.deliverySpeed', 'details.transportation']);
        $service = $order->service;
        if (! $service instanceof Service) {
            return 0.0;
        }

        // Rush In Minutes is a flat fee (rushFee); the km rate depends on the vehicle.
        $code = $order->details->first()?->transportation?->code;
        $rate = self::kmRate($service, $code);

        return round($rate, 2);
    }

    /** Per-km price for a vehicle code (car has its own price, motorcycle uses standard). */
    public static function kmRate(?Service $service, ?string $vehicleCode): float
    {
        if (! $service) {
            return 0.0;
        }
        if ($vehicleCode === 'car' && $service->car_price_per_km !== null) {
            return (float) $service->car_price_per_km;
        }

        return (float) ($service->standard_price ?? 0);
    }

    /**
     * Per-km rate for the return trip after a failed delivery. Set by the admin
     * per vehicle in Platform settings; blank falls back to the outbound rate.
     */
    public static function returnPerKmRateFor(Order $order): float
    {
        $order->loadMissing(['details.transportation']);
        $code = $order->details->first()?->transportation?->code === 'car' ? 'car' : 'motorcycle';
        $raw = AppSetting::getValue('order.return_per_km_'.$code);
        if ($raw === null || $raw === '') {
            return self::perKmRateFor($order);
        }

        return max(0.0, round((float) $raw, 2));
    }

    public static function billableKm(float $km): float
    {
        return max(self::MIN_BILLABLE_KM, round($km, 2));
    }

    /** Return-trip billing: ceil of at least 1 km. */
    public static function billableKmCeil(float $km): float
    {
        return (float) max(1, (int) ceil(max(0.0, $km)));
    }

    public static function distanceFee(float $km, float $perKm): float
    {
        return round(self::billableKm($km) * $perKm, 2);
    }

    public static function returnDistanceFee(float $km, float $perKm): float
    {
        return round(self::billableKmCeil($km) * $perKm, 2);
    }
}
