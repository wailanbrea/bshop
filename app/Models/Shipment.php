<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Shipment extends Model
{
    public const DISPATCHED_TRACKING_STATUSES = ['in_transit', 'out_for_delivery', 'delivered', 'available_for_pickup', 'return_to_sender'];

    public function scopeBlocksLabelPurchase(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereIn('status', ['purchased', 'purchasing'])
            ->orWhere(fn (Builder $legacy) => $legacy->where('status', 'voided')->where('refund_status', 'submitted')));
    }

    public function applyTracker(array $tracker): void
    {
        $status = $tracker['status'] ?? null;
        if (is_string($status) && $status !== '' && ! ($this->tracking_status === 'delivered' && $status !== 'delivered')
            && ! (in_array($this->tracking_status, self::DISPATCHED_TRACKING_STATUSES, true) && in_array($status, ['unknown', 'pre_transit'], true))) {
            $this->tracking_status = $status;
        }
        if (! empty($tracker['public_url'])) {
            $this->tracker_public_url = $tracker['public_url'];
        }
        $this->save();
        if ($this->mode === 'production' && $this->order_id && $this->status === 'purchased'
            && in_array($this->tracking_status, self::DISPATCHED_TRACKING_STATUSES, true)) {
            $this->order()->whereNull('shipped_at')->update([
                'shipped_at' => now(),
                'lock_version' => DB::raw('lock_version + 1'),
            ]);
        }
    }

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
        'printed_at',
        'print_count',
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
            'printed_at' => 'immutable_datetime',
            'print_count' => 'integer',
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
