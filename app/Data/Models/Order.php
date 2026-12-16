<?php

namespace App\Data\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Order extends Model
{
    /** Drivers see a scheduled order this long before its pickup time. */
    public const SCHEDULED_LEAD_MINUTES = 30;

    public static function driverRatingCacheKey(int $driverId): string
    {
        return 'rush:driver-rating:'.$driverId;
    }

    protected static function booted(): void
    {
        // Keep the cached driver rating exact: drop it whenever a rating (or the
        // order's driver) changes, or a rated order is deleted.
        $forget = static function (Order $order): void {
            foreach (array_filter([$order->driver_id, $order->getOriginal('driver_id')]) as $id) {
                \Illuminate\Support\Facades\Cache::forget(self::driverRatingCacheKey((int) $id));
            }
        };
        static::saved(function (Order $order) use ($forget): void {
            if ($order->wasChanged(['rating', 'driver_id']) || ($order->wasRecentlyCreated && $order->rating !== null)) {
                $forget($order);
            }

            // An order in hand ended: the next one in the driver's queue starts.
            $driverId = (int) ($order->driver_id ?: $order->getOriginal('driver_id'));
            $was = (int) $order->getOriginal('status_id');
            $ended = $order->wasChanged('status_id')
                && in_array($was, [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP], true)
                && in_array((int) $order->status_id, [OrderStatus::DELIVERED, OrderStatus::CANCELLED, OrderStatus::AWAITING_DRIVER], true);
            if ($driverId && $ended) {
                \Illuminate\Support\Facades\DB::afterCommit(static fn () => rescue(
                    fn () => app(\App\Business\Services\NotificationService::class)->notifyQueueAdvanced($driverId),
                ));
            }
        });
        static::deleted($forget);
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'driver_id',
        'queue_position',
        'service_id',
        'status_id',
        'total',
        'subtotal',
        'discount_amount',
        'tip_amount',
        'driver_earning_amount',
        'cash_to_collect',
        'cash_settlement_status',
        'cash_settled_at',
        'loyalty_discount_amount',
        'loyalty_points_redeemed',
        'promo_code_id',
        'payment_method',
        'payer',
        'pickup_timing',
        'scheduled_pickup_at',
        'distance_km',
        'estimated_pickup_minutes',
        'estimated_delivery_minutes',
        'rating',
        'rating_comment',
        'delivery_proof_path',
        'picked_up_at',
        'delivered_at',
        'cancelled_at',
        'cancellation_reason',
        'refund_status',
        'ordered_at',
        'offer_expires_at',
        'offer_notify_count',
        'offer_search_radius_m',
        'offer_radius_expanded_at',
        'per_km_rate',
        'distance_fee',
        'vehicle_fee',
        'app_commission',
        'rush_fee',
        'location_change_fee',
        'location_change_km',
        'return_distance_km',
        'return_per_km_rate',
        'return_distance_fee',
        'cancellation_fee_total',
        'cancelled_by',
        'dropoff_wait_started_at',
        'pricing_breakdown',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tip_amount' => 'decimal:2',
            'driver_earning_amount' => 'decimal:2',
            'cash_to_collect' => 'decimal:2',
            'cash_settled_at' => 'datetime',
            'loyalty_discount_amount' => 'decimal:2',
            'distance_km' => 'decimal:2',
            'per_km_rate' => 'decimal:2',
            'distance_fee' => 'decimal:2',
            'vehicle_fee' => 'decimal:2',
            'app_commission' => 'decimal:2',
            'rush_fee' => 'decimal:2',
            'location_change_fee' => 'decimal:2',
            'location_change_km' => 'decimal:2',
            'return_distance_km' => 'decimal:2',
            'return_per_km_rate' => 'decimal:2',
            'return_distance_fee' => 'decimal:2',
            'cancellation_fee_total' => 'decimal:2',
            'loyalty_points_redeemed' => 'integer',
            'estimated_pickup_minutes' => 'integer',
            'estimated_delivery_minutes' => 'integer',
            'offer_search_radius_m' => 'integer',
            'offer_notify_count' => 'integer',
            'rating' => 'integer',
            'ordered_at' => 'datetime',
            'offer_expires_at' => 'datetime',
            'offer_radius_expanded_at' => 'datetime',
            'scheduled_pickup_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'dropoff_wait_started_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'pricing_breakdown' => 'array',
            'service_id' => 'integer',
            'status_id' => 'integer',
            'user_id' => 'integer',
            'driver_id' => 'integer',
            'queue_position' => 'integer',
            'promo_code_id' => 'integer',
        ];
    }

    /** When drivers start getting this order: now, or shortly before a scheduled pickup. */
    public function offerStartsAt(): Carbon
    {
        $start = $this->ordered_at ?? $this->created_at ?? now('UTC');
        $scheduled = $this->scheduled_pickup_at?->copy()->subMinutes(self::SCHEDULED_LEAD_MINUTES);

        return $scheduled && $scheduled->gt($start) ? $scheduled : $start->copy();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id')->withTrashed();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'status_id');
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function details(): HasMany
    {
        return $this->hasMany(OrderDetail::class, 'order_id')->orderBy('position')->orderBy('id');
    }

    public function statusEvents(): HasMany
    {
        return $this->hasMany(OrderStatusEvent::class, 'order_id')->orderBy('occurred_at');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id');
    }
}
