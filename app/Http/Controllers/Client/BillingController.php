<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Transaction;
use App\Services\PaystackService;
use App\Services\RexpayService;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillingController extends Controller
{
    public function index(
        Request $request,
        PaystackService $paystack,
        RexpayService $rexpay,
        WalletLedgerService $ledgerService
    ): View {
        $client = $request->user()->workspaceOwner();

        $transactions = Transaction::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->paginate(15);

        $ledger = null;
        try {
            $ledger = $ledgerService->buildLedger($client);
        } catch (\Throwable $e) {
            Log::error('Billing ledger build failed', [
                'client_id' => $client->id,
                'error' => $e->getMessage(),
            ]);
        }

        $paystackReady = $paystack->isConfigured();
        $rexpayReady = $rexpay->isConfigured();

        return view('client.billing', compact('client', 'transactions', 'paystackReady', 'rexpayReady', 'ledger'));
    }

    public function exportLedger(Request $request, WalletLedgerService $ledgerService): StreamedResponse
    {
        $client = $request->user()->workspaceOwner();
        $ledger = $ledgerService->buildLedger($client, null, null, 500);
        $filename = 'wallet_ledger_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($ledger): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Category', 'Direction', 'Reference', 'Description', 'Amount (NGN)']);
            foreach ($ledger['entries'] as $entry) {
                fputcsv($out, [
                    $entry['date_label'],
                    $entry['category'],
                    strtoupper($entry['direction']),
                    $entry['reference'],
                    $entry['description'],
                    number_format((float) $entry['amount'], 2, '.', ''),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function receipt(Request $request, Transaction $transaction): View
    {
        $user = $request->user();
        $workspace = $user->workspaceOwner();
        if (! $user->isAdmin() && (int) $transaction->client_id !== (int) $workspace->id) {
            abort(403, 'You do not have permission to view this receipt.');
        }

        $transaction->load('client');

        return view('client.receipt', [
            'client' => $transaction->client ?? $user,
            'transaction' => $transaction,
        ]);
    }

    public function initializePaystack(Request $request, PaystackService $paystack): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:100', 'max:10000000'],
        ]);

        $client = $request->user()->workspaceOwner();
        $amount = round((float) $data['amount'], 2);
        $reference = 'REF-'.now()->timestamp.'-'.$client->id.'-'.random_int(100, 999);

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => $reference,
            'amount' => $amount,
            'tokens_purchased' => (int) round($amount),
            'status' => 'Pending',
            'gateway' => 'paystack',
            'created_at' => now(),
        ]);

        $init = $paystack->initialize(
            $client->email,
            $amount,
            $reference,
            route('billing.verify'),
            $client->id
        );

        if (! $init['ok'] || empty($init['authorization_url'])) {
            Transaction::query()->where('reference', $reference)->update(['status' => 'failed']);

            return back()->withErrors(['amount' => $init['message'] ?? 'Could not initialize Paystack checkout.']);
        }

        return redirect()->away($init['authorization_url']);
    }

    public function verifyPaystack(Request $request, PaystackService $paystack): RedirectResponse
    {
        $reference = (string) $request->query('reference', '');
        if ($reference === '') {
            return redirect()->route('billing.index')->withErrors(['billing' => 'Missing payment reference.']);
        }

        $tx = Transaction::query()
            ->where('reference', $reference)
            ->where('client_id', $request->user()->workspaceOwner()->id)
            ->first();

        if (! $tx) {
            return redirect()->route('billing.index')->withErrors(['billing' => 'Transaction not found.']);
        }

        if (strtolower((string) $tx->status) === 'success') {
            return redirect()->route('billing.index')->with('status', 'Payment already verified and credited.');
        }

        $result = $paystack->verify($reference);
        if (! $result['ok']) {
            return redirect()->route('billing.index')->withErrors(['billing' => $result['message'] ?? 'Payment verification failed.']);
        }

        $creditAmount = (int) round((float) ($result['amount'] ?? $tx->amount));

        DB::transaction(function () use ($tx, $creditAmount): void {
            $lockedTx = Transaction::query()->whereKey($tx->id)->lockForUpdate()->first();
            if (! $lockedTx || strtolower((string) $lockedTx->status) === 'success') {
                return;
            }

            $lockedTx->update([
                'status' => 'success',
                'tokens_purchased' => $creditAmount,
            ]);

            Client::query()->whereKey($lockedTx->client_id)->increment('token_balance', $creditAmount);
        });

        return redirect()->route('billing.index')->with('status', "Wallet credited with ₦{$creditAmount} successfully.");
    }

    public function initializeRexpay(Request $request, RexpayService $rexpay): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:100', 'max:10000000'],
        ]);

        $client = $request->user()->workspaceOwner();
        $amount = round((float) $data['amount'], 2);
        // Compact 16-char strictly alphanumeric reference (prevents bank-switch/NIBSS truncation at >20-24 chars)
        $reference = 'RXPU'.strtoupper(bin2hex(random_bytes(6)));

        Transaction::create([
            'client_id' => $client->id,
            'type' => 'credit',
            'reference' => $reference,
            'amount' => $amount,
            'tokens_purchased' => (int) round($amount),
            'status' => 'Pending',
            'gateway' => 'rexpay',
            'notes' => 'Wallet top-up via RexPay checkout',
            'created_at' => now(),
        ]);

        $init = $rexpay->initialize(
            (string) $client->email,
            $amount,
            $reference,
            route('billing.rexpay.callback'),
            $client->id,
            route('rexpay.webhook'),
            $client->business_name ?: $client->name
        );

        if (! $init['ok'] || empty($init['authorization_url'])) {
            Transaction::query()->where('reference', $reference)->update(['status' => 'failed']);
            $msg = $init['message'] ?? 'Could not initialize RexPay checkout.';

            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return back()->withErrors(['amount' => $msg]);
        }

        $request->session()->put('pending_rexpay_reference', $reference);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'reference' => $reference,
                'redirect' => $init['authorization_url'],
            ]);
        }

        return redirect()->away($init['authorization_url']);
    }

    public function verifyRexpay(Request $request, RexpayService $rexpay): RedirectResponse
    {
        $reference = trim((string) (
            $request->query('reference')
            ?: $request->query('transactionReference')
            ?: $request->query('trxref')
            ?: session('pending_rexpay_reference', '')
        ));

        if ($reference === '') {
            return redirect()->route('billing.index')->withErrors(['billing' => 'Missing RexPay payment reference.']);
        }

        $workspace = $request->user()->workspaceOwner();
        $tx = Transaction::query()
            ->where('reference', $reference)
            ->where('client_id', $workspace->id)
            ->where('gateway', 'rexpay')
            ->first();

        if (! $tx) {
            return redirect()->route('billing.index')->withErrors(['billing' => 'RexPay transaction not found.']);
        }

        if (strtolower((string) $tx->status) === 'success') {
            $request->session()->forget('pending_rexpay_reference');

            return redirect()->route('billing.index')->with('status', 'RexPay payment already verified and credited.');
        }

        $result = $rexpay->verify($reference);
        if (! $result['ok']) {
            if (! empty($result['terminal_failed'])) {
                if (strtolower((string) $tx->status) === 'pending') {
                    $tx->update(['status' => 'failed']);
                }
                if (session('pending_rexpay_reference') === $reference) {
                    $request->session()->forget('pending_rexpay_reference');
                }
            }

            $statusLabel = trim((string) ($result['status'] ?? 'pending'));
            $detail = trim((string) ($result['message'] ?? 'Payment not yet confirmed by RexPay.'));

            return redirect()->route('billing.index')->withErrors([
                'billing' => "{$detail} (RexPay status: {$statusLabel}).",
            ]);
        }

        $settled = $rexpay->settleTransaction($tx, $result);
        if (empty($settled['settled']) && empty($settled['already_settled'])) {
            return redirect()->route('billing.index')->withErrors(['billing' => $settled['message']]);
        }

        $request->session()->forget('pending_rexpay_reference');

        return redirect()->route('billing.index')->with('status', $settled['message']);
    }

    public function rexpayStatus(Request $request, RexpayService $rexpay): JsonResponse
    {
        $reference = trim((string) (
            $request->query('reference')
            ?: $request->query('ref')
            ?: session('pending_rexpay_reference', '')
        ));

        if ($reference === '') {
            return response()->json(['ok' => false, 'status' => 'missing', 'message' => 'No pending RexPay reference.']);
        }

        $workspace = $request->user()->workspaceOwner();
        $tx = Transaction::query()
            ->where('reference', $reference)
            ->where('client_id', $workspace->id)
            ->where('gateway', 'rexpay')
            ->first();

        if (! $tx) {
            return response()->json(['ok' => false, 'status' => 'not_found', 'message' => 'Transaction not found.'], 404);
        }

        if (strtolower((string) $tx->status) === 'success') {
            $request->session()->forget('pending_rexpay_reference');

            return response()->json([
                'ok' => true,
                'status' => 'success',
                'message' => 'Payment confirmed.',
                'balance' => round((float) ($workspace->fresh()?->token_balance ?? $workspace->token_balance), 2),
                'redirect' => route('billing.index'),
            ]);
        }

        $result = $rexpay->verify($reference);
        if (! $result['ok']) {
            $isFailed = ! empty($result['terminal_failed']);
            if ($isFailed) {
                if (strtolower((string) $tx->status) === 'pending') {
                    $tx->update(['status' => 'failed']);
                }
                if (session('pending_rexpay_reference') === $reference) {
                    $request->session()->forget('pending_rexpay_reference');
                }
            }

            return response()->json([
                'ok' => false,
                'status' => $isFailed ? 'failed' : strtolower((string) ($result['status'] ?? 'pending')),
                'message' => $result['message'] ?? 'Awaiting confirmation from RexPay...',
            ]);
        }

        $settled = $rexpay->settleTransaction($tx, $result);
        if (! empty($settled['settled']) || ! empty($settled['already_settled'])) {
            $request->session()->forget('pending_rexpay_reference');

            return response()->json([
                'ok' => true,
                'status' => 'success',
                'message' => $settled['message'],
                'balance' => round((float) ($workspace->fresh()?->token_balance ?? $workspace->token_balance), 2),
                'redirect' => route('billing.index'),
            ]);
        }

        return response()->json([
            'ok' => false,
            'status' => ! empty($settled['partial']) ? 'partial' : 'pending',
            'message' => $settled['message'],
        ]);
    }
}
