<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasskeyCredential extends Model
{
    protected $table = 'passkey_credentials';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'client_id',
        'credential_hash',
        'credential_id',
        'public_key_pem',
        'cose_alg',
        'sign_count',
        'transports',
        'device_name',
        'last_used_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'cose_alg' => 'integer',
            'sign_count' => 'integer',
            'transports' => 'array',
            'last_used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
}
