<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsLog extends Model
{
    protected $table = 'sms_logs';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'client_id',
        'scheduled_sms_id',
        'sender_id',
        'sms_type',
        'phone_number',
        'message',
        'message_id',
        'cost',
        'upstream_cost',
        'network_code',
        'status',
        'failure_reason',
        'delivered_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'cost' => 'float',
            'upstream_cost' => 'float',
            'delivered_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
}
