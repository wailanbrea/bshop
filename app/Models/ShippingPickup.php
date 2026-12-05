<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShippingPickup extends Model
{
    protected $fillable = [
        'store_id',
        'created_by_user_id',
        'mode',
        'status',
        'easypost_pickup_id',
        'easypost_batch_id',
        'carrier',
        'service',
        'rate_id',
        'rate_amount',
        'currency',
        'confirmation',
        'min_datetime',
        'max_datetime',
        'instructions',
        'is_account_address',
        'address',
        'shipment_ids',
        'pickup_rates',
        'scheduled_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'created_by_user_id' => 'integer',
            'rate_amount' => 'decimal:4',
            'is_account_address' => 'boolean',
            'address' => 'array',
            'shipment_ids' => 'array',
            'pickup_rates' => 'array',
            'min_datetime' => 'immutable_datetime',
            'max_datetime' => 'immutable_datetime',
            'scheduled_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
