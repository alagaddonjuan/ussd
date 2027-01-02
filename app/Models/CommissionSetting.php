<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommissionSetting extends Model
{
    protected $table = 'commission_settings';

    protected $fillable = [
        'sales_month1_maintenance_pct',
        'sales_recurring_maintenance_pct',
        'sales_ussd_margin_pct',
        'sales_sms_margin_pct',
        'sales_trail_months',
        'sales_post_trail_factor',
        'sales_quarterly_threshold',
        'sales_quarterly_bonus',
        'pm_ussd_margin_pct',
        'pm_maintenance_pct',
        'pm_sms_margin_pct',
        'pm_go_live_bonus',
        'pm_sla_penalty_pct',
        'only_reconciled_ussd',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'sales_month1_maintenance_pct' => 'float',
            'sales_recurring_maintenance_pct' => 'float',
            'sales_ussd_margin_pct' => 'float',
            'sales_sms_margin_pct' => 'float',
            'sales_trail_months' => 'integer',
            'sales_post_trail_factor' => 'float',
            'sales_quarterly_threshold' => 'integer',
            'sales_quarterly_bonus' => 'float',
            'pm_ussd_margin_pct' => 'float',
            'pm_maintenance_pct' => 'float',
            'pm_sms_margin_pct' => 'float',
            'pm_go_live_bonus' => 'float',
            'pm_sla_penalty_pct' => 'float',
            'only_reconciled_ussd' => 'boolean',
        ];
    }

    public static function current(): self
    {
        $row = self::query()->orderBy('id')->first();
        if ($row) {
            return $row;
        }

        return self::create([
            'sales_month1_maintenance_pct' => 10.00,
            'sales_recurring_maintenance_pct' => 3.00,
            'sales_ussd_margin_pct' => 5.00,
            'sales_sms_margin_pct' => 3.00,
            'sales_trail_months' => 12,
            'sales_post_trail_factor' => 100.00,
            'sales_quarterly_threshold' => 3,
            'sales_quarterly_bonus' => 50000.00,
            'pm_ussd_margin_pct' => 4.00,
            'pm_maintenance_pct' => 2.50,
            'pm_sms_margin_pct' => 0.00,
            'pm_go_live_bonus' => 10000.00,
            'pm_sla_penalty_pct' => 25.00,
            'only_reconciled_ussd' => false,
        ]);
    }
}
