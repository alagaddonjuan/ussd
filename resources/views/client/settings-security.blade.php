@extends('layout.main')
@section('title', 'Security & 2FA — ' . config('app.name'))

@section('content')
<div class="main-inner">
    <div class="mb-6 lg:mb-8">
        <h2 class="h2">Security &amp; Two-Factor Authentication</h2>
    </div>

    <div class="grid grid-cols-12 gap-6">
        <div class="box col-span-12 lg:col-span-6 border border-n30">
            <div class="bb-dashed pb-4 mb-6 flex items-center justify-between">
                <div>
                    <h4 class="h4">Passkeys &amp; Biometric Login</h4>
                    <p class="text-sm text-n100 mt-1">Sign in instantly using Face ID, Touch ID, Windows Hello, or a hardware security key.</p>
                </div>
                <span class="rounded-full px-3 py-1 text-xs font-semibold {{ ($passkeys ?? collect())->isNotEmpty() ? 'bg-[#10B981]/15 text-[#10B981]' : 'bg-primary/10 text-primary' }}">
                    {{ ($passkeys ?? collect())->count() }} Registered
                </span>
            </div>

            <div class="space-y-4 mb-6">
                <div class="flex flex-wrap gap-2 items-end">
                    <div class="flex-1 min-w-[180px]">
                        <label for="passkey_device_name" class="block font-medium mb-1.5 text-xs">Passkey Label (Optional)</label>
                        <input type="text" id="passkey_device_name" maxlength="120"
                            class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-2.5 text-sm"
                            placeholder="e.g. MacBook Touch ID or Office iPhone" />
                    </div>
                    <button type="button" id="register-passkey-btn" class="btn-primary py-2.5 px-5 text-xs">
                        <i class="las la-fingerprint text-base"></i>
                        <span>Add Passkey</span>
                    </button>
                </div>
                <div id="passkey-reg-feedback" class="hidden rounded-2xl px-4 py-2.5 text-xs font-medium"></div>
            </div>

            <div class="space-y-2.5">
                @forelse (($passkeys ?? collect()) as $pk)
                    <div class="rounded-2xl border border-n30 bg-primary/5 px-4 py-3 flex items-center justify-between gap-3">
                        <div>
                            <p class="font-semibold text-sm flex items-center gap-1.5">
                                <i class="las la-key text-primary"></i>
                                <span>{{ $pk->device_name }}</span>
                            </p>
                            <p class="text-[11px] text-n100 mt-0.5">
                                Added {{ optional($pk->created_at)->format('M j, Y') }}
                                &bull;
                                Last used: {{ $pk->last_used_at ? $pk->last_used_at->diffForHumans() : 'Never' }}
                            </p>
                        </div>
                        <form method="POST" action="{{ route('settings.passkeys.destroy', $pk) }}"
                            data-confirm="Remove passkey &ldquo;{{ $pk->device_name }}&rdquo;? You will still be able to sign in with password/2FA or other passkeys."
                            data-confirm-title="Remove Passkey"
                            data-confirm-label="Remove Passkey">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-error py-1 px-3 text-xs">Remove</button>
                        </form>
                    </div>
                @empty
                    <p class="text-xs text-n100 py-3">No passkeys registered yet. Add a passkey for one-tap biometric sign-in.</p>
                @endforelse
            </div>
        </div>

        <div class="box col-span-12 lg:col-span-6 border border-n30">
        <div class="bb-dashed pb-4 mb-6 flex items-center justify-between">
            <div>
                <h4 class="h4">Authenticator App (TOTP)</h4>
                <p class="text-sm text-n100 mt-1">Protect your account with Google Authenticator or Authy.</p>
            </div>
            <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $client->is_2fa_enabled ? 'bg-primary/10 text-primary' : 'bg-warning/10 text-warning' }}">
                {{ $client->is_2fa_enabled ? 'Enabled' : 'Disabled' }}
            </span>
        </div>

        @if (! $client->is_2fa_enabled)
            @if ($qrSvg && $pendingSecret)
                <div class="space-y-4">
                    <div class="inline-block rounded-2xl border border-n30 bg-white p-4">
                        {!! $qrSvg !!}
                    </div>
                    <p class="text-xs text-n100">Manual Setup Key: <code class="font-semibold text-primary">{{ $pendingSecret }}</code></p>

                    <form method="POST" action="{{ route('settings.2fa.enable') }}" class="flex flex-wrap gap-3 items-end">
                        @csrf
                        <div class="flex-1 min-w-[200px]">
                            <label for="code" class="block font-medium mb-2 text-sm">Enter 6-Digit Code to Confirm</label>
                            <input type="text" name="code" id="code" required
                                class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm" placeholder="000000" />
                        </div>
                        <button type="submit" class="btn-primary">Verify &amp; Enable 2FA</button>
                    </form>
                </div>
            @else
                <form method="POST" action="{{ route('settings.2fa.generate') }}">
                    @csrf
                    <button type="submit" class="btn-primary">
                        <i class="las la-qrcode"></i>
                        <span>Generate 2FA QR Code</span>
                    </button>
                </form>
            @endif
        @else
            <form method="POST" action="{{ route('settings.2fa.disable') }}" class="flex flex-wrap gap-3 items-end">
                @csrf
                <div class="flex-1 min-w-[200px]">
                    <label for="disable_code" class="block font-medium mb-2 text-sm">Enter Current 6-Digit Code to Disable 2FA</label>
                    <input type="text" name="code" id="disable_code" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm" placeholder="000000" />
                </div>
                <button type="submit" class="btn-error">Disable 2FA</button>
            </form>
        @endif
        </div>
    </div>
