// public/js/admin/ticket-cancel-modal.js

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('js-cancel-ticket-modal');
    const modalRefEl = document.getElementById('js-modal-ticket-ref');
    const modalPassengerEl = document.getElementById('js-modal-ticket-passenger');
    const modalSeatEl = document.getElementById('js-modal-ticket-seat');
    const modalPriceEl = document.getElementById('js-modal-ticket-price');
    const modalPenaltyEl = document.getElementById('js-modal-ticket-penalty');
    const modalRefundEl = document.getElementById('js-modal-ticket-refund');
    const btnCancel = document.getElementById('js-btn-close-ticket-modal');
    const btnConfirm = document.getElementById('js-btn-confirm-ticket-cancel');
    let pendingUrl = null;

    document.querySelectorAll('.js-open-cancel-ticket-modal').forEach((link) => {
        link.addEventListener('click', (e) => {
            e.preventDefault();
            pendingUrl = link.getAttribute('href');
            if (!pendingUrl || !modal) return;

            if (modalRefEl) modalRefEl.textContent = link.dataset.ref || '';
            if (modalPassengerEl) modalPassengerEl.textContent = link.dataset.passenger || '';
            if (modalSeatEl) modalSeatEl.textContent = link.dataset.seat || '';
            if (modalPriceEl) modalPriceEl.textContent = link.dataset.price || '-';
            if (modalPenaltyEl) modalPenaltyEl.textContent = link.dataset.penalty || '-';
            if (modalRefundEl) modalRefundEl.textContent = link.dataset.refund || '-';
            modal.classList.remove('is-hidden');
        });
    });

    btnCancel?.addEventListener('click', () => {
        pendingUrl = null;
        modal?.classList.add('is-hidden');
    });

    modal?.addEventListener('click', (e) => {
        if (e.target === modal) {
            pendingUrl = null;
            modal.classList.add('is-hidden');
        }
    });

    btnConfirm?.addEventListener('click', () => {
        if (!pendingUrl) return;
        btnConfirm.disabled = true;
        window.location.href = pendingUrl;
    });
});
