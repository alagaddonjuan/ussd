<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiKey extends Model
{
    protected $table = 'api_keys';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'client_id',
        'key_name',
        'api_key',
        'whitelisted_ips',
        'rate_limit_per_min',
        'scopes',
        'last_used_at',
        'last_used_ip',
    ];

    protected function casts(): array
    {
        return [
            'rate_limit_per_min' => 'integer',
            'last_used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function allowsScope(string $scope): bool
    {
        $raw = strtolower(trim((string) ($this->scopes ?? '')));
        if ($raw === '' || $raw === '*' || $raw === 'all') {
            return true;
        }

        $scopes = array_filter(array_map('trim', explode(',', $raw)));

        return in_array(strtolower($scope), $scopes, true);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
}
