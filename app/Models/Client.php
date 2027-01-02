<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Client extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $table = 'clients';

    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_2fa_enabled',
        'two_fa_secret',
        'ussd_code',
        'token_balance',
        'sender_id',
        'is_admin',
        'account_type',
        'status',
        'pricing_tier_id',
        'sales_rep_id',
        'product_manager_id',
        'go_live_at',
        'low_balance_threshold',
        'low_balance_notified_at',
        'monthly_maintenance_fee',
        'maintenance_enabled',
        'last_maintenance_billed_at',
        'kyc_status',
        'kyc_notes',
        'kyc_document_path',
        'kyc_submitted_at',
        'perfex_client_id',
        'maintenance_reminded_at',
        'password_reset_token',
        'password_reset_expires',
    ];

    protected $hidden = [
        'password',
        'two_fa_secret',
        'password_reset_token',
    ];

    protected function casts(): array
    {
        return [
            'is_2fa_enabled' => 'boolean',
            'is_admin' => 'boolean',
            'maintenance_enabled' => 'boolean',
            'sales_rep_id' => 'integer',
            'product_manager_id' => 'integer',
            'perfex_client_id' => 'integer',
            'token_balance' => 'float',
            'low_balance_threshold' => 'float',
            'monthly_maintenance_fee' => 'float',
            'created_at' => 'datetime',
            'go_live_at' => 'datetime',
            'kyc_submitted_at' => 'datetime',
            'low_balance_notified_at' => 'datetime',
            'last_maintenance_billed_at' => 'datetime',
            'maintenance_reminded_at' => 'datetime',
            'password_reset_expires' => 'datetime',
        ];
    }

    public function getRememberTokenName(): ?string
    {
        return null;
    }

    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    public function isInternalAccount(): bool
    {
        return $this->isAdmin() || in_array((string) ($this->account_type ?? 'client'), ['admin', 'team_member', 'manager'], true);
    }

    public function scopeBillableCustomers(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->where('is_admin', false)->orWhereNull('is_admin'))
            ->where(fn (Builder $q) => $q->whereNull('account_type')->orWhere('account_type', 'client'));
    }

    public function scopeInternalAccounts(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->where('is_admin', true)
                ->orWhereIn('account_type', ['admin', 'team_member', 'manager']);
        });
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function pricingTier(): BelongsTo
    {
        return $this->belongsTo(PricingTier::class, 'pricing_tier_id');
    }

    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'sales_rep_id');
    }

    public function productManager(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'product_manager_id');
    }

    public function maintenancePayments(): HasMany
    {
        return $this->hasMany(MaintenancePayment::class, 'client_id');
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'client_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'client_id');
    }

    public function smsLogs(): HasMany
    {
        return $this->hasMany(SmsLog::class, 'client_id');
    }

    public function scheduledSms(): HasMany
    {
        return $this->hasMany(ScheduledSms::class, 'client_id');
    }

    public function airtimeLogs(): HasMany
    {
        return $this->hasMany(AirtimeLog::class, 'client_id');
    }

    public function ussdLogs(): HasMany
    {
        return $this->hasMany(UssdLog::class, 'client_id');
    }

    public function ussdMenus(): HasMany
    {
        return $this->hasMany(UssdMenu::class, 'client_id');
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class, 'client_id');
    }

    public function teamMemberships(): HasMany
    {
        return $this->hasMany(TeamMember::class, 'client_id');
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(PasskeyCredential::class, 'client_id');
    }

    public function apiRequestLogs(): HasMany
    {
        return $this->hasMany(ApiRequestLog::class, 'client_id');
    }

    public function activeWorkspaceMembership(): ?TeamMember
    {
        if ($this->isAdmin() || ! app()->bound('session')) {
            return null;
        }

        $teamId = (int) session('workspace_team_id', 0);
        if ($teamId <= 0) {
            return null;
        }

        return $this->teamMemberships()
            ->with(['team.owner', 'role'])
            ->where('team_id', $teamId)
            ->where('status', 'active')
            ->first();
    }

    public function workspaceOwner(): self
    {
        $membership = $this->activeWorkspaceMembership();
        if ($membership && $membership->team?->owner && $membership->team->owner->status === 'active') {
            return $membership->team->owner;
        }

        return $this;
    }

    public function workspaceRoleName(): string
    {
        if ($this->isAdmin()) {
            return 'Super Admin';
        }

        $membership = $this->activeWorkspaceMembership();
        if ($membership && $membership->role) {
            return (string) $membership->role->role_name;
        }

        return 'Owner';
    }

    public function hasWorkspacePermission(string $permission): bool
    {
        $role = strtolower(trim($this->workspaceRoleName()));
        if (in_array($role, ['owner', 'super admin', 'admin'], true)) {
            return true;
        }

        return match ($role) {
            'billing manager', 'finance' => in_array($permission, ['reports.view', 'billing.manage', 'services.use'], true),
            'developer' => in_array($permission, ['reports.view', 'ussd.manage', 'keys.manage'], true),
            'viewer' => $permission === 'reports.view',
            default => false,
        };
    }

    public static function defaultCustomerSmsPrice(): float
    {
        $base = (float) config('services.sms.base_cost', 5.80);
        $markup = (float) config('services.sms.markup_percent', 10.0);

        return round($base * (1 + ($markup / 100)), 2);
    }

    /**
     * Resolve effective per-page SMS rate: AT base cost (₦5.80) for Admin direct sends,
     * and tier price (default +10% markup = ₦6.38) for customer accounts.
     */
    public function getEffectiveSmsRate(): float
    {
        if ($this->isAdmin()) {
            return round((float) config('services.sms.base_cost', 5.80), 2);
        }

        return $this->getServicePrice('SMS', self::defaultCustomerSmsPrice());
    }

    public function getServicePrice(string $serviceName, float $default = 1.0): float
    {
        if (! $this->pricing_tier_id) {
            return $default;
        }

        $record = ServicePrice::query()
            ->where('pricing_tier_id', $this->pricing_tier_id)
            ->where('service_name', strtoupper($serviceName))
            ->first();

        return $record ? (float) $record->price : $default;
    }

    /**
     * Resolve the USSD billing multiplier applied to Africa's Talking costs.
     */
    public function getUssdCostMultiplier(): float
    {
        $defaultMultiplier = (float) config('services.ussd.cost_multiplier', 4.0);
        $tierName = strtolower(trim((string) ($this->pricingTier?->tier_name ?? '')));

        if ($tierName === '') {
            return $defaultMultiplier;
        }

        if (str_contains($tierName, 'max') || str_contains($tierName, 'platinum')) {
            return 2.5;
        }

        if (str_contains($tierName, 'premium')) {
            return 2.9;
        }

        if (str_contains($tierName, 'plus') && ! str_contains($tierName, 'basic')) {
            return 3.5;
        }

        return $defaultMultiplier;
    }

    /**
     * Client-facing per-interval USSD rates across Nigerian telco networks.
     *
     * @return array<string, array{label: string, interval: string, rate: float}>
     */
    public function getTelcoUssdRates(): array
    {
        $multiplier = $this->getUssdCostMultiplier();

        return [
            'mtn' => ['label' => 'MTN', 'interval' => '20s', 'rate' => round(7.50 * $multiplier, 2)],
            'airtel' => ['label' => 'Airtel', 'interval' => '20s', 'rate' => round(4.89 * $multiplier, 2)],
            'glo' => ['label' => 'Glo', 'interval' => '120s', 'rate' => round(12.00 * $multiplier, 2)],
            't2' => ['label' => 'T2 (9mobile)', 'interval' => '20s', 'rate' => round(4.50 * $multiplier, 2)],
        ];
    }
}
