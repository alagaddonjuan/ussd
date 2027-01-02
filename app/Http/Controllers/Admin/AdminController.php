<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AnnouncementMail;
use App\Models\AdminAuditLog;
use App\Models\AirtimeLog;
use App\Models\Client;
use App\Models\CommissionPayout;
use App\Models\CommissionSetting;
use App\Models\MaintenancePayment;
use App\Models\PricingTier;
use App\Models\ScheduledSms;
use App\Models\ServicePrice;
use App\Models\SmsLog;
use App\Models\StaffMember;
use App\Models\Transaction;
use App\Models\UssdLog;
use App\Models\UssdMenu;
use App\Models\UssdPricing;
use App\Models\WebhookLog;
use App\Services\AfricasTalkingService;
use App\Services\CommissionService;
use App\Services\MaintenanceBillingService;
use App\Services\MonthlyUssdReportService;
use App\Services\PerfexCrmService;
use App\Services\RexpayService;
use App\Services\SmsDispatchService;
use App\Services\UssdEngineService;
use App\Services\UssdReconciliationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    public function dashboard(): View
    {
        $totalClients = Client::billableCustomers()->count();
        $totalSms = SmsLog::query()->count();
        $totalUssd = UssdLog::query()->count();
        $totalRevenue = (float) Transaction::query()
            ->whereIn(DB::raw('LOWER(status)'), ['success'])
            ->where('type', 'credit')
            ->sum('amount');

        $ussdClientRevenue = (float) UssdLog::query()->sum('client_price');
        $ussdUpstreamCost = (float) UssdLog::query()->sum('upstream_cost');
        $ussdNetMargin = round($ussdClientRevenue - $ussdUpstreamCost, 2);
        $activeMaintenanceMrr = (float) Client::billableCustomers()
            ->where('status', 'active')
            ->where('maintenance_enabled', true)
            ->sum('monthly_maintenance_fee');
        $pendingKycCount = Client::billableCustomers()
            ->where('kyc_status', '!=', 'approved')
            ->count();
        $recentWebhookErrors = WebhookLog::query()
            ->whereNotIn('outcome', ['ok', 'Success', 'charge.success', 'reconciled', 'replayed:ok', 'replayed:reconciled'])
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $labels = [];
        $ussdSeries = [];
        $smsSeries = [];
        $start = Carbon::today()->subDays(6);

        $ussdCounts = UssdLog::query()
            ->where('created_at', '>=', $start)
            ->get(['created_at'])
            ->groupBy(fn ($row) => Carbon::parse($row->created_at)->format('Y-m-d'))
            ->map->count();

        $smsCounts = SmsLog::query()
            ->where('created_at', '>=', $start)
            ->get(['created_at'])
            ->groupBy(fn ($row) => Carbon::parse($row->created_at)->format('Y-m-d'))
            ->map->count();

        for ($i = 6; $i >= 0; $i--) {
            $day = Carbon::today()->subDays($i);
            $key = $day->format('Y-m-d');
            $labels[] = $day->format('M d');
            $ussdSeries[] = (int) ($ussdCounts[$key] ?? 0);
            $smsSeries[] = (int) ($smsCounts[$key] ?? 0);
        }

        $recentTransactions = Transaction::query()
            ->with('client')
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        $rexpayHealth = Cache::get('admin.rexpay_health_status');

        return view('admin.dashboard', compact(
            'totalClients',
            'totalSms',
            'totalUssd',
            'totalRevenue',
            'ussdClientRevenue',
            'ussdUpstreamCost',
            'ussdNetMargin',
            'activeMaintenanceMrr',
            'pendingKycCount',
            'recentWebhookErrors',
            'labels',
            'ussdSeries',
            'smsSeries',
            'recentTransactions',
            'rexpayHealth'
        ));
    }

    public function rexpayHealth(RexpayService $rexpay): JsonResponse
    {
        $health = $rexpay->healthCheck();
        Cache::put('admin.rexpay_health_status', $health, now()->addMinutes(5));

        return response()->json($health);
    }

    public function clients(Request $request, PerfexCrmService $perfex): View
    {
        $search = trim((string) $request->query('q', ''));
        $view = (string) $request->query('view', 'customers');
        if (! in_array($view, ['customers', 'staff', 'all'], true)) {
            $view = 'customers';
        }

        $clients = Client::query()
            ->with(['pricingTier', 'salesRep', 'productManager'])
            ->when($view === 'customers', fn ($q) => $q->billableCustomers())
            ->when($view === 'staff', fn ($q) => $q->internalAccounts())
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('ussd_code', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('id')
            ->paginate(20);

        $customerCount = Client::billableCustomers()->count();
        $staffCount = Client::internalAccounts()->count();
        $allCount = Client::query()->count();

        $tiers = PricingTier::query()->orderBy('tier_name')->get();
        $staffMembers = Schema::hasTable('staff_members')
            ? StaffMember::query()->where('is_active', true)->orderBy('name')->get()
            : collect();
        $perfexConfigured = $perfex->isConfigured();
        $perfexUrl = rtrim((string) config('services.perfex.url'), '/');

        return view('admin.clients', compact(
            'clients',
            'tiers',
            'staffMembers',
            'search',
            'view',
            'customerCount',
            'staffCount',
            'allCount',
            'perfexConfigured',
            'perfexUrl'
        ));
    }

    public function toggleAdminAccess(Request $request, Client $client): RedirectResponse
    {
        if ((int) $client->id === (int) $request->user()?->id) {
            return back()->withErrors(['client' => 'You cannot revoke Admin access from your own active session.']);
        }

        $makeAdmin = ! $client->isAdmin();
        $client->update([
            'is_admin' => $makeAdmin,
            'account_type' => $makeAdmin ? 'admin' : 'team_member',
            'maintenance_enabled' => false,
            'monthly_maintenance_fee' => 0,
            'kyc_status' => 'approved',
        ]);

        $actionLabel = $makeAdmin ? 'Granted USSD Admin Portal access' : 'Converted back to Scoped Team Member (non-admin)';
        $this->recordAudit($request, 'client.admin_toggled', "{$actionLabel} for {$client->name} ({$client->email})", $client->id);

        return back()->with('status', "{$actionLabel} for {$client->name}.");
    }

    public function perfexInvoices(Request $request, PerfexCrmService $perfex): JsonResponse
    {
        $clientId = $request->query('perfex_client_id') ? (int) $request->query('perfex_client_id') : null;
        $invoicesRes = $perfex->fetchInvoices($clientId);
        $customersRes = $perfex->fetchCustomers();

        return response()->json([
            'ok' => $invoicesRes['ok'] || $customersRes['ok'],
            'invoices_ok' => $invoicesRes['ok'],
            'invoices' => $invoicesRes['invoices'],
            'invoices_message' => $invoicesRes['message'],
            'customers_ok' => $customersRes['ok'],
            'customers' => array_slice($customersRes['customers'], 0, 50),
            'customers_message' => $customersRes['message'],
        ]);
    }

    public function destroyClient(Request $request, Client $client): RedirectResponse
    {
        if ($client->isAdmin() || (int) $client->id === (int) $request->user()?->id) {
            return back()->withErrors(['client' => 'Admin and active session accounts cannot be deleted.']);
        }

        $label = "{$client->name} ({$client->email})";
        try {
            $this->deleteSingleClient($client);
        } catch (\Throwable $e) {
            Log::error('Admin single client delete failed', [
                'client_id' => $client->id,
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors(['client' => "Could not delete {$label}: {$e->getMessage()}"]);
        }

        $this->recordAudit($request, 'client.deleted', "Deleted client {$label}");

        return back()->with('status', "Deleted client {$label} and all associated records.");
    }

    public function bulkDestroyClients(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_ids' => ['required', 'array', 'min:1'],
            'client_ids.*' => ['integer', 'exists:clients,id'],
        ]);

        $actorId = (int) $request->user()?->id;
        $targets = Client::query()
            ->whereIn('id', $data['client_ids'])
            ->where('id', '!=', $actorId)
            ->where(fn ($q) => $q->where('is_admin', false)->orWhereNull('is_admin'))
            ->get();

        if ($targets->isEmpty()) {
            return back()->withErrors(['client' => 'No deletable non-admin clients were selected.']);
        }

        $deletedNames = [];
        try {
            foreach ($targets as $target) {
                $this->deleteSingleClient($target);
                $deletedNames[] = $target->name;
            }
        } catch (\Throwable $e) {
            Log::error('Admin bulk client delete failed', [
                'client_ids' => $data['client_ids'],
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors(['client' => 'Bulk delete stopped due to database error: '.$e->getMessage()]);
        }

        $this->recordAudit(
            $request,
            'client.bulk_deleted',
            'Bulk deleted '.count($deletedNames).' client(s): '.implode(', ', array_slice($deletedNames, 0, 15))
        );

        return back()->with('status', 'Deleted '.count($deletedNames).' selected test client(s) successfully.');
    }

    protected function deleteSingleClient(Client $client): void
    {
        if ($client->kyc_document_path) {
            try {
                if (Storage::disk('local')->exists($client->kyc_document_path)) {
                    Storage::disk('local')->delete($client->kyc_document_path);
                }
            } catch (\Throwable) {
            }
        }

        DB::transaction(function () use ($client): void {
            $clientId = (int) $client->id;

            if (Schema::hasTable('admin_audit_logs')) {
                DB::table('admin_audit_logs')->where('actor_id', $clientId)->update(['actor_id' => null]);
                DB::table('admin_audit_logs')->where('target_client_id', $clientId)->update(['target_client_id' => null]);
            }

            if (Schema::hasTable('ussd_menu_versions')) {
                DB::table('ussd_menu_versions')->where('created_by', $clientId)->update(['created_by' => null]);
            }

            if (Schema::hasTable('ussd_menus')) {
                $menuIds = DB::table('ussd_menus')->where('client_id', $clientId)->pluck('id')->all();
                UssdMenu::deleteWithRelations($menuIds);
            }

            if (Schema::hasTable('teams')) {
                $teamIds = DB::table('teams')->where('client_id', $clientId)->pluck('id')->all();
                if (Schema::hasTable('team_members')) {
                    if ($teamIds !== []) {
                        DB::table('team_members')->whereIn('team_id', $teamIds)->delete();
                    }
                    DB::table('team_members')->where('client_id', $clientId)->delete();
                }
                DB::table('teams')->where('client_id', $clientId)->delete();
            } elseif (Schema::hasTable('team_members')) {
                DB::table('team_members')->where('client_id', $clientId)->delete();
            }

            foreach (['api_request_logs', 'api_keys', 'ussd_logs', 'sms_logs', 'airtime_logs', 'maintenance_payments', 'transactions', 'passkey_credentials'] as $childTable) {
                if (Schema::hasTable($childTable)) {
                    DB::table($childTable)->where('client_id', $clientId)->delete();
                }
            }

            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', Client::class)
                    ->where('tokenable_id', $clientId)
                    ->delete();
            }

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $clientId)->delete();
            }

            $client->delete();
        });
    }

    public function updateClient(Request $request, Client $client): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:pending,active,suspended'],
            'ussd_code' => ['nullable', 'string', 'max:255', 'unique:clients,ussd_code,'.$client->id],
            'sender_id' => ['nullable', 'string', 'max:255'],
            'pricing_tier_id' => ['nullable', 'integer', 'exists:pricing_tiers,id'],
            'is_admin' => ['nullable', 'boolean'],
            'monthly_maintenance_fee' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'maintenance_enabled' => ['nullable', 'boolean'],
            'kyc_status' => ['nullable', 'in:unverified,pending,approved,rejected'],
            'kyc_notes' => ['nullable', 'string', 'max:1000'],
            'perfex_client_id' => ['nullable', 'integer', 'min:1'],
            'sales_rep_id' => ['nullable', 'integer', 'exists:staff_members,id'],
            'product_manager_id' => ['nullable', 'integer', 'exists:staff_members,id'],
            'go_live_at' => ['nullable', 'date'],
        ]);

        $updates = [
            'status' => $data['status'],
            'ussd_code' => array_key_exists('ussd_code', $data) ? ($data['ussd_code'] ?: null) : $client->ussd_code,
            'sender_id' => array_key_exists('sender_id', $data) ? ($data['sender_id'] ?: null) : $client->sender_id,
            'pricing_tier_id' => array_key_exists('pricing_tier_id', $data) ? ($data['pricing_tier_id'] ?: null) : $client->pricing_tier_id,
            'is_admin' => (bool) ($data['is_admin'] ?? $client->is_admin),
        ];

        if (array_key_exists('sales_rep_id', $data)) {
            $updates['sales_rep_id'] = $data['sales_rep_id'] ?: null;
        }
        if (array_key_exists('product_manager_id', $data)) {
            $updates['product_manager_id'] = $data['product_manager_id'] ?: null;
        }
        if (array_key_exists('go_live_at', $data)) {
            $updates['go_live_at'] = $data['go_live_at'] ? Carbon::parse((string) $data['go_live_at']) : null;
        }

        if (array_key_exists('monthly_maintenance_fee', $data) && $data['monthly_maintenance_fee'] !== null) {
            $updates['monthly_maintenance_fee'] = round((float) $data['monthly_maintenance_fee'], 2);
        }
        if ($request->has('maintenance_enabled_present')) {
            $updates['maintenance_enabled'] = (bool) ($data['maintenance_enabled'] ?? false);
        } elseif (array_key_exists('maintenance_enabled', $data)) {
            $updates['maintenance_enabled'] = (bool) $data['maintenance_enabled'];
        }
        if (! empty($data['kyc_status'])) {
            $updates['kyc_status'] = $data['kyc_status'];
        }
        if (array_key_exists('kyc_notes', $data)) {
            $updates['kyc_notes'] = $data['kyc_notes'];
        }
        if (array_key_exists('perfex_client_id', $data)) {
            $updates['perfex_client_id'] = $data['perfex_client_id'] ?: null;
        }

        $client->update($updates);
        $this->recordAudit($request, 'client.updated', "Updated {$client->name} (status={$updates['status']}, code=".($updates['ussd_code'] ?? 'none').')', $client->id);

        return back()->with('status', "Updated configuration for {$client->name}.");
    }

    public function downloadKyc(Client $client): BinaryFileResponse|RedirectResponse
    {
        if (! $client->kyc_document_path || ! Storage::disk('local')->exists($client->kyc_document_path)) {
            return back()->withErrors(['kyc' => "No KYC document file found for {$client->name}."]);
        }

        return response()->download(Storage::disk('local')->path($client->kyc_document_path));
    }

    public function pushPerfexInvoice(Request $request, Client $client, PerfexCrmService $perfex): RedirectResponse
    {
        $fee = round((float) ($client->monthly_maintenance_fee ?? 159500), 2);
        $result = $perfex->pushInvoice(
            $client,
            $fee,
            'Monthly Maintenance',
            null,
            'USSD Monthly Maintenance Fee ('.now()->format('M Y').')'
        );

        $this->recordAudit($request, 'perfex.invoice_sync', "{$client->name}: {$result['message']}", $client->id);

        if (! $result['ok']) {
            return back()->withErrors(['perfex' => $result['message']]);
        }

        return back()->with('status', $result['message']);
    }

    public function syncPerfexPaidInvoices(Request $request, PerfexCrmService $perfex): RedirectResponse
    {
        $client = null;
        if ($request->filled('client_id')) {
            $client = Client::query()->find((int) $request->input('client_id'));
        }

        $res = $perfex->syncPaidInvoicesAndReactivate($client);
        if (! $res['ok']) {
            return back()->withErrors(['perfex' => $res['message']]);
        }

        return back()->with('status', $res['message']);
    }

    public function chargeMaintenance(Request $request, MaintenanceBillingService $billing): RedirectResponse
    {
        $summary = $billing->billDueClients(
            $request->boolean('force'),
            $request->boolean('suspend')
        );

        $this->recordAudit(
            $request,
            'maintenance.billed',
            "Maintenance run: billed={$summary['billed']}, insufficient={$summary['insufficient']}, skipped={$summary['skipped']}, collected=₦{$summary['total_collected']}"
        );

        return back()->with('status', "Maintenance billing run complete: {$summary['billed']} billed (₦".number_format($summary['total_collected'], 2)."), {$summary['insufficient']} insufficient, {$summary['skipped']} skipped.");
    }

    public function manualTransaction(Request $request, Client $client): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:credit,debit,opening_credit,opening_debit'],
            'amount' => ['required', 'numeric', 'min:1', 'max:10000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $type = $data['type'];
        $isSilentAdjustment = in_array($type, ['opening_credit', 'opening_debit'], true);

        $ok = DB::transaction(function () use ($client, $type, $amount, $data, $isSilentAdjustment): bool {
            $locked = Client::query()->whereKey($client->id)->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            if ($type === 'debit' && (float) $locked->token_balance < $amount) {
                return false;
            }

            if (in_array($type, ['credit', 'opening_credit'], true)) {
                $locked->increment('token_balance', $amount);
            } else {
                $locked->decrement('token_balance', $amount);
            }

            if (! $isSilentAdjustment) {
                Transaction::create([
                    'client_id' => $locked->id,
                    'type' => $type,
                    'reference' => 'admin_'.$type.'_'.now()->timestamp.'_'.random_int(100, 999),
                    'amount' => $amount,
                    'tokens_purchased' => $type === 'credit' ? (int) round($amount) : 0,
                    'status' => 'success',
                    'gateway' => $type === 'credit' ? 'admin_manual' : 'admin_debit',
                    'notes' => $data['notes'] ?? null,
                    'created_at' => now(),
                ]);
            }

            return true;
        });

        if (! $ok) {
            return back()->withErrors(['amount' => 'Insufficient balance for manual debit.']);
        }

        $client->refresh();
        if ($isSilentAdjustment) {
            $sign = $type === 'opening_credit' ? '+' : '-';
            $noteSuffix = ! empty($data['notes']) ? " ({$data['notes']})" : '';
            $this->recordAudit(
                $request,
                'client.opening_balance',
                "Silent balance adjustment {$sign}₦".number_format($amount, 2)." for {$client->name}{$noteSuffix}; remaining balance now ₦".number_format((float) $client->token_balance, 2),
                $client->id
            );

            return back()->with('status', "Opening balance adjustment ({$sign}₦".number_format($amount, 2).") applied silently to {$client->name} without adding a top-up record. Remaining balance: ₦".number_format((float) $client->token_balance, 2).'.');
        }

        $this->recordAudit($request, 'client.wallet_'.$type, "Manual {$type} of ₦{$amount} for {$client->name}", $client->id);

        return back()->with('status', "Manual {$type} of ₦{$amount} applied to {$client->name}.");
    }

    public function pricingTiers(): View
    {
        $tiers = PricingTier::query()->with('servicePrices')->withCount('clients')->orderBy('id')->get();
        $telcoRates = UssdPricing::query()->orderBy('network_name')->get();
        $baseSmsCost = round((float) config('services.sms.base_cost', 5.80), 2);
        $smsMarkupPercent = round((float) config('services.sms.markup_percent', 10.0), 2);
        $regularizedSmsPrice = Client::defaultCustomerSmsPrice();

        return view('admin.pricing-tiers', compact(
            'tiers',
            'telcoRates',
            'baseSmsCost',
            'smsMarkupPercent',
            'regularizedSmsPrice'
        ));
    }

    public function regularizeSmsPricing(Request $request): RedirectResponse
    {
        $baseCost = round((float) config('services.sms.base_cost', 5.80), 2);
        $markupPercent = round((float) config('services.sms.markup_percent', 10.0), 2);
        $regularizedPrice = Client::defaultCustomerSmsPrice();
        $tiers = PricingTier::query()->get();

        DB::transaction(function () use ($tiers, $regularizedPrice): void {
            foreach ($tiers as $tier) {
                ServicePrice::updateOrCreate(
                    ['pricing_tier_id' => $tier->id, 'service_name' => 'SMS'],
                    ['price' => $regularizedPrice]
                );
            }
        });

        $this->recordAudit(
            $request,
            'pricing.sms_regularized',
            sprintf(
                'Regularized SMS price to ₦%.2f (AT Base ₦%.2f + %.0f%% markup) across %d tier(s).',
                $regularizedPrice,
                $baseCost,
                $markupPercent,
                $tiers->count()
            )
        );

        return back()->with('status', sprintf(
            'All %d customer tier(s) regularized to ₦%s/page (Base ₦%s + %.0f%% markup). Admin direct sends stay ₦%s.',
            $tiers->count(),
            number_format($regularizedPrice, 2),
            number_format($baseCost, 2),
            $markupPercent,
            number_format($baseCost, 2)
        ));
    }

    public function storeTier(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tier_name' => ['required', 'string', 'max:255', 'unique:pricing_tiers,tier_name'],
            'description' => ['nullable', 'string', 'max:500'],
            'sms_price' => ['required', 'numeric', 'min:0'],
            'ussd_price' => ['required', 'numeric', 'min:0'],
            'airtime_price' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($data): void {
            $tier = PricingTier::create([
                'tier_name' => $data['tier_name'],
                'description' => $data['description'] ?? null,
            ]);

            ServicePrice::insert([
                ['pricing_tier_id' => $tier->id, 'service_name' => 'SMS', 'price' => $data['sms_price']],
                ['pricing_tier_id' => $tier->id, 'service_name' => 'USSD', 'price' => $data['ussd_price']],
                ['pricing_tier_id' => $tier->id, 'service_name' => 'AIRTIME', 'price' => $data['airtime_price']],
            ]);
        });

        return back()->with('status', "Pricing tier \"{$data['tier_name']}\" created.");
    }

    public function updateTierPrices(Request $request, PricingTier $tier): RedirectResponse
    {
        $data = $request->validate([
            'sms_price' => ['required', 'numeric', 'min:0'],
            'ussd_price' => ['required', 'numeric', 'min:0'],
            'airtime_price' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($tier, $data): void {
            foreach (['SMS' => $data['sms_price'], 'USSD' => $data['ussd_price'], 'AIRTIME' => $data['airtime_price']] as $service => $price) {
                ServicePrice::updateOrCreate(
                    ['pricing_tier_id' => $tier->id, 'service_name' => $service],
                    ['price' => $price]
                );
            }
        });

        return back()->with('status', "Updated service prices for {$tier->tier_name}.");
    }

    public function destroyTier(PricingTier $tier): RedirectResponse
    {
        if ($tier->clients()->exists()) {
            return back()->withErrors(['tier' => 'Cannot delete tier while clients are assigned to it.']);
        }

        $tier->delete();

        return back()->with('status', "Deleted pricing tier \"{$tier->tier_name}\".");
    }

    public function storeTelcoRate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'network_code' => ['required', 'string', 'max:50'],
            'network_name' => ['required', 'string', 'max:255'],
            'tokens_per_interval' => ['required', 'integer', 'min:0'],
        ]);

        UssdPricing::updateOrCreate(
            ['network_code' => $data['network_code']],
            [
                'network_name' => $data['network_name'],
                'tokens_per_interval' => $data['tokens_per_interval'],
            ]
        );

        return back()->with('status', "Saved telco USSD rate for {$data['network_name']}.");
    }

    public function logs(Request $request, UssdEngineService $engine): View
    {
        $data = $this->buildLogsData($request, $engine);

        return view('admin.logs', $data);
    }

    public function liveLogs(Request $request, UssdEngineService $engine): JsonResponse|RedirectResponse
    {
        if (! $request->ajax() && ! $request->wantsJson()) {
            return redirect()->route('admin.logs', $request->query());
        }

        $data = $this->buildLogsData($request, $engine);
        $html = view('admin.partials._logs-table', $data)->render();
        $summary = $data['ussdSummary'];

        return response()->json([
            'html' => $html,
            'summary' => [
                'total_sessions' => number_format($summary['total_sessions']),
                'total_billed' => '₦'.number_format($summary['total_billed'], 2),
                'total_upstream' => '₦'.number_format($summary['total_upstream'], 2),
                'total_margin' => '₦'.number_format($summary['total_margin'], 2),
                'unreconciled_count' => number_format($summary['unreconciled_count']),
                'zero_cost_count' => number_format($summary['zero_cost_count']),
                'failed_count' => number_format($summary['failed_count']),
                'webhook_failures' => number_format($summary['webhook_failures']),
            ],
            'counts' => $data['tabCounts'],
            'updated_at' => now()->format('H:i:s'),
        ]);
    }

    public function atBalance(AfricasTalkingService $at): JsonResponse
    {
        return response()->json($at->getApplicationBalance());
    }

    public function ussdLogDetails(UssdLog $ussdLog): JsonResponse
    {
        $ussdLog->load('client');
        $billed = $ussdLog->effectiveBilled();
        $upstream = (float) ($ussdLog->upstream_cost ?? 0);

        return response()->json([
            'id' => $ussdLog->id,
            'is_admin' => true,
            'client_name' => $ussdLog->client?->name ?? 'N/A',
            'date' => optional($ussdLog->effectiveTimestamp())->format('F j, Y g:i A') ?: '—',
            'service_code' => $ussdLog->service_code ?: '—',
            'phone_number' => $ussdLog->phone_number ?: '—',
            'carrier' => $ussdLog->network_name ?: '—',
            'hops' => (int) ($ussdLog->hops ?? 1),
            'duration' => $ussdLog->duration_ms !== null ? round($ussdLog->duration_ms / 1000).'s' : '—',
            'status' => $ussdLog->status ?: 'Success',
            'session_id' => $ussdLog->session_id ?: '—',
            'billed' => '₦'.number_format($billed, 2),
            'upstream' => '₦'.number_format($upstream, 2),
            'margin' => '₦'.number_format($ussdLog->margin(), 2),
            'reconciled' => $ussdLog->isReconciled(),
            'gateway_error' => $ussdLog->gateway_error ?: 'None',
            'hops_trace' => $ussdLog->normalizedHopsTrace(),
        ]);
    }

    public function reconcileAtCsv(Request $request, UssdReconciliationService $reconciler): RedirectResponse
    {
        $data = $request->validate([
            'csv_file' => ['nullable', 'file', 'mimes:csv,txt', 'max:20480'],
            'csv_text' => ['nullable', 'string', 'max:5000000'],
            'preview_token' => ['nullable', 'string', 'max:80'],
            'use_estimated_cost' => ['nullable', 'boolean'],
            'reprocess_zero' => ['nullable', 'boolean'],
            'action' => ['required', 'in:preview,apply'],
        ]);

        $raw = '';
        if ($request->hasFile('csv_file')) {
            $raw = (string) file_get_contents($request->file('csv_file')->getRealPath());
        } elseif (! empty($data['preview_token']) && preg_match('/^[A-Za-z0-9_-]{12,64}$/', (string) $data['preview_token'])) {
            $tokenPath = 'reconcile_tmp/'.$data['preview_token'].'.csv';
            if (Storage::disk('local')->exists($tokenPath)) {
                $raw = (string) Storage::disk('local')->get($tokenPath);
            }
        }

        if ($raw === '' && ! empty($data['csv_text'])) {
            $raw = (string) $data['csv_text'];
        }

        if (trim($raw) === '') {
            return redirect()->route('admin.logs', ['tab' => 'reconcile'])
                ->withErrors(['reconcile' => 'Upload an Africa\'s Talking CSV export or paste session rows to verify.']);
        }

        $parsedRows = $reconciler->parseInput($raw);
        if (empty($parsedRows)) {
            return redirect()->route('admin.logs', ['tab' => 'reconcile'])
                ->withErrors(['reconcile' => 'Could not detect any valid USSD session rows in the input.']);
        }

        $options = [
            'use_estimated_cost' => $request->boolean('use_estimated_cost'),
            'reprocess_zero' => $request->boolean('reprocess_zero'),
        ];

        if ($data['action'] === 'apply') {
            $summary = $reconciler->apply($parsedRows, $options);
            if (! empty($data['preview_token']) && preg_match('/^[A-Za-z0-9_-]{12,64}$/', (string) $data['preview_token'])) {
                Storage::disk('local')->delete('reconcile_tmp/'.$data['preview_token'].'.csv');
            }
            $this->recordAudit(
                $request,
                'ussd.reconcile_csv',
                "AT CSV reconciliation: created={$summary['created']}, updated={$summary['updated']}, skipped={$summary['skipped']}, missing_cost={$summary['missing_cost']}, charged=₦{$summary['total_delta_charged']}"
            );

            $missingNotice = $summary['missing_cost'] > 0
                ? " ({$summary['missing_cost']} row(s) had blank Cost and were left unbilled/unreconciled — provide Cost values or enable 'Fill blank Cost using Estimated AT Rate'.)"
                : '';

            return redirect()->route('admin.logs', ['tab' => 'ussd'])
                ->with('status', "Africa's Talking verification applied: {$summary['created']} missing session(s) backfilled, {$summary['updated']} session(s) reconciled, ₦".number_format($summary['total_delta_charged'], 2)." net billed.{$missingNotice}");
        }

        // Purge stale preview tmp files (>2h old) and persist full CSV under a token so preview->apply works even for multi-MB exports
        try {
            foreach (Storage::disk('local')->files('reconcile_tmp') as $tmpFile) {
                if (Storage::disk('local')->lastModified($tmpFile) < now()->subHours(2)->timestamp) {
                    Storage::disk('local')->delete($tmpFile);
                }
            }
        } catch (\Throwable) {
        }

        $previewToken = bin2hex(random_bytes(16));
        Storage::disk('local')->put("reconcile_tmp/{$previewToken}.csv", $raw);

        $analysis = $reconciler->analyze($parsedRows, $options);
        $maxPreviewRows = 250;
        $slicedItems = array_slice($analysis['items'], 0, $maxPreviewRows);

        $previewItems = array_map(function (array $item) {
            return [
                'at' => $item['at'],
                'client_name' => $item['client']?->name ?? 'Unknown Client',
                'multiplier' => $item['client']?->getUssdCostMultiplier(),
                'log_id' => $item['log']?->id,
                'log_session_id' => $item['log']?->session_id,
                'state' => $item['state'],
                'expected_billed' => $item['expected_billed'],
                'local_upstream' => $item['local_upstream'],
                'local_billed' => $item['local_billed'],
                'delta' => $item['delta'],
            ];
        }, $slicedItems);

        return redirect()->route('admin.logs', ['tab' => 'reconcile'])
            ->with('at_reconcile_preview', [
                'totals' => $analysis['totals'],
                'items' => $previewItems,
                'total_item_count' => count($analysis['items']),
                'preview_capped' => count($analysis['items']) > $maxPreviewRows,
                'preview_token' => $previewToken,
                'use_estimated_cost' => $options['use_estimated_cost'],
                'reprocess_zero' => $options['reprocess_zero'],
                'raw_csv' => strlen($raw) <= 65536 ? $raw : '',
            ]);
    }

    public function reconcileAtCsvBatch(Request $request, UssdReconciliationService $reconciler): JsonResponse
    {
        $data = $request->validate([
            'csv_chunk' => ['required', 'string', 'max:2000000'],
            'use_estimated_cost' => ['nullable', 'boolean'],
            'reprocess_zero' => ['nullable', 'boolean'],
            'finalize' => ['nullable', 'boolean'],
            'total_created' => ['nullable', 'integer', 'min:0'],
            'total_updated' => ['nullable', 'integer', 'min:0'],
            'total_skipped' => ['nullable', 'integer', 'min:0'],
            'total_missing_cost' => ['nullable', 'integer', 'min:0'],
            'total_charged' => ['nullable', 'numeric'],
        ]);

        $parsedRows = $reconciler->parseInput((string) $data['csv_chunk']);
        if (empty($parsedRows)) {
            return response()->json([
                'ok' => true,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'missing_cost' => 0,
                'total_delta_charged' => 0.0,
            ]);
        }

        $summary = $reconciler->apply($parsedRows, [
            'use_estimated_cost' => $request->boolean('use_estimated_cost'),
            'reprocess_zero' => $request->boolean('reprocess_zero'),
        ]);

        if ($request->boolean('finalize')) {
            $c = ((int) ($data['total_created'] ?? 0)) + $summary['created'];
            $u = ((int) ($data['total_updated'] ?? 0)) + $summary['updated'];
            $s = ((int) ($data['total_skipped'] ?? 0)) + $summary['skipped'];
            $m = ((int) ($data['total_missing_cost'] ?? 0)) + $summary['missing_cost'];
            $billed = round(((float) ($data['total_charged'] ?? 0)) + $summary['total_delta_charged'], 2);

            $this->recordAudit(
                $request,
                'ussd.reconcile_csv',
                "AT CSV reconciliation: created={$c}, updated={$u}, skipped={$s}, missing_cost={$m}, charged=₦{$billed}"
            );

            $missingNotice = $m > 0
                ? " ({$m} row(s) had blank Cost and were skipped.)"
                : '';
            session()->flash('status', "Africa's Talking verification applied: {$c} missing session(s) backfilled, {$u} session(s) reconciled, ₦".number_format($billed, 2)." net billed.{$missingNotice}");
        }

        return response()->json([
            'ok' => true,
            'created' => $summary['created'],
            'updated' => $summary['updated'],
            'skipped' => $summary['skipped'],
            'missing_cost' => $summary['missing_cost'],
            'total_delta_charged' => $summary['total_delta_charged'],
        ]);
    }

    public function reconcileSingleUssdLog(
        Request $request,
        UssdLog $ussdLog,
        UssdReconciliationService $reconciler
    ): RedirectResponse {
        $data = $request->validate([
            'at_cost' => ['required', 'numeric', 'min:0', 'max:100000'],
            'status' => ['nullable', 'string', 'max:50'],
            'duration_s' => ['nullable', 'numeric', 'min:0', 'max:3600'],
        ]);

        $durationMs = isset($data['duration_s']) && $data['duration_s'] !== null && $data['duration_s'] !== ''
            ? (int) round(((float) $data['duration_s']) * 1000)
            : null;

        $res = $reconciler->reconcileSingleLog(
            $ussdLog,
            (float) $data['at_cost'],
            $data['status'] ?: null,
            $durationMs
        );

        $this->recordAudit(
            $request,
            'ussd.reconcile_single',
            "Reconciled USSD log #{$ussdLog->id} ({$ussdLog->session_id}): AT=₦{$res['at_cost']}, Ours=₦{$res['client_charge']}, Delta=₦{$res['delta']}",
            $ussdLog->client_id
        );

        return back()->with('status', "Reconciled session #{$ussdLog->id}: AT cost ₦".number_format($res['at_cost'], 2).', billed client ₦'.number_format($res['client_charge'], 2).'.');
    }

    public function settleUnreconciledLogs(Request $request): RedirectResponse
    {
        $search = trim((string) $request->input('q', ''));
        $dateFrom = trim((string) $request->input('date_from', ''));
        $dateTo = trim((string) $request->input('date_to', ''));

        $query = $this->buildFilteredUssdQuery($search, 'unreconciled', $dateFrom, $dateTo);
        $this->applyUssdStatusFilter($query, 'unreconciled');

        $count = $query->update(['reconciled_at' => now()]);

        $scope = trim(implode(' ', array_filter([
            $search !== '' ? "q=\"{$search}\"" : null,
            $dateFrom !== '' ? "from={$dateFrom}" : null,
            $dateTo !== '' ? "to={$dateTo}" : null,
        ])));
        $this->recordAudit(
            $request,
            'ussd.settle_unreconciled',
            "Marked {$count} unreconciled session(s) as settled (₦0)".($scope !== '' ? " [{$scope}]" : '')
        );

        return redirect()->route('admin.logs', ['tab' => 'ussd'])
            ->with('status', "Marked {$count} filtered unreconciled session(s) as settled at ₦0.00.");
    }

    public function monthlyReports(Request $request, MonthlyUssdReportService $reports): View
    {
        $clients = Client::billableCustomers()
            ->orderByDesc('ussd_code')
            ->orderBy('name')
            ->get();

        $selectedClientId = (int) $request->query('client_id', 0);
        $selectedClient = $selectedClientId > 0
            ? $clients->firstWhere('id', $selectedClientId)
            : ($clients->first(fn ($c) => ! empty($c->ussd_code)) ?? $clients->first());

        $period = $reports->resolvePeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        $summary = $selectedClient
            ? $reports->buildSummary(
                $selectedClient,
                $period['start'],
                $period['end'],
                true,
                true,
                (bool) ($period['is_all'] ?? false)
            )
            : null;
        $months = $reports->availableMonths($selectedClient?->id);

        return view('admin.reports-monthly', [
            'clients' => $clients,
            'selectedClient' => $selectedClient,
            'period' => $period,
            'summary' => $summary,
            'months' => $months,
        ]);
    }

    public function downloadMonthlyReport(Request $request, MonthlyUssdReportService $reports): BinaryFileResponse|RedirectResponse
    {
        $clientId = (int) $request->query('client_id', 0);
        $client = $clientId > 0
            ? Client::query()->find($clientId)
            : Client::query()->whereNotNull('ussd_code')->where('ussd_code', '!=', '')->first();

        if (! $client) {
            return back()->withErrors(['report' => 'Select a valid client to download the monthly USSD report.']);
        }

        $period = $reports->resolvePeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        try {
            return $reports->streamXlsxDownload(
                $client,
                $period['start'],
                $period['end'],
                $period['label'],
                $period['short_label'],
                (bool) ($period['is_all'] ?? false)
            );
        } catch (\Throwable $e) {
            Log::error('Failed generating admin monthly XLSX report', [
                'client_id' => $client->id,
                'month' => $period['month'],
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            return redirect()->route('admin.reports.monthly', array_filter([
                'client_id' => $client->id,
                'month' => $period['is_custom'] ? null : $period['month'],
                'date_from' => $period['is_custom'] ? $period['start']->format('Y-m-d') : null,
                'date_to' => $period['is_custom'] ? $period['end']->format('Y-m-d') : null,
            ]))->withErrors([
                'report' => 'Unable to generate the Excel report right now: '.$e->getMessage(),
            ]);
        }
    }

    public function generateMonthlyReports(Request $request, MonthlyUssdReportService $reports): RedirectResponse
    {
        $month = (string) $request->input('month', now()->format('Y-m'));
        $emailClients = $request->boolean('email_clients');
        $res = $reports->generateMonthlyArchive($month, $emailClients);

        $this->recordAudit(
            $request,
            'reports.monthly_generated',
            "Generated {$res['generated']} monthly Excel USSD report(s) for {$res['month']}".($emailClients ? " (emailed {$res['emailed']})" : '')
        );

        $emailSuffix = $emailClients ? " and emailed {$res['emailed']} client(s)" : '';

        return back()->with('status', "Generated {$res['generated']} monthly Excel report(s){$emailSuffix} for {$res['month']} under storage/app/monthly_reports/{$res['month']}.");
    }

    public function emailMonthlyReport(Request $request, MonthlyUssdReportService $reports): RedirectResponse
    {
        $clientId = (int) $request->input('client_id', 0);
        $client = $clientId > 0 ? Client::query()->find($clientId) : null;

        if (! $client || empty($client->email)) {
            return back()->withErrors(['report' => 'Select a valid client with a registered email address.']);
        }

        $period = $reports->resolvePeriod(
            $request->input('month'),
            $request->input('date_from'),
            $request->input('date_to')
        );

        try {
            $attachment = $reports->sendClientMonthlyReport(
                $client,
                $period['start'],
                $period['end'],
                $period['label'],
                $period['short_label'],
                (bool) ($period['is_all'] ?? false)
            );

            $this->recordAudit(
                $request,
                'reports.monthly_emailed',
                "Emailed {$period['label']} Excel report ({$attachment}) to {$client->email}",
                $client->id
            );

            return back()->with('status', "Sent {$period['label']} Excel report ({$attachment}) to {$client->email}.");
        } catch (\Throwable $e) {
            Log::error('Failed emailing monthly XLSX report', [
                'client_id' => $client->id,
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors(['report' => 'Failed sending report email: '.$e->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildLogsData(Request $request, UssdEngineService $engine): array
    {
        $tab = (string) $request->query('tab', 'ussd');
        $search = trim((string) $request->query('q', ''));
        $statusFilter = trim((string) $request->query('status', 'all'));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $ussdBaseQuery = $this->buildFilteredUssdQuery($search, $statusFilter, $dateFrom, $dateTo);

        $filteredSummaryQuery = (clone $ussdBaseQuery)->setEagerLoads([]);
        $this->applyUssdStatusFilter($ussdBaseQuery, $statusFilter);

        $tsExpr = UssdLog::effectiveTimestampSql();
        $billedSql = UssdLog::effectiveBilledSql();

        $ussdLogs = (clone $ussdBaseQuery)
            ->orderByRaw("{$tsExpr} DESC")
            ->orderByDesc('id')
            ->paginate(30)
            ->withPath(route('admin.logs'))
            ->withQueryString();

        $ussdLogs->getCollection()->transform(function (UssdLog $log) use ($engine) {
            $log->estimated_at_cost = $engine->estimateAtUpstreamCost('', (string) ($log->network_name ?: $log->phone_number));

            return $log;
        });

        $summaryRow = (clone $filteredSummaryQuery)
            ->selectRaw('COUNT(*) as total_sessions')
            ->selectRaw("COALESCE(SUM({$billedSql}), 0) as total_billed")
            ->selectRaw('COALESCE(SUM(COALESCE(upstream_cost, 0)), 0) as total_upstream')
            ->selectRaw('SUM(CASE WHEN reconciled_at IS NULL AND COALESCE(upstream_cost, 0) <= 0 THEN 1 ELSE 0 END) as unreconciled_count')
            ->selectRaw("SUM(CASE WHEN {$billedSql} <= 0 THEN 1 ELSE 0 END) as zero_cost_count")
            ->selectRaw("SUM(CASE WHEN LOWER(COALESCE(status, '')) IN ('failed', 'rejected', 'incomplete') OR gateway_error IS NOT NULL THEN 1 ELSE 0 END) as failed_count")
            ->first();

        $totalBilled = round((float) ($summaryRow->total_billed ?? 0), 2);
        $totalUpstream = round((float) ($summaryRow->total_upstream ?? 0), 2);
        $webhookFailures = WebhookLog::query()
            ->whereNotIn('outcome', ['ok', 'Success', 'charge.success', 'reconciled', 'replayed:ok', 'replayed:reconciled'])
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $ussdSummary = [
            'total_sessions' => (int) ($summaryRow->total_sessions ?? 0),
            'total_billed' => $totalBilled,
            'total_upstream' => $totalUpstream,
            'total_margin' => round($totalBilled - $totalUpstream, 2),
            'unreconciled_count' => (int) ($summaryRow->unreconciled_count ?? 0),
            'zero_cost_count' => (int) ($summaryRow->zero_cost_count ?? 0),
            'failed_count' => (int) ($summaryRow->failed_count ?? 0),
            'webhook_failures' => $webhookFailures,
        ];

        $smsLogs = SmsLog::query()->with('client')->orderByDesc('id')->limit(50)->get();
        $scheduledSms = ScheduledSms::query()->with('client')->orderByDesc('id')->limit(30)->get();
        $dueScheduledCount = ScheduledSms::query()->where('status', 'Scheduled')->where('scheduled_at', '<=', now())->count();
        $smsDlrCount = WebhookLog::query()->where('provider', 'sms_gateway')->count();
        $recentSmsRejected = SmsLog::query()
            ->whereRaw("LOWER(COALESCE(status, '')) IN ('rejected', 'failed', 'deliveryfailure', 'expired', 'invalid', 'undelivered')")
            ->where('created_at', '>=', now()->subDay())
            ->count();
        $airtimeLogs = AirtimeLog::query()->with('client')->orderByDesc('id')->limit(50)->get();
        $transactions = Transaction::query()->with('client')->orderByDesc('id')->limit(50)->get();
        $webhookLogs = WebhookLog::query()->orderByDesc('id')->limit(50)->get();
        $auditLogs = AdminAuditLog::query()->with(['actor', 'targetClient'])->orderByDesc('id')->limit(50)->get();

        $tabCounts = [
            'ussd' => $ussdLogs->total(),
            'sms' => $smsLogs->count(),
            'airtime' => $airtimeLogs->count(),
            'transactions' => $transactions->count(),
            'webhooks' => $webhookLogs->count(),
            'audit' => $auditLogs->count(),
        ];

        $at = app(AfricasTalkingService::class);
        $atLive = $at->isLiveConfigured();
        $atTxSender = $at->resolveSenderId('transactional');
        $atPromoSender = $at->resolveSenderId('promotional');

        return compact(
            'tab',
            'search',
            'statusFilter',
            'dateFrom',
            'dateTo',
            'ussdLogs',
            'ussdSummary',
            'smsLogs',
            'scheduledSms',
            'dueScheduledCount',
            'smsDlrCount',
            'recentSmsRejected',
            'airtimeLogs',
            'transactions',
            'webhookLogs',
            'auditLogs',
            'tabCounts',
            'atLive',
            'atTxSender',
            'atPromoSender'
        );
    }

    protected function buildFilteredUssdQuery(string $search, string $statusFilter, string $dateFrom, string $dateTo)
    {
        $tsExpr = UssdLog::effectiveTimestampSql();

        return UssdLog::query()
            ->with('client')
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('phone_number', 'like', "%{$search}%")
                        ->orWhere('session_id', 'like', "%{$search}%")
                        ->orWhere('service_code', 'like', "%{$search}%")
                        ->orWhere('gateway_error', 'like', "%{$search}%")
                        ->orWhereHas('client', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($dateFrom !== '', fn ($q) => $q->whereRaw("{$tsExpr} >= ?", ["{$dateFrom} 00:00:00"]))
            ->when($dateTo !== '', fn ($q) => $q->whereRaw("{$tsExpr} <= ?", ["{$dateTo} 23:59:59"]));
    }

    protected function applyUssdStatusFilter($query, string $statusFilter): void
    {
        $billedSql = UssdLog::effectiveBilledSql();

        match ($statusFilter) {
            'unreconciled' => $query->whereNull('reconciled_at')->where(fn ($q) => $q->whereNull('upstream_cost')->orWhere('upstream_cost', '<=', 0)),
            'zero_cost' => $query->whereRaw("{$billedSql} <= 0"),
            'incomplete' => $query->whereRaw("LOWER(COALESCE(status, '')) = 'incomplete'"),
            'failed' => $query->where(fn ($q) => $q->whereRaw("LOWER(COALESCE(status, '')) IN ('failed', 'rejected')")->orWhereNotNull('gateway_error')),
            'success' => $query->whereRaw("LOWER(COALESCE(status, '')) = 'success'"),
            default => null,
        };
    }

    public function replayWebhook(Request $request, WebhookLog $webhookLog, UssdEngineService $engine): RedirectResponse
    {
        $payload = json_decode((string) $webhookLog->payload, true);
        if (! is_array($payload)) {
            return back()->withErrors(['webhook' => 'Stored webhook payload is not valid JSON for replay.']);
        }

        if ($webhookLog->provider !== 'ussd_gateway') {
            return back()->withErrors(['webhook' => 'Only internal USSD gateway events can be replayed safely without gateway re-signing.']);
        }

        $start = microtime(true);
        $outcome = 'replayed';
        if (str_contains((string) $webhookLog->endpoint, 'events')) {
            $res = $engine->reconcileEventCost($payload);
            $outcome = ($res['ok'] ?? true) ? 'replayed:reconciled' : ('replayed:'.($res['outcome'] ?? 'error'));
        } else {
            $reply = $engine->handleCallback($payload, true);
            $outcome = str_starts_with($reply, 'END Error:') ? 'replayed:rejected' : 'replayed:ok';
        }

        WebhookLog::create([
            'provider' => $webhookLog->provider,
            'endpoint' => $webhookLog->endpoint,
            'status_code' => 200,
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'outcome' => $outcome,
            'payload' => $webhookLog->payload,
            'created_at' => now(),
        ]);

        $this->recordAudit($request, 'webhook.replayed', "Replayed webhook #{$webhookLog->id} ({$webhookLog->endpoint}) -> {$outcome}");

        return back()->with('status', "Replayed webhook #{$webhookLog->id} ({$outcome}).");
    }

    public function exportCsv(Request $request, string $type, UssdEngineService $engine): StreamedResponse
    {
        if ($type === 'ussd') {
            $search = trim((string) $request->query('q', ''));
            $statusFilter = trim((string) $request->query('status', 'all'));
            $dateFrom = trim((string) ($request->query('date_from', $request->query('start_date', '')) ?? ''));
            $dateTo = trim((string) ($request->query('date_to', $request->query('end_date', '')) ?? ''));

            $query = $this->buildFilteredUssdQuery($search, $statusFilter, $dateFrom, $dateTo);
            $this->applyUssdStatusFilter($query, $statusFilter);

            $hasFilters = $search !== '' || $statusFilter !== 'all' || $dateFrom !== '' || $dateTo !== '';
            $tsExpr = UssdLog::effectiveTimestampSql();
            $rows = $query->orderByRaw("{$tsExpr} DESC")->orderByDesc('id')->limit($hasFilters ? 10000 : 5000)->get();

            $suffix = $statusFilter !== 'all' && $statusFilter !== '' ? "_{$statusFilter}" : '';
            $filename = "admin_ussd{$suffix}_report_".now()->format('Ymd_His').'.csv';

            return response()->streamDownload(function () use ($rows, $engine): void {
                $out = fopen('php://output', 'w');
                fputcsv($out, [
                    'Date',
                    'Session Id',
                    'Client',
                    'Service Code',
                    'Phone Number',
                    'Network',
                    'Hops',
                    'Duration',
                    'Billed (NGN)',
                    'Cost',
                    'Estimated AT Cost (NGN)',
                    'Status',
                    'Error Message',
                ]);

                foreach ($rows as $row) {
                    $upstream = (float) ($row->upstream_cost ?? 0);
                    $estimated = $engine->estimateAtUpstreamCost('', (string) ($row->network_name ?: $row->phone_number));
                    fputcsv($out, [
                        optional($row->effectiveTimestamp())->format('Y-m-d H:i:s') ?? '',
                        (string) ($row->session_id ?? ''),
                        (string) ($row->client?->name ?? 'Unknown'),
                        (string) ($row->service_code ?? ''),
                        (string) ($row->phone_number ?? ''),
                        (string) ($row->network_name ?? ''),
                        (int) ($row->hops ?? 1),
                        $row->duration_ms !== null ? round($row->duration_ms / 1000).'s' : '',
                        number_format($row->effectiveBilled(), 2, '.', ''),
                        ($upstream > 0 || $row->reconciled_at) ? 'NGN '.number_format($upstream, 4, '.', '') : '',
                        $estimated !== null ? number_format($estimated, 2, '.', '') : '',
                        (string) ($row->status ?? ''),
                        (string) ($row->gateway_error ?? ''),
                    ]);
                }

                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv']);
        }

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = match ($type) {
            'sms' => SmsLog::query(),
            'airtime' => AirtimeLog::query(),
            default => abort(404),
        };

        if ($startDate && $endDate) {
            $query->whereBetween('created_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"]);
        } else {
            $query->limit(5000);
        }

        $rows = $query->orderByDesc('id')->get();
        $filename = "admin_{$type}_report_".now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($rows->isNotEmpty()) {
                fputcsv($out, array_keys($rows->first()->toArray()));
                foreach ($rows as $row) {
                    $vals = array_map(
                        fn ($v) => is_array($v) ? json_encode($v) : $v,
                        array_values($row->toArray())
                    );
                    fputcsv($out, $vals);
                }
            } else {
                fputcsv($out, ['No records found']);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function ussdMenus(): View
    {
        $menus = UssdMenu::query()
            ->with('client')
            ->withCount('items')
            ->orderByDesc('id')
            ->get();

        $archivedCount = $menus->where('is_archived', true)->where('is_active', false)->count();

        return view('admin.ussd-menus', compact('menus', 'archivedCount'));
    }

    public function destroyUssdMenu(Request $request, UssdMenu $menu): RedirectResponse
    {
        if ($menu->is_active) {
            return back()->withErrors(['menu' => "Menu \"{$menu->menu_name}\" is currently active and cannot be deleted."]);
        }

        if (! $menu->is_archived) {
            return back()->withErrors(['menu' => "Only archived menus can be deleted. Archive \"{$menu->menu_name}\" first."]);
        }

        $name = $menu->menu_name;
        $clientId = $menu->client_id;
        UssdMenu::deleteWithRelations([$menu->id]);
        $this->recordAudit($request, 'menu.deleted', "Deleted archived USSD menu #{$menu->id} ({$name})", $clientId);

        return back()->with('status', "Deleted archived menu \"{$name}\".");
    }

    public function bulkDestroyArchivedUssdMenus(Request $request): RedirectResponse
    {
        $ids = UssdMenu::query()
            ->where('is_archived', true)
            ->where(fn ($q) => $q->where('is_active', false)->orWhereNull('is_active'))
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return back()->withErrors(['menu' => 'No archived inactive menus found to delete.']);
        }

        $deleted = UssdMenu::deleteWithRelations($ids);
        $this->recordAudit($request, 'menu.bulk_deleted_archived', "Deleted {$deleted} archived USSD menu(s)");

        return back()->with('status', "Deleted {$deleted} archived USSD menu(s).");
    }

    public function announcements(Request $request, AfricasTalkingService $at): View
    {
        $activeCount = Client::billableCustomers()->where('status', 'active')->count();
        $admin = $request->user();
        $adminSmsRate = $admin->getEffectiveSmsRate();
        $customerDefaultSmsRate = Client::defaultCustomerSmsPrice();
        $txSender = $at->resolveSenderId('transactional');
        $promoSender = $at->resolveSenderId('promotional');
        $atLive = $at->isLiveConfigured();
        $recentDirectSms = SmsLog::query()
            ->where('client_id', $admin->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return view('admin.announcements', compact(
            'activeCount',
            'admin',
            'adminSmsRate',
            'customerDefaultSmsRate',
            'txSender',
            'promoSender',
            'atLive',
            'recentDirectSms'
        ));
    }

    public function sendDirectSms(Request $request, AfricasTalkingService $at, SmsDispatchService $dispatcher): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['nullable', 'string', 'max:5000'],
            'recipients_csv' => ['nullable', 'file', 'mimes:csv,txt', 'max:2048'],
            'sms_type' => ['nullable', 'in:transactional,promotional'],
            'send_mode' => ['nullable', 'in:now,scheduled'],
            'scheduled_at' => ['nullable', 'required_if:send_mode,scheduled', 'date'],
            'timezone' => ['nullable', 'timezone'],
            'message' => ['required', 'string', 'max:1600'],
        ]);

        $rawTo = trim((string) ($data['to'] ?? ''));
        if ($request->hasFile('recipients_csv')) {
            $csvContent = (string) file_get_contents($request->file('recipients_csv')->getRealPath());
            $rawTo .= ($rawTo !== '' ? ',' : '').$csvContent;
        }

        $recipients = $dispatcher->parseRecipients($rawTo);
        if (empty($recipients)) {
            return back()->withInput()->withErrors(['to' => 'Provide at least one valid Nigerian or international phone number (e.g. +2348012345678 or 08012345678), or upload a CSV/TXT file.']);
        }

        $admin = $request->user();
        $smsType = (string) ($data['sms_type'] ?? 'transactional');
        $resolvedSender = $at->resolveSenderId($smsType);

        $sendMode = (string) ($data['send_mode'] ?? 'now');
        if ($sendMode === 'scheduled') {
            $timezone = (string) ($data['timezone'] ?: 'Africa/Lagos');
            $scheduledUtc = Carbon::parse((string) $data['scheduled_at'], $timezone)->setTimezone('UTC');
            if ($scheduledUtc->lt(now()->subMinutes(2))) {
                return back()->withInput()->withErrors(['scheduled_at' => 'Scheduled date and time must be in the future.']);
            }
            if ($scheduledUtc->lt(now())) {
                $scheduledUtc = now();
            }

            $scheduled = $dispatcher->scheduleBatch(
                $admin,
                $recipients,
                $data['message'],
                $resolvedSender,
                $smsType,
                $scheduledUtc,
                $timezone,
                $admin->id
            );

            if (! $scheduled['ok']) {
                return back()->withInput()->withErrors(['sms' => $scheduled['error'] ?? 'Could not schedule direct SMS.']);
            }

            $displayTime = $scheduledUtc->copy()->setTimezone($timezone)->format('M d, Y g:i A');
            $this->recordAudit(
                $request,
                'sms.admin_direct_scheduled',
                "Admin scheduled direct SMS via {$resolvedSender} for ".count($recipients)." recipient(s) at {$displayTime} ({$timezone}), reserved ₦".number_format($scheduled['required_cost'], 2),
                $admin->id
            );

            return back()->with('status', "Admin Direct SMS scheduled via {$resolvedSender} for ".count($recipients)." recipient(s) on {$displayTime} ({$timezone}). Base cost: ₦".number_format($scheduled['required_cost'], 2).'.');
        }

        $outcome = $dispatcher->sendBatch($admin, $recipients, $data['message'], $resolvedSender, $smsType);
        if (! empty($outcome['insufficient_balance'])) {
            return back()->withInput()->withErrors(['sms' => $outcome['last_error']]);
        }

        if ((int) $outcome['sent'] === 0) {
            return back()
                ->withInput()
                ->withErrors(['sms' => $outcome['last_error'] ?: 'Admin Direct SMS dispatch failed for all recipients.']);
        }

        $this->recordAudit(
            $request,
            'sms.admin_direct',
            "Admin sent direct SMS via {$resolvedSender} ({$smsType}): {$outcome['sent']} sent, {$outcome['failed']} failed, cost ₦".number_format((float) $outcome['total_cost'], 2),
            $admin->id
        );

        $summary = count($recipients) === 1
            ? "Admin Direct SMS dispatched via {$resolvedSender} ({$outcome['last_status']}). Base Cost: ₦".number_format((float) $outcome['total_cost'], 2).'.'
            : "Admin Direct Bulk SMS finished via {$resolvedSender}: {$outcome['sent']} sent, {$outcome['failed']} failed. Base Cost: ₦".number_format((float) $outcome['total_cost'], 2).'.';

        return back()->with('status', $summary);
    }

    public function sendAnnouncement(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $emails = Client::billableCustomers()->where('status', 'active')->pluck('email');

        foreach ($emails as $email) {
            Mail::to($email)->send(new AnnouncementMail($data['subject'], $data['message']));
        }

        $this->recordAudit($request, 'announcement.sent', "Announcement '{$data['subject']}' sent to {$emails->count()} client(s)");

        return back()->with('status', "Announcement dispatched to {$emails->count()} active client(s).");
    }

    public function dispatchScheduledSms(Request $request, SmsDispatchService $dispatcher): RedirectResponse
    {
        $summary = $dispatcher->dispatchDueCampaigns();
        $this->recordAudit(
            $request,
            'sms.scheduled_dispatched',
            "Processed {$summary['processed']} scheduled campaign(s): sent={$summary['sent']}, failed={$summary['failed']}"
        );

        return redirect()->route('admin.logs', ['tab' => 'sms'])
            ->with('status', "Scheduled SMS queue processed: {$summary['processed']} campaign(s), {$summary['sent']} sent, {$summary['failed']} failed.");
    }

    public function commissions(Request $request, CommissionService $commissions): View
    {
        $data = $commissions->calculateForPeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        return view('admin.commissions', $data);
    }

    public function commissionsHrBrief(Request $request, CommissionService $commissions): View
    {
        $data = $commissions->calculateForPeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        return view('admin.commissions-hr-brief', $data);
    }

    public function exportCommissions(Request $request, CommissionService $commissions): BinaryFileResponse|StreamedResponse
    {
        $format = strtolower((string) $request->query('format', 'xlsx'));
        $month = $request->query('month');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        if ($format === 'csv') {
            return $commissions->downloadCsvReport($month, $dateFrom, $dateTo);
        }

        return $commissions->downloadExcelReport($month, $dateFrom, $dateTo);
    }

    public function updateCommissionSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sales_month1_maintenance_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'sales_recurring_maintenance_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'sales_ussd_margin_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'sales_sms_margin_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'sales_trail_months' => ['required', 'integer', 'min:1', 'max:120'],
            'sales_post_trail_factor' => ['required', 'numeric', 'min:0', 'max:100'],
            'sales_quarterly_threshold' => ['required', 'integer', 'min:1', 'max:100'],
            'sales_quarterly_bonus' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'pm_ussd_margin_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'pm_maintenance_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'pm_sms_margin_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'pm_go_live_bonus' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'pm_sla_penalty_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'only_reconciled_ussd' => ['nullable', 'boolean'],
        ]);

        $setting = CommissionSetting::current();
        $setting->update([
            'sales_month1_maintenance_pct' => round((float) $data['sales_month1_maintenance_pct'], 2),
            'sales_recurring_maintenance_pct' => round((float) $data['sales_recurring_maintenance_pct'], 2),
            'sales_ussd_margin_pct' => round((float) $data['sales_ussd_margin_pct'], 2),
            'sales_sms_margin_pct' => round((float) $data['sales_sms_margin_pct'], 2),
            'sales_trail_months' => (int) $data['sales_trail_months'],
            'sales_post_trail_factor' => round((float) $data['sales_post_trail_factor'], 2),
            'sales_quarterly_threshold' => (int) $data['sales_quarterly_threshold'],
            'sales_quarterly_bonus' => round((float) $data['sales_quarterly_bonus'], 2),
            'pm_ussd_margin_pct' => round((float) $data['pm_ussd_margin_pct'], 2),
            'pm_maintenance_pct' => round((float) $data['pm_maintenance_pct'], 2),
            'pm_sms_margin_pct' => round((float) $data['pm_sms_margin_pct'], 2),
            'pm_go_live_bonus' => round((float) $data['pm_go_live_bonus'], 2),
            'pm_sla_penalty_pct' => round((float) $data['pm_sla_penalty_pct'], 2),
            'only_reconciled_ussd' => (bool) ($data['only_reconciled_ussd'] ?? false),
            'updated_by' => $request->user()?->id,
        ]);

        $this->recordAudit($request, 'commissions.settings_updated', 'Updated HR staff commission rules & percentages');

        return back()->with('status', 'Updated Staff & Product Manager commission policy rates.');
    }

    public function storeStaffMember(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'role' => ['required', 'in:sales_rep,product_manager'],
            'base_salary' => ['nullable', 'numeric', 'min:0', 'max:50000000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $staff = StaffMember::create([
            'name' => trim($data['name']),
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'base_salary' => round((float) ($data['base_salary'] ?? 0), 2),
            'is_active' => true,
            'notes' => $data['notes'] ?? null,
        ]);

        $this->recordAudit($request, 'commissions.staff_created', "Added staff member {$staff->name} ({$staff->roleLabel()})");

        return back()->with('status', "Added {$staff->name} ({$staff->roleLabel()}) to HR commission roster.");
    }

    public function updateStaffMember(Request $request, StaffMember $staffMember): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'role' => ['required', 'in:sales_rep,product_manager'],
            'base_salary' => ['nullable', 'numeric', 'min:0', 'max:50000000'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $staffMember->update([
            'name' => trim($data['name']),
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'base_salary' => round((float) ($data['base_salary'] ?? 0), 2),
            'is_active' => $request->has('is_active_present') ? (bool) ($data['is_active'] ?? false) : (bool) ($data['is_active'] ?? $staffMember->is_active),
            'notes' => $data['notes'] ?? null,
        ]);

        $this->recordAudit($request, 'commissions.staff_updated', "Updated staff member {$staffMember->name} ({$staffMember->roleLabel()})");

        return back()->with('status', "Updated staff profile for {$staffMember->name}.");
    }

    public function destroyStaffMember(Request $request, StaffMember $staffMember): RedirectResponse
    {
        $name = $staffMember->name;
        Client::query()->where('sales_rep_id', $staffMember->id)->update(['sales_rep_id' => null]);
        Client::query()->where('product_manager_id', $staffMember->id)->update(['product_manager_id' => null]);
        $staffMember->delete();

        $this->recordAudit($request, 'commissions.staff_deleted', "Removed staff member {$name}");

        return back()->with('status', "Removed {$name} from staff commission roster.");
    }

    public function assignCommissionClient(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'sales_rep_id' => ['nullable', 'integer', 'exists:staff_members,id'],
            'product_manager_id' => ['nullable', 'integer', 'exists:staff_members,id'],
            'go_live_at' => ['nullable', 'date'],
        ]);

        $client = Client::query()->findOrFail($data['client_id']);
        $client->update([
            'sales_rep_id' => $request->has('sales_rep_id') ? (($data['sales_rep_id'] ?? null) ?: null) : $client->sales_rep_id,
            'product_manager_id' => $request->has('product_manager_id') ? (($data['product_manager_id'] ?? null) ?: null) : $client->product_manager_id,
            'go_live_at' => $request->has('go_live_at')
                ? (! empty($data['go_live_at']) ? Carbon::parse((string) $data['go_live_at']) : null)
                : $client->go_live_at,
        ]);

        $this->recordAudit(
            $request,
            'commissions.client_assigned',
            "Assigned {$client->name} to sales_rep_id=".($client->sales_rep_id ?: 'none').', pm_id='.($client->product_manager_id ?: 'pool'),
            $client->id
        );

        return back()->with('status', "Updated staff attribution for {$client->name}.");
    }

    public function storeMaintenancePayment(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'period_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'amount' => ['required', 'numeric', 'min:1', 'max:50000000'],
            'source' => ['required', 'in:perfex,transfer'],
            'reference' => ['nullable', 'string', 'max:120'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $client = Client::query()->findOrFail($data['client_id']);
        $paidAt = ! empty($data['paid_at'])
            ? Carbon::parse((string) $data['paid_at'])
            : Carbon::createFromFormat('Y-m-d H:i:s', "{$data['period_month']}-15 12:00:00");

        MaintenancePayment::create([
            'client_id' => $client->id,
            'period_month' => $data['period_month'],
            'amount' => round((float) $data['amount'], 2),
            'source' => $data['source'],
            'reference' => ($data['reference'] ?? null) ?: null,
            'paid_at' => $paidAt,
            'recorded_by' => $request->user()?->id,
            'notes' => ($data['notes'] ?? null) ?: null,
        ]);

        $this->recordAudit(
            $request,
            'commissions.maintenance_recorded',
            "Recorded settled {$data['source']} maintenance payment of ₦".number_format((float) $data['amount'], 2)." for {$client->name} ({$data['period_month']})",
            $client->id
        );

        return back()->with('status', "Recorded settled maintenance fee (₦".number_format((float) $data['amount'], 2).") for {$client->name}.");
    }

    public function approveCommissionPayout(Request $request, CommissionService $commissions): RedirectResponse
    {
        $data = $request->validate([
            'month' => ['nullable', 'string', 'max:20'],
            'staff_member_id' => ['nullable', 'integer', 'exists:staff_members,id'],
            'apply_sla_penalty' => ['nullable', 'boolean'],
            'reference_note' => ['nullable', 'string', 'max:255'],
        ]);

        $calc = $commissions->calculateForPeriod($data['month'] ?? null);
        $periodMonth = $calc['period']['month'];
        $applyPenalty = (bool) ($data['apply_sla_penalty'] ?? false);
        $targetStaffId = ! empty($data['staff_member_id']) ? (int) $data['staff_member_id'] : null;

        $rows = array_merge($calc['pm_summaries'], $calc['sales_summaries']);
        $saved = 0;

        foreach ($rows as $row) {
            if (empty($row['staff_id'])) {
                continue;
            }
            if ($targetStaffId !== null && (int) $row['staff_id'] !== $targetStaffId) {
                continue;
            }

            $slaDeduction = ($applyPenalty && $row['role'] === StaffMember::ROLE_PRODUCT_MANAGER)
                ? (float) ($row['potential_sla_deduction'] ?? 0)
                : 0.0;
            $totalPayout = max(0.0, round($row['base_salary'] + $row['total_commission'] - $slaDeduction, 2));

            CommissionPayout::updateOrCreate(
                [
                    'period_month' => $periodMonth,
                    'staff_member_id' => $row['staff_id'],
                ],
                [
                    'role' => $row['role'],
                    'staff_name' => $row['name'],
                    'base_salary' => $row['base_salary'],
                    'maintenance_commission' => $row['maintenance_commission'],
                    'ussd_commission' => $row['ussd_commission'],
                    'sms_commission' => $row['sms_commission'],
                    'bonus_amount' => $row['bonus_amount'],
                    'sla_deduction' => $slaDeduction,
                    'total_payout' => $totalPayout,
                    'active_clients_count' => $row['active_clients_count'],
                    'q4_retained_profit' => round($row['q4_retained_profit'] + $slaDeduction, 2),
                    'status' => 'approved',
                    'calculation_snapshot' => [
                        'period_label' => $calc['period']['label'],
                        'rates' => $calc['setting']->toArray(),
                        'clients' => $row['clients'],
                    ],
                    'reference_note' => (($data['reference_note'] ?? null) ?: null) ?: ($slaDeduction > 0 ? 'SLA guardrail applied' : null),
                    'approved_by' => $request->user()?->id,
                    'approved_at' => now(),
                ]
            );
            $saved++;
        }

        if ($saved === 0) {
            return back()->withErrors(['commissions' => 'Add at least one Staff Member (Sales Rep or Product Manager) before approving HR statements.']);
        }

        $this->recordAudit($request, 'commissions.hr_approved', "Approved {$saved} HR commission payout record(s) for {$periodMonth}");

        return back()->with('status', "Locked & approved {$saved} HR commission statement(s) for {$calc['period']['label']}.");
    }

    public function markCommissionPayoutPaid(Request $request, CommissionPayout $payout): RedirectResponse
    {
        $payout->update([
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->recordAudit($request, 'commissions.hr_paid', "Marked HR commission payout #{$payout->id} ({$payout->staff_name} · {$payout->period_month} · ₦".number_format($payout->total_payout, 2).') as Paid');

        return back()->with('status', "Marked {$payout->staff_name}'s {$payout->period_month} payout (₦".number_format($payout->total_payout, 2).") as Paid.");
    }

    protected function recordAudit(Request $request, string $action, string $details, ?int $targetClientId = null): void
    {
        try {
            AdminAuditLog::create([
                'actor_id' => $request->user()?->id,
                'target_client_id' => $targetClientId,
                'action' => $action,
                'details' => $details,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }
}
