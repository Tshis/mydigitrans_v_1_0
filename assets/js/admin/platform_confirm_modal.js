document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('platformConfirmModal');
    const summaryEl = document.getElementById('platformConfirmSummary');
    const confirmBtn = document.getElementById('platformConfirmSubmitBtn');
    const cancelBtns = document.querySelectorAll('.js-close-confirm-modal');

    if (!modal || !confirmBtn) return;

    let pendingForm = null;

    document.querySelectorAll('form[data-confirm-modal="true"]').forEach((form) => {
        form.addEventListener('submit', (e) => {
            if (form.dataset.confirmed === '1') return;
            e.preventDefault();
            pendingForm = form;

            const amountInput = form.querySelector('input[name$="[amount]"], input[name$="[price]"]');
            const dateInput = form.querySelector('input[name$="[startAt]"]');
            const amountText = amountInput && amountInput.value ? `${parseFloat(amountInput.value).toFixed(2)} $` : '';
            const dateText = dateInput && dateInput.value ? ` • Activation prévue le ${dateInput.value.split('-').reverse().join('/')}` : '';

            if (summaryEl) {
                summaryEl.textContent = `${form.dataset.confirmMessage || 'Confirmez-vous cette opération financière ?'} ${amountText ? '(' + amountText + dateText + ')' : ''}`;
            }

            modal.classList.add('is-open');
        });
    });

    confirmBtn.addEventListener('click', () => {
        if (!pendingForm) return;
        pendingForm.dataset.confirmed = '1';
        modal.classList.remove('is-open');
        pendingForm.submit();
    });

    cancelBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            pendingForm = null;
            modal.classList.remove('is-open');
        });
    });
});
