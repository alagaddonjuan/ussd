<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScheduledSms extends Model
{
    protected $table = 'scheduled_sms';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'client_id',
        'created_by',
        'sender_id',
        'sms_type',
        'recipients_json',
        'recipient_count',
        'message',
        'unit_cost',
        'reserved_cost',
        'timezone',
        'scheduled_at',
        'status',
        'sent_count',
        'failed_count',
        'error_summary',
        'dispatched_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'recipients_json' => 'array',
            'recipient_count' => 'integer',
            'unit_cost' => 'float',
            'reserved_cost' => 'float',
            'scheduled_at' => 'datetime',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'dispatched_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'created_by');
    }

    public function smsLogs(): HasMany
    {
        return $this->hasMany(SmsLog::class, 'scheduled_sms_id');
    }
}
