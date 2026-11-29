<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UssdLog extends Model
{
    protected $table = 'ussd_logs';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'client_id',
        'phone_number',
        'session_id',
        'service_code',
        'session_data',
        'cost',
        'upstream_cost',
        'duration_ms',
        'hops',
        'network_name',
        'status',
        'logged_at',
        'reconciled_at',
        'client_price',
        'final_user_string',
        'gateway_error',
        'last_app_response',
        'hops_trace',
    ];

    protected function casts(): array
    {
        return [
            'cost' => 'float',
            'upstream_cost' => 'float',
            'client_price' => 'float',
            'duration_ms' => 'integer',
            'hops' => 'integer',
            'created_at' => 'datetime',
            'logged_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'hops_trace' => 'array',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public static function effectiveTimestampSql(?string $alias = null): string
    {
        $p = $alias ? "{$alias}." : '';

        return "COALESCE(CASE WHEN {$p}created_at IS NULL THEN {$p}logged_at WHEN {$p}logged_at IS NOT NULL AND {$p}logged_at < {$p}created_at THEN {$p}logged_at ELSE {$p}created_at END, {$p}reconciled_at)";
    }

    public static function effectiveBilledSql(?string $alias = null): string
    {
        $p = $alias ? "{$alias}." : '';

        return "COALESCE(NULLIF({$p}client_price, 0), NULLIF({$p}cost, 0), 0)";
    }

    public static function resolveBilledAmount(mixed $clientPrice, mixed $cost): float
    {
        $cp = (float) ($clientPrice ?? 0);
        if ($cp > 0) {
            return round($cp, 4);
        }

        $c = (float) ($cost ?? 0);

        return $c > 0 ? round($c, 4) : 0.0;
    }

    public static function resolveEffectiveTimestamp(mixed $createdAt, mixed $loggedAt, mixed $reconciledAt = null): ?Carbon
    {
        $c = self::parseTimestamp($createdAt);
        $l = self::parseTimestamp($loggedAt);

        if ($c === null) {
            return $l ?? self::parseTimestamp($reconciledAt);
        }

        if ($l !== null && $l->lt($c)) {
            return $l;
        }

        return $c;
    }

    protected static function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy();
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    public function effectiveTimestamp(): ?Carbon
    {
        return static::resolveEffectiveTimestamp($this->created_at, $this->logged_at, $this->reconciled_at);
    }

    public function isReconciled(): bool
    {
        return $this->reconciled_at !== null || (float) ($this->upstream_cost ?? 0) > 0;
    }

    public function effectiveBilled(): float
    {
        return round(static::resolveBilledAmount($this->client_price, $this->cost), 2);
    }

    public function margin(): float
    {
        return round($this->effectiveBilled() - (float) ($this->upstream_cost ?? 0), 2);
    }

    /**
     * Return recorded step-by-step hop entries, or synthesize a fallback trace for legacy/event-only logs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function normalizedHopsTrace(): array
    {
        if (is_array($this->hops_trace) && ! empty($this->hops_trace)) {
            return array_values($this->hops_trace);
        }

        $startTime = optional($this->effectiveTimestamp())->format('M d, Y g:i A') ?: '—';
        $rawPath = trim((string) ($this->final_user_string ?? $this->session_data ?? ''));
        $segments = ($rawPath === '' || $rawPath === 'Main Menu' || $rawPath === 'Session Event' || $rawPath === 'Verified via AT CSV')
            ? []
            : explode('*', $rawPath);

        $totalHops = max(1, (int) ($this->hops ?? 1));
        $trace = [];

        if (! empty($segments)) {
            $trace[] = [
                'hop' => 1,
                'display_time' => $startTime,
                'input' => 'Dialed '.($this->service_code ?: 'USSD'),
                'app_response' => 'Main Menu screen presented',
                'error_message' => null,
                'status' => 'Success',
            ];

            $cumulative = [];
            foreach ($segments as $idx => $seg) {
                $cumulative[] = $seg;
                $isLast = $idx === array_key_last($segments);
                $trace[] = [
                    'hop' => $idx + 2,
                    'display_time' => $startTime,
                    'input' => implode('*', $cumulative),
                    'app_response' => $isLast && $this->last_app_response ? $this->last_app_response : 'Menu step processed',
                    'error_message' => $isLast ? ($this->gateway_error ?: null) : null,
                    'status' => $isLast ? ($this->status ?: 'Success') : 'Success',
                ];
            }

            return $trace;
        }

        for ($h = 1; $h <= $totalHops; $h++) {
            $isLast = $h === $totalHops;
            $trace[] = [
                'hop' => $h,
                'display_time' => $startTime,
                'input' => $h === 1 ? 'Dialed '.($this->service_code ?: 'USSD') : "Step {$h}",
                'app_response' => $isLast && $this->last_app_response ? $this->last_app_response : ($this->session_data ?: '—'),
                'error_message' => $isLast ? ($this->gateway_error ?: null) : null,
                'status' => $isLast ? ($this->status ?: 'Success') : 'Success',
            ];
        }

        return $trace;
    }
}
