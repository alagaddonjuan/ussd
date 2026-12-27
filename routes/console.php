<?php

use App\Mail\GatewayAlertMail;
use App\Models\WebhookLog;
use App\Services\AfricasTalkingService;
use App\Services\MaintenanceBillingService;
use App\Services\MonthlyUssdReportService;
use App\Services\PerfexCrmService;
use App\Services\SmsDispatchService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('q4:bill-maintenance {--force : Re-bill even if billed this month} {--suspend : Suspend active accounts with insufficient balance}', function (MaintenanceBillingService $billing) {
    $summary = $billing->billDueClients(
        (bool) $this->option('force'),
        (bool) $this->option('suspend')
    );

    $this->info("Maintenance billing finished — Billed: {$summary['billed']}, Insufficient: {$summary['insufficient']}, Skipped: {$summary['skipped']}, Collected: ₦".number_format($summary['total_collected'], 2));
})->purpose('Collect monthly Q4 USSD channel maintenance fees');

Artisan::command('q4:remind-maintenance {--force : Send even if already reminded this month}', function (MaintenanceBillingService $billing) {
    $count = $billing->sendUpcomingReminders((bool) $this->option('force'));
    $this->info("Maintenance notice emails dispatched: {$count}");
})->purpose('Send 20th-of-month maintenance reminder emails to active clients');

Artisan::command('q4:health-check {--threshold=5 : Minimum failed webhooks in 60 minutes to alert} {--at-min= : Override minimum Africa\'s Talking NGN balance threshold}', function (AfricasTalkingService $at) {
    $threshold = max(1, (int) $this->option('threshold'));
    $windowMinutes = 60;
    $since = now()->subMinutes($windowMinutes);

    $failures = WebhookLog::query()
        ->whereNotIn('outcome', ['ok', 'Success', 'charge.success', 'reconciled', 'replayed:ok', 'replayed:reconciled'])
        ->where('created_at', '>=', $since)
        ->orderByDesc('id')
        ->get();

    $count = $failures->count();
    $upstreamApiErrors = WebhookLog::query()
        ->where('outcome', 'upstream_error')
        ->where('created_at', '>=', $since)
        ->count();

    $minAtBalance = $this->option('at-min') !== null
        ? (float) $this->option('at-min')
        : (float) config('services.alerts.at_min_balance', 20000);

    $atLowBalanceStr = null;
    $atRes = $at->getApplicationBalance();
    if (($atRes['ok'] ?? false) && ! empty($atRes['balance'])) {
        $rawBal = (string) $atRes['balance'];
        if (preg_match('/(-?\d+(?:,\d{3})*(?:\.\d+)?)/', $rawBal, $m) === 1) {
            $numericBal = (float) str_replace(',', '', $m[1]);
            if ($numericBal < $minAtBalance && Cache::add('q4_at_low_balance_alert', true, now()->addHours(12))) {
                $atLowBalanceStr = $rawBal;
            }
        }
    }

    $adminEmail = (string) config('services.alerts.admin_email');
    $shouldAlert = $adminEmail !== '' && ($count >= $threshold || $upstreamApiErrors >= $threshold || $atLowBalanceStr !== null);

    if ($shouldAlert) {
        $titleParts = [];
        if ($atLowBalanceStr !== null) {
            $titleParts[] = "Low AT Balance ({$atLowBalanceStr})";
        }
        if ($upstreamApiErrors >= $threshold) {
            $titleParts[] = "{$upstreamApiErrors} External USSD API Errors";
        }
        if ($count >= $threshold) {
            $titleParts[] = "{$count} Gateway Errors";
        }

        try {
            Mail::to($adminEmail)->send(new GatewayAlertMail(
                $count,
                $windowMinutes,
                $failures->first()?->outcome,
                implode(' · ', $titleParts),
                $atLowBalanceStr,
                $upstreamApiErrors
            ));
            $this->warn("Gateway health alert sent to {$adminEmail}: ".implode(' | ', $titleParts));
        } catch (\Throwable $e) {
            $this->warn('Gateway anomaly detected, but alert email failed: '.$e->getMessage());
        }

        return;
    }

    $this->info("Gateway healthy ({$count} webhook errors, {$upstreamApiErrors} upstream API errors in last {$windowMinutes}m, threshold {$threshold}).");
})->purpose('Monitor USSD/billing webhooks, external API health, and AT wallet balance');

Artisan::command('q4:generate-monthly-reports {--month= : Target YYYY-MM month (defaults to previous month)} {--email : Email generated .xlsx statements to active clients}', function (MonthlyUssdReportService $reports) {
    $email = (bool) $this->option('email');
    $res = $reports->generateMonthlyArchive($this->option('month') ?: null, $email);
    $this->info("Generated {$res['generated']} monthly Excel USSD report(s)".($email ? " (emailed {$res['emailed']})" : '')." for {$res['month']}.");
})->purpose('Automatically generate monthly USSD Excel reports for active clients');

Artisan::command('q4:sync-perfex-paid', function (PerfexCrmService $perfex) {
    if (! $perfex->isConfigured()) {
        $this->line('Perfex CRM not configured; skipping.');

        return;
    }

    $res = $perfex->syncPaidInvoicesAndReactivate();
    if (! $res['ok']) {
        $this->warn($res['message']);

        return;
    }

    $this->info($res['message']);
})->purpose('Sync paid Perfex CRM invoices and reactivate suspended USSD client accounts');

Artisan::command('q4:dispatch-scheduled-sms {--id= : Specific due scheduled SMS ID to run}', function (SmsDispatchService $dispatcher) {
    $jobId = $this->option('id') !== null ? (int) $this->option('id') : null;
    $summary = $dispatcher->dispatchDueCampaigns($jobId);
    $this->info("Scheduled SMS dispatch complete — Campaigns: {$summary['processed']}, Sent: {$summary['sent']}, Failed: {$summary['failed']}.");
})->purpose('Dispatch all due scheduled SMS messages');

Schedule::command('q4:bill-maintenance --suspend')->monthlyOn(1, '00:05');
Schedule::command('q4:generate-monthly-reports --email')->monthlyOn(1, '00:15');
Schedule::command('q4:remind-maintenance')->monthlyOn(20, '08:00');
Schedule::command('q4:health-check')->hourly();
Schedule::command('q4:sync-perfex-paid')->everyTenMinutes();
Schedule::command('q4:dispatch-scheduled-sms')->everyMinute()->withoutOverlapping();
