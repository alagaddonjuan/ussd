<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasskeyCredential;
use App\Services\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PasskeyController extends Controller
{
    public function loginOptions(Request $request, PasskeyService $passkeys): JsonResponse
    {
        $email = $request->input('email');

        return response()->json([
            'ok' => true,
            'options' => $passkeys->beginLogin(is_string($email) ? $email : null, $request),
        ]);
    }

    public function loginVerify(Request $request, PasskeyService $passkeys): JsonResponse
    {
        try {
            $client = $passkeys->completeLogin($request, $request->all());
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $request->session()->forget('2fa_pending_client_id');
        Auth::login($client);
        $request->session()->regenerate();

        $redirectTo = $client->isAdmin() ? route('admin.dashboard') : route('dashboard');

        return response()->json([
            'ok' => true,
            'redirect' => $redirectTo,
        ]);
    }

    public function registerOptions(Request $request, PasskeyService $passkeys): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'options' => $passkeys->beginRegistration($request->user(), $request),
        ]);
    }

    public function registerStore(Request $request, PasskeyService $passkeys): JsonResponse
    {
        try {
            $credential = $passkeys->completeRegistration($request->user(), $request, $request->all());
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "Passkey \"{$credential->device_name}\" added to your account.",
            'passkey' => [
                'id' => $credential->id,
                'device_name' => $credential->device_name,
                'created_at' => optional($credential->created_at)->format('M j, Y g:i A'),
            ],
        ]);
    }

    public function destroy(Request $request, PasskeyCredential $passkey): RedirectResponse
    {
        if ((int) $passkey->client_id !== (int) $request->user()->id) {
            abort(403, 'You do not have permission to remove this passkey.');
        }

        $name = $passkey->device_name;
        $passkey->delete();

        return back()->with('status', "Removed passkey \"{$name}\".");
    }
}
