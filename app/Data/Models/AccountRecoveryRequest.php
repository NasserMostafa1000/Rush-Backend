<?php

namespace App\Data\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A driver who lost their phone number asks to move the account to a new one. */
class AccountRecoveryRequest extends Model
{
    public const METHODS = ['password', 'email', 'emergency_phone', 'identity'];

    /** Methods proven on the spot: the number moves at once, no admin review. */
    public const INSTANT_METHODS = ['password', 'email', 'emergency_phone'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'evidence_verified' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
