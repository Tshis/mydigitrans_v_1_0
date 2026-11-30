// public/js/admin/session-close.js

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('session-close-form');
    const openModalBtn = document.getElementById('btn-open-close-modal');
    const modal = document.getElementById('closeSessionModal');
    const cancelBtn = document.getElementById('btn-cancel-close-modal');
    const confirmBtn = document.getElementById('btn-confirm-close-modal');
    const declaredInput = form?.querySelector('input[name^="physical_balances["]');
    const modalSummary = document.getElementById('js-close-modal-summary');

    if (!form || !openModalBtn || !modal) return;

    openModalBtn.addEventListener('click', (e) => {
        e.preventDefault();
        if (!form.reportValidity()) return;

        if (declaredInput && modalSummary) {
            const expected = parseFloat(declaredInput.dataset.expected || '0');
            const declared = parseFloat(declaredInput.value || '0');
            const currency = declaredInput.dataset.currency || '';
            const diff = declared - expected;

            const fmtDeclared = declared.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const fmtExpected = expected.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            if (Math.abs(diff) >= 0.01) {
                const fmtDiff = diff.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2, signDisplay: 'always' });
                modalSummary.innerHTML = `Montant déclaré : <strong>${fmtDeclared} ${currency}</strong> (Attendu : ${fmtExpected} ${currency}).<br><span class="text-danger font-bold">Attention : écart constaté de ${fmtDiff} ${currency}. Vérifiez votre saisie avant de confirmer.</span>`;
            } else {
                modalSummary.innerHTML = `Montant déclaré : <strong>${fmtDeclared} ${currency}</strong> (Conforme au solde attendu).`;
            }
        }

        modal.classList.add('is-open');
    });

    cancelBtn?.addEventListener('click', (e) => {
        e.preventDefault();
        modal.classList.remove('is-open');
    });

    modal.addEventListener('click', (e) => {
        if (e.target === modal) {
            modal.classList.remove('is-open');
        }
    });

    confirmBtn?.addEventListener('click', (e) => {
        e.preventDefault();
        confirmBtn.disabled = true;
        form.submit();
    });
});
