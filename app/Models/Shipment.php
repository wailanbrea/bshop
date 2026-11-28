<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shipment extends Model
{
    protected $fillable = [
        'store_id',
        'order_id',
        'customer_id',
        'created_by_user_id',
        'provider',
        'mode',
        'status',
        'easypost_shipment_id',
        'easypost_tracker_id',
        'carrier',
        'service',
        'rate_id',
        'rate_amount',
        'currency',
        'tracking_code',
        'tracking_status',
        'tracker_public_url',
        'label_url',
        'label_format',
        'refund_status',
        'from_address',
        'to_address',
        'parcel',
        'rates_snapshot',
        'notes',
        'purchased_at',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'order_id' => 'integer',
            'customer_id' => 'integer',
            'created_by_user_id' => 'integer',
            'rate_amount' => 'decimal:4',
            'from_address' => 'array',
            'to_address' => 'array',
            'parcel' => 'array',
            'rates_snapshot' => 'array',
            'purchased_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'order_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderByDesc('received_at');
    }
}
