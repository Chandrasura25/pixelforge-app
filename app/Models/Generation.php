<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Generation extends Model
{
    public const SUBMITTING = 'submitting';
    public const QUEUED = 'queued';
    public const PROCESSING = 'processing';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';

    /** Statuses only ever move forward through this order. */
    public const ORDER = [self::SUBMITTING => 0, self::QUEUED => 1, self::PROCESSING => 2, self::SUCCEEDED => 3, self::FAILED => 3];

    protected $guarded = [];

    protected $casts = [
        'reference_images' => 'array',
        'rates' => 'array',
        'usage' => 'array',
        'image_url_expires_at' => 'datetime',
        'provider_created_at' => 'datetime',
        'provider_completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, [self::SUCCEEDED, self::FAILED], true);
    }

    public function toFrontend(): array
    {
        return [
            'id' => $this->uuid,
            'pixelforge_id' => $this->pixelforge_id,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images,
            'status' => $this->status,
            'estimate' => Money::format($this->estimated_min_charge_nanos).' – '.Money::format($this->estimated_max_charge_nanos),
            'charge' => $this->charge_nanos !== null ? Money::format($this->charge_nanos) : null,
            'charge_exact' => $this->charge_nanos !== null ? Money::toDecimal($this->charge_nanos) : null,
            'image_url' => $this->status === self::SUCCEEDED ? $this->image_url : null,
            'image_expired' => $this->image_url_expires_at?->isPast() ?? false,
            'error' => $this->error_message,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
