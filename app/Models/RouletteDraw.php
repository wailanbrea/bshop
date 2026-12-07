<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RouletteDraw extends Model
{
    protected $fillable = [
        'store_id',
        'created_by_user_id',
        'mode',
        'period_type',
        'period_label',
        'prize_type',
        'prize_title',
        'prize_value',
        'prize_description',
        'winner_type',
        'winner_order_id',
        'winner_customer_id',
        'winner_label',
        'winner_amount',
        'winner_meta',
        'participants_count',
        'participants_snapshot',
        'drawn_at',
    ];

    protected function casts(): array
    {
        return [
            'prize_value' => 'decimal:4',
            'winner_amount' => 'decimal:4',
            'winner_meta' => 'array',
            'participants_count' => 'integer',
            'participants_snapshot' => 'array',
            'drawn_at' => 'immutable_datetime',
        ];
    }
}
