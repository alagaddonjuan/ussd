<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function profile(Request $request): View
    {
        return view('client.settings-profile', ['client' => $request->user()]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $client = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sender_id' => ['nullable', 'string', 'max:20'],
            'low_balance_threshold' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ]);

        $updates = [
            'name' => $data['name'],
            'sender_id' => $data['sender_id'] ?? null,
        ];

        if (array_key_exists('low_balance_threshold', $data) && $data['low_balance_threshold'] !== null) {
            $updates['low_balance_threshold'] = round((float) $data['low_balance_threshold'], 2);
            $updates['low_balance_notified_at'] = null;
        }

        if (! empty($data['password'])) {
            $updates['password'] = Hash::make($data['password']);
        }

        $client->update($updates);

        return back()->with('status', 'Profile settings updated.');
    }

    public function uploadKyc(Request $request): RedirectResponse
    {
        $client = $request->user();

        $data = $request->validate([
            'kyc_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'kyc_notes' => ['nullable', 'string', 'max:500'],
        ]);

        if ($client->kyc_document_path && Storage::disk('local')->exists($client->kyc_document_path)) {
            Storage::disk('local')->delete($client->kyc_document_path);
        }

        $path = $data['kyc_document']->store("kyc/{$client->id}", 'local');

        $client->update([
            'kyc_document_path' => $path,
            'kyc_submitted_at' => now(),
            'kyc_status' => $client->kyc_status === 'approved' ? 'approved' : 'pending',
            'kyc_notes' => $data['kyc_notes'] ?? $client->kyc_notes,
        ]);

        return back()->with('status', 'KYC document uploaded successfully. Verification is now pending review.');
    }

    public function security(Request $request, TwoFactorService $twoFactor): View
    {
        $client = $request->user();
        $pendingSecret = $request->session()->get('2fa_setup_secret');
        $qrSvg = $pendingSecret ? $twoFactor->getQrCodeSvg($client->email, $pendingSecret) : null;
        $passkeys = $client->passkeys()->orderByDesc('id')->get();

        return view('client.settings-security', compact('client', 'pendingSecret', 'qrSvg', 'passkeys'));
    }

    public function generateTwoFactor(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $secret = $twoFactor->generateSecret();
        $request->session()->put('2fa_setup_secret', $secret);

        return redirect()->route('settings.security')
            ->with('status', 'Scan the QR code below with your authenticator app, then enter the 6-digit code to activate 2FA.');
    }

    public function enableTwoFactor(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'min:6', 'max:10'],
        ]);

        $secret = (string) $request->session()->get('2fa_setup_secret', '');
        if ($secret === '' || ! $twoFactor->verifyCode($secret, $data['code'])) {
            return back()->withErrors(['code' => 'Invalid 6-digit authenticator code.']);
        }

        $request->user()->update([
            'two_fa_secret' => $secret,
            'is_2fa_enabled' => true,
        ]);

        $request->session()->forget('2fa_setup_secret');

        return redirect()->route('settings.security')->with('status', 'Two-factor authentication is now enabled.');
    }

    public function disableTwoFactor(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $client = $request->user();

        $data = $request->validate([
            'code' => ['required', 'string', 'min:6', 'max:10'],
        ]);

        if (! $client->two_fa_secret || ! $twoFactor->verifyCode($client->two_fa_secret, $data['code'])) {
            return back()->withErrors(['disable_code' => 'Invalid 2FA code. Could not disable 2FA.']);
        }

        $client->update([
            'two_fa_secret' => null,
            'is_2fa_enabled' => false,
        ]);

        return redirect()->route('settings.security')->with('status', 'Two-factor authentication has been disabled.');
    }
}
