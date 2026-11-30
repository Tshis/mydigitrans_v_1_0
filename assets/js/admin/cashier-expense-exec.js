// public/js/admin/cashier-expense-exec.js

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('js-disburse-modal');
    const modalRefEl = document.getElementById('js-modal-expense-ref');
    const modalLabelEl = document.getElementById('js-modal-expense-label');
    const modalAmountEl = document.getElementById('js-modal-expense-amount');
    const btnCancel = document.getElementById('js-btn-cancel-disburse');
    const btnConfirm = document.getElementById('js-btn-confirm-disburse');
    let pendingForm = null;

    document.querySelectorAll('.js-open-disburse-modal').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            pendingForm = btn.closest('form');
            if (!pendingForm || !modal) return;

            if (modalRefEl) modalRefEl.textContent = btn.dataset.ref || '';
            if (modalLabelEl) modalLabelEl.textContent = btn.dataset.label || '';
            if (modalAmountEl) modalAmountEl.textContent = btn.dataset.amount || '';
            modal.classList.remove('is-hidden');
        });
    });

    btnCancel?.addEventListener('click', () => {
        pendingForm = null;
        modal?.classList.add('is-hidden');
    });

    modal?.addEventListener('click', (e) => {
        if (e.target === modal) {
            pendingForm = null;
            modal.classList.add('is-hidden');
        }
    });

    btnConfirm?.addEventListener('click', () => {
        if (!pendingForm) return;
        btnConfirm.disabled = true;
        pendingForm.submit();
    });
});
