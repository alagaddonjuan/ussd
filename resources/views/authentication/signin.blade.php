@extends('authentication.layout')
@section('title', 'Sign In — ' . config('app.name'))

@section('header-action')
    <a href="{{ route('register') }}"
        class="rounded-full bg-[#0878F8] px-4 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-[#0B3A75] transition-colors">
        Create Account
    </a>
@endsection

@section('auth-content')
<div class="w-full max-w-[1040px] auth-frosted-panel rounded-3xl overflow-hidden grid grid-cols-12">
    @include('authentication._brand-panel', [
        'badge' => 'Q4I Client & Admin Console',
        'heading' => 'Control USSD Menus, SMS & Wallet Billing in Real Time.',
        'subtext' => 'Access your visual & text USSD builder, session duration logs, developer API keys, and Paystack top-ups from one unified glass workspace.',
    ])

    <div class="col-span-12 lg:col-span-7 p-6 sm:p-10 lg:p-12 flex flex-col justify-center">
        <div class="mb-6">
            <span class="inline-block rounded-full bg-[#0878F8]/10 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[#0878F8] mb-3">
                Secure Portal Login
            </span>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-[#0B3A75] dark:text-white">Welcome Back</h1>
            <p class="mt-1.5 text-sm text-slate-600 dark:text-slate-300">
                Sign in to manage your USSD menus, messaging, and wallet balance.
            </p>
        </div>

        @include('partials._alerts')

        <form method="POST" action="{{ route('login.submit') }}" class="space-y-5">
            @csrf

            <div>
                <label for="email" class="block text-xs font-bold uppercase tracking-wider text-[#0B3A75] dark:text-slate-200 mb-2">
                    Email Address
                </label>
                <div class="relative">
                    <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-[#0878F8]">
                        <i class="las la-envelope text-lg"></i>
                    </span>
                    <input type="email" name="email" id="email" value="{{ old('email') }}" required autofocus
                        class="auth-glass-input w-full rounded-2xl pl-11 pr-4 py-3 text-sm"
                        placeholder="you@company.com" />
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-2">
                    <label for="password" class="block text-xs font-bold uppercase tracking-wider text-[#0B3A75] dark:text-slate-200">
                        Password
                    </label>
                    <a href="{{ route('password.request') }}" class="text-xs font-semibold text-[#0878F8] hover:underline">
                        Forgot Password?
                    </a>
                </div>
                <div class="relative">
                    <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-[#0878F8]">
                        <i class="las la-lock text-lg"></i>
                    </span>
                    <input type="password" name="password" id="password" required
                        class="auth-glass-input w-full rounded-2xl pl-11 pr-11 py-3 text-sm"
                        placeholder="Enter your password" />
                    <button type="button" onclick="toggleAuthPassword('password', this)"
                        aria-label="Toggle password visibility"
                        class="absolute right-3.5 top-1/2 -translate-y-1/2 text-slate-500 hover:text-[#0878F8] cursor-pointer">
                        <i class="las la-eye text-lg"></i>
                    </button>
                </div>
            </div>

            <button type="submit"
                class="w-full rounded-2xl bg-gradient-to-r from-[#0878F8] to-[#0B3A75] px-6 py-3.5 text-sm font-bold text-white shadow-lg shadow-[#0878F8]/30 hover:opacity-95 transition-all cursor-pointer">
                Sign In to Console <i class="las la-arrow-right ml-1"></i>
            </button>
        </form>

        <div class="mt-4 pt-4 border-t border-slate-200/70 dark:border-slate-700/60">
            <button type="button" id="passkey-signin-btn"
                class="w-full rounded-2xl border border-[#0878F8]/30 bg-[#0878F8]/5 hover:bg-[#0878F8]/10 px-6 py-3 text-sm font-bold text-[#0B3A75] dark:text-[#22C7F8] transition-all cursor-pointer flex items-center justify-center gap-2">
                <i class="las la-fingerprint text-lg text-[#0878F8]"></i>
                <span>Sign In with Passkey (Biometric / Key)</span>
            </button>
            <p id="passkey-signin-status" class="hidden mt-2 text-center text-xs font-medium"></p>
        </div>

        <p class="mt-6 text-center text-sm text-slate-600 dark:text-slate-300">
            Don&apos;t have an account yet?
            <a class="font-bold text-[#0878F8] hover:underline" href="{{ route('register') }}">Create Client Account</a>
        </p>
    </div>
</div>
@endsection

@push('page-js')
@include('partials._passkey-js')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('passkey-signin-btn');
    const statusEl = document.getElementById('passkey-signin-status');
    const emailInput = document.getElementById('email');
    if (!btn) return;

    const showStatus = (msg, isError = false) => {
        if (!statusEl) return;
        statusEl.textContent = msg;
        statusEl.classList.remove('hidden', 'text-error', 'text-[#10B981]', 'text-n100');
        statusEl.classList.add(isError ? 'text-error' : 'text-[#0878F8]');
    };

    if (!window.q4WebAuthn.supported()) {
        btn.disabled = true;
        btn.classList.add('opacity-50', 'cursor-not-allowed');
        return;
    }

    btn.addEventListener('click', async () => {
        btn.disabled = true;
        showStatus('Waiting for your device passkey prompt...');
        try {
            const optRes = await fetch(@json(route('passkey.login.options')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': window.q4WebAuthn.csrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({ email: (emailInput?.value || '').trim() }),
            });
            const optData = await optRes.json();
            if (!optRes.ok || !optData.ok) {
                throw new Error(optData.message || 'Unable to initialize passkey challenge.');
            }

            const pubOpts = {
                ...optData.options,
                challenge: window.q4WebAuthn.b64uToBuf(optData.options.challenge),
                allowCredentials: (optData.options.allowCredentials || []).map((c) => ({
                    ...c,
                    id: window.q4WebAuthn.b64uToBuf(c.id),
                })),
            };

            const assertion = await navigator.credentials.get({ publicKey: pubOpts });
            if (!assertion) throw new Error('No passkey was selected.');

            const payload = {
                id: assertion.id,
                rawId: window.q4WebAuthn.bufToB64u(assertion.rawId),
                response: {
                    clientDataJSON: window.q4WebAuthn.bufToB64u(assertion.response.clientDataJSON),
                    authenticatorData: window.q4WebAuthn.bufToB64u(assertion.response.authenticatorData),
                    signature: window.q4WebAuthn.bufToB64u(assertion.response.signature),
                    userHandle: assertion.response.userHandle ? window.q4WebAuthn.bufToB64u(assertion.response.userHandle) : null,
                },
            };

            const verifyRes = await fetch(@json(route('passkey.login.verify')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': window.q4WebAuthn.csrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify(payload),
            });
            const verifyData = await verifyRes.json();
            if (!verifyRes.ok || !verifyData.ok) {
                throw new Error(verifyData.message || 'Passkey sign-in failed.');
            }

            window.location.href = verifyData.redirect || @json(route('dashboard'));
        } catch (err) {
            showStatus(err && err.name === 'NotAllowedError'
                ? 'Passkey verification was cancelled or timed out.'
                : (err.message || 'Passkey sign-in failed.'), true);
            btn.disabled = false;
        }
    });
});
</script>
@endpush
