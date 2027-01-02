<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionPayout extends Model
{
    protected $table = 'commission_payouts';

    protected $fillable = [
        'period_month',
        'staff_member_id',
        'role',
        'staff_name',
        'base_salary',
        'maintenance_commission',
        'ussd_commission',
        'sms_commission',
        'bonus_amount',
        'sla_deduction',
        'total_payout',
        'active_clients_count',
        'q4_retained_profit',
        'status',
        'calculation_snapshot',
        'reference_note',
        'approved_by',
        'approved_at',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'base_salary' => 'float',
            'maintenance_commission' => 'float',
            'ussd_commission' => 'float',
            'sms_commission' => 'float',
            'bonus_amount' => 'float',
            'sla_deduction' => 'float',
            'total_payout' => 'float',
            'active_clients_count' => 'integer',
            'q4_retained_profit' => 'float',
            'calculation_snapshot' => 'array',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'staff_member_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'approved_by');
    }
}
