<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShipmentEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'shipment_id',
        'provider',
        'event_id',
        'event_type',
        'tracking_code',
        'status',
        'payload',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'shipment_id' => 'integer',
            'payload' => 'array',
            'received_at' => 'immutable_datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }
}
