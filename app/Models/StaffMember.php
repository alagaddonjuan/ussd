<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StaffMember extends Model
{
    protected $table = 'staff_members';

    public const ROLE_SALES_REP = 'sales_rep';
    public const ROLE_PRODUCT_MANAGER = 'product_manager';

    protected $fillable = [
        'name',
        'email',
        'phone',
        'role',
        'base_salary',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'base_salary' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function isProductManager(): bool
    {
        return $this->role === self::ROLE_PRODUCT_MANAGER;
    }

    public function roleLabel(): string
    {
        return $this->isProductManager() ? 'Product Manager' : 'Sales Representative';
    }

    public function assignedSalesClients(): HasMany
    {
        return $this->hasMany(Client::class, 'sales_rep_id');
    }

    public function assignedPmClients(): HasMany
    {
        return $this->hasMany(Client::class, 'product_manager_id');
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(CommissionPayout::class, 'staff_member_id');
    }
}
