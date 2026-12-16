<?php

namespace App\Data\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a customer's points balance (positive = earned, negative = spent).
 */
class LoyaltyTransaction extends Model
{
    public const INVITE_REWARD = 'invite_reward';

    public const REDEEMED = 'redeemed';

    public const REFUNDED = 'refunded';

    public const ADJUSTMENT = 'adjustment';

    protected $fillable = [
        'public_id',
        'user_id',
        'type',
        'points',
        'balance_after',
        'order_id',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
