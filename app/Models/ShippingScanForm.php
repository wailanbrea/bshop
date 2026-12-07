<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingScanForm extends Model
{
    protected $fillable = [
        'store_id',
        'created_by_user_id',
        'mode',
        'carrier',
        'easypost_scan_form_id',
        'easypost_batch_id',
        'status',
        'form_url',
        'form_file_type',
        'message',
        'shipment_ids',
        'tracking_codes',
        'shipments_count',
        'address',
    ];

    protected function casts(): array
    {
        return [
            'shipment_ids' => 'array',
            'tracking_codes' => 'array',
            'shipments_count' => 'integer',
            'address' => 'array',
        ];
    }
}
