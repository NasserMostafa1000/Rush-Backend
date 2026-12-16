<?php

namespace App\Data\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DriverProfile extends Model
{
    public const STATUS_INCOMPLETE = 'incomplete';

    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** Admin asked the driver to fix specific fields, then resubmit. */
    public const STATUS_CHANGES_REQUESTED = 'changes_requested';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_INCOMPLETE,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CHANGES_REQUESTED,
    ];

    protected $fillable = [
        'user_id',
        'national_id_number',
        'national_id_front_path',
        'national_id_back_path',
        'personal_photo_path',
        'driving_license_front_path',
        'emergency_contact_name',
        'emergency_contact_phone',
        'bank_name',
        'iban',
        'ziina_payment_link',
        'service_area',
        'verification_status',
        'verification_note',
        'pending_changes',
        'pending_submitted_at',
        'requested_fields',
        'submitted_at',
        'id_docs_draft_at',
        'verified_at',
        'is_online',
        'last_latitude',
        'last_longitude',
        'last_online_at',
        'ai_check',
        'ai_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'submitted_at' => 'datetime',
            'id_docs_draft_at' => 'datetime',
            'verified_at' => 'datetime',
            'is_online' => 'boolean',
            'last_latitude' => 'decimal:7',
            'last_longitude' => 'decimal:7',
            'last_online_at' => 'datetime',
            'ai_check' => 'array',
            'pending_changes' => 'array',
            'pending_submitted_at' => 'datetime',
            'requested_fields' => 'array',
            'ai_checked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function canGoOnline(): bool
    {
        return $this->verification_status === self::STATUS_APPROVED;
    }
}
