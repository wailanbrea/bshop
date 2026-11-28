<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class ShippingSetting extends Model
{
    protected $fillable = [
        'store_id',
        'provider',
        'mode',
        'test_api_key_encrypted',
        'production_api_key_encrypted',
        'webhook_secret_encrypted',
        'label_format',
        'label_size',
        'default_from_address',
        'package_presets',
    ];

    protected $hidden = [
        'test_api_key_encrypted',
        'production_api_key_encrypted',
        'webhook_secret_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'default_from_address' => 'array',
            'package_presets' => 'array',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function activeApiKey(): ?string
    {
        $encrypted = $this->mode === 'production'
            ? $this->production_api_key_encrypted
            : $this->test_api_key_encrypted;

        if (! is_string($encrypted) || trim($encrypted) === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (\Throwable) {
            return null;
        }
    }

    public function webhookSecret(): ?string
    {
        if (! is_string($this->webhook_secret_encrypted) || trim($this->webhook_secret_encrypted) === '') {
            return null;
        }

        try {
            return Crypt::decryptString($this->webhook_secret_encrypted);
        } catch (\Throwable) {
            return null;
        }
    }
}