</div>
@endsection

@push('page-js')
@include('partials._passkey-js')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const regBtn = document.getElementById('register-passkey-btn');
    const nameInput = document.getElementById('passkey_device_name');
    const feedback = document.getElementById('passkey-reg-feedback');
    if (!regBtn) return;

    const showFeedback = (msg, isError = false) => {
        if (!feedback) return;
        feedback.textContent = msg;
        feedback.classList.remove('hidden', 'bg-error/15', 'text-error', 'bg-[#10B981]/15', 'text-[#10B981]');
        feedback.classList.add(isError ? 'bg-error/15' : 'bg-[#10B981]/15', isError ? 'text-error' : 'text-[#10B981]');
    };

    if (!window.q4WebAuthn.supported()) {
        showFeedback('Passkeys require a modern browser over HTTPS (or localhost).', true);
        regBtn.disabled = true;
        regBtn.classList.add('opacity-50');
        return;
    }

    regBtn.addEventListener('click', async () => {
        regBtn.disabled = true;
        showFeedback('Follow your browser prompt to save a Passkey...');
        try {
            const optRes = await fetch(@json(route('settings.passkeys.options')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': window.q4WebAuthn.csrfToken(),
                },
                credentials: 'same-origin',
            });
            const optData = await optRes.json();
            if (!optRes.ok || !optData.ok) {
                throw new Error(optData.message || 'Unable to start passkey registration.');
            }

            const opts = optData.options;
            const publicKey = {
                ...opts,
                challenge: window.q4WebAuthn.b64uToBuf(opts.challenge),
                user: {
                    ...opts.user,
                    id: window.q4WebAuthn.b64uToBuf(opts.user.id),
                },
                excludeCredentials: (opts.excludeCredentials || []).map((c) => ({
                    ...c,
                    id: window.q4WebAuthn.b64uToBuf(c.id),
                })),
            };

            const credential = await navigator.credentials.create({ publicKey });
            if (!credential) throw new Error('Passkey creation was cancelled.');

            const transports = typeof credential.response.getTransports === 'function'
                ? credential.response.getTransports()
                : [];

            const saveRes = await fetch(@json(route('settings.passkeys.store')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': window.q4WebAuthn.csrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    id: credential.id,
                    rawId: window.q4WebAuthn.bufToB64u(credential.rawId),
                    device_name: (nameInput?.value || '').trim(),
                    transports,
                    response: {
                        clientDataJSON: window.q4WebAuthn.bufToB64u(credential.response.clientDataJSON),
                        attestationObject: window.q4WebAuthn.bufToB64u(credential.response.attestationObject),
                    },
                }),
            });
            const saveData = await saveRes.json();
            if (!saveRes.ok || !saveData.ok) {
                throw new Error(saveData.message || 'Could not save passkey.');
            }

            window.location.reload();
        } catch (err) {
            showFeedback(err && err.name === 'NotAllowedError'
                ? 'Passkey registration was cancelled or timed out.'
                : (err.message || 'Unable to register passkey.'), true);
            regBtn.disabled = false;
        }
    });
});
</script>
@endpush
