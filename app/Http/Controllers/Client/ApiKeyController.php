<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ApiKeyController extends Controller
{
    public function index(Request $request): View
    {
        $client = $request->user()->workspaceOwner();
        $apiKeys = ApiKey::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->get();

        $apiRequestLogs = \App\Models\ApiRequestLog::query()
            ->with('apiKey')
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return view('client.api-keys', compact('client', 'apiKeys', 'apiRequestLogs'));
    }

    public function store(Request $request): RedirectResponse
    {
        $client = $request->user()->workspaceOwner();

        $data = $request->validate([
            'key_name' => ['required', 'string', 'max:255'],
            'whitelisted_ips' => ['nullable', 'string', 'max:1000'],
            'scopes' => ['nullable', \Illuminate\Validation\Rule::in(['all', 'sms', 'airtime', 'sms,airtime'])],
            'rate_limit_per_min' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $plainKey = 'live_'.bin2hex(random_bytes(16));

        ApiKey::create([
            'client_id' => $client->id,
            'key_name' => $data['key_name'],
            'api_key' => $plainKey,
            'whitelisted_ips' => $data['whitelisted_ips'] ?? null,
            'scopes' => $data['scopes'] ?? 'all',
            'rate_limit_per_min' => (int) ($data['rate_limit_per_min'] ?? 60),
        ]);

        return back()->with('status', "New API key created: {$plainKey}");
    }

    public function update(Request $request, ApiKey $apiKey): RedirectResponse
    {
        $client = $request->user()->workspaceOwner();
        if ((int) $apiKey->client_id !== (int) $client->id) {
            abort(403);
        }

        $data = $request->validate([
            'whitelisted_ips' => ['nullable', 'string', 'max:1000'],
            'scopes' => ['nullable', \Illuminate\Validation\Rule::in(['all', 'sms', 'airtime', 'sms,airtime'])],
            'rate_limit_per_min' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $updates = [
            'whitelisted_ips' => $data['whitelisted_ips'] ?? null,
        ];
        if (! empty($data['scopes'])) {
            $updates['scopes'] = $data['scopes'];
        }
        if (isset($data['rate_limit_per_min'])) {
            $updates['rate_limit_per_min'] = (int) $data['rate_limit_per_min'];
        }

        $apiKey->update($updates);

        return back()->with('status', "Updated security controls for {$apiKey->key_name}.");
    }

    public function destroy(Request $request, ApiKey $apiKey): RedirectResponse
    {
        $client = $request->user()->workspaceOwner();
        if ((int) $apiKey->client_id !== (int) $client->id) {
            abort(403);
        }

        $apiKey->delete();

        return back()->with('status', 'API key revoked.');
    }
}
