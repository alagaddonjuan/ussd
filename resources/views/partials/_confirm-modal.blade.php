<div id="q4-confirm-modal" class="hidden fixed inset-0 z-[90] flex items-center justify-center bg-black/55 backdrop-blur-[2px] p-4" role="dialog" aria-modal="true" aria-labelledby="q4-confirm-title">
    <div class="box w-full max-w-md border border-n30 bg-n0 p-6 shadow-2xl">
        <div class="flex items-start justify-between gap-3 bb-dashed pb-4 mb-4">
            <div class="flex items-center gap-3">
                <span id="q4-confirm-icon-wrap" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-error/15 text-error">
                    <i id="q4-confirm-icon" class="las la-exclamation-triangle text-xl"></i>
                </span>
                <div>
                    <h5 id="q4-confirm-title" class="h5">Confirm Action</h5>
                    <p class="text-[11px] text-n100">Please review before continuing</p>
                </div>
            </div>
            <button type="button" id="q4-confirm-close" class="text-n100 hover:text-error" aria-label="Close confirmation dialog">
                <i class="las la-times text-xl"></i>
            </button>
        </div>

        <p id="q4-confirm-message" class="text-xs sm:text-sm leading-relaxed text-n200 dark:text-slate-200 mb-6"></p>

        <div class="flex items-center justify-end gap-2">
            <button type="button" id="q4-confirm-cancel" class="btn-outline py-2 px-4 text-xs">Cancel</button>
            <button type="button" id="q4-confirm-accept" class="btn-error py-2 px-5 text-xs">Confirm</button>
        </div>
    </div>
</div>

@push('page-js')
<script>
(function () {
    if (window.__q4ConfirmModalBound) return;
    window.__q4ConfirmModalBound = true;

    const modal = document.getElementById('q4-confirm-modal');
    const titleEl = document.getElementById('q4-confirm-title');
    const messageEl = document.getElementById('q4-confirm-message');
    const iconWrap = document.getElementById('q4-confirm-icon-wrap');
    const iconEl = document.getElementById('q4-confirm-icon');
    const acceptBtn = document.getElementById('q4-confirm-accept');
    const cancelBtns = [
        document.getElementById('q4-confirm-cancel'),
        document.getElementById('q4-confirm-close'),
    ];

    let pendingForm = null;
    let pendingSubmitter = null;

    function openConfirmModal(options) {
        if (!modal) return;
        const tone = options.tone === 'primary' ? 'primary' : 'danger';

        if (titleEl) titleEl.textContent = options.title || 'Confirm Action';
        if (messageEl) messageEl.textContent = options.message || 'Are you sure you want to continue?';
        if (acceptBtn) {
            acceptBtn.textContent = options.label || (tone === 'danger' ? 'Yes, Delete' : 'Yes, Continue');
            acceptBtn.className = tone === 'danger'
                ? 'btn-error py-2 px-5 text-xs'
                : 'btn-primary py-2 px-5 text-xs';
        }
        if (iconWrap && iconEl) {
            iconWrap.className = tone === 'danger'
                ? 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-error/15 text-error'
                : 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-primary/15 text-primary';
            iconEl.className = tone === 'danger'
                ? 'las la-exclamation-triangle text-xl'
                : 'las la-question-circle text-xl';
        }

        modal.classList.remove('hidden');
        acceptBtn && acceptBtn.focus();
    }

    function closeConfirmModal() {
        modal && modal.classList.add('hidden');
        pendingForm = null;
        pendingSubmitter = null;
    }

    cancelBtns.forEach((btn) => btn && btn.addEventListener('click', closeConfirmModal));
    modal && modal.addEventListener('click', (e) => {
        if (e.target === modal) closeConfirmModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) closeConfirmModal();
    });

    function checkConditionalSelect(trigger) {
        const cond = trigger.dataset.confirmIfSelect;
        if (!cond) return true;
        const eqIdx = cond.indexOf('=');
        if (eqIdx === -1) return true;
        const selector = cond.slice(0, eqIdx).trim();
        const expected = cond.slice(eqIdx + 1).trim();
        const target = document.querySelector(selector);
        return target ? String(target.value) === expected : true;
    }

    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;

        const submitter = e.submitter || null;
        if (form.dataset.q4Confirmed === '1') {
            delete form.dataset.q4Confirmed;
            return;
        }

        const msg = (submitter && submitter.dataset.confirm) || form.dataset.confirm;
        if (!msg) return;

        const sourceEl = (submitter && submitter.dataset.confirm) ? submitter : form;
        if (!checkConditionalSelect(sourceEl)) return;

        e.preventDefault();
        pendingForm = form;
        pendingSubmitter = submitter;

        openConfirmModal({
            message: msg,
            title: sourceEl.dataset.confirmTitle || 'Confirm Action',
            label: sourceEl.dataset.confirmLabel || '',
            tone: sourceEl.dataset.confirmTone || 'danger',
        });
    });

    acceptBtn && acceptBtn.addEventListener('click', () => {
        if (!pendingForm) {
            closeConfirmModal();
            return;
        }
        const formToSubmit = pendingForm;
        const submitterToUse = pendingSubmitter;
        closeConfirmModal();

        const confirmedEvent = new CustomEvent('q4:confirmed', {
            cancelable: true,
            detail: { submitter: submitterToUse },
        });
        if (!formToSubmit.dispatchEvent(confirmedEvent)) {
            return;
        }

        formToSubmit.dataset.q4Confirmed = '1';
        if (submitterToUse && typeof formToSubmit.requestSubmit === 'function') {
            formToSubmit.requestSubmit(submitterToUse);
        } else {
            formToSubmit.submit();
        }
    });
})();
</script>
@endpush
