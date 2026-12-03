// public/js/modal.js

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.js-modal-open').forEach((btn) => {
        btn.addEventListener('click', () => {
            const modal = document.getElementById(btn.dataset.modalTarget);
            if (modal) modal.classList.add('is-open');
        });
    });

    document.querySelectorAll('.js-modal-close').forEach((btn) => {
        btn.addEventListener('click', () => {
            const modal = btn.closest('.modal');
            if (modal) modal.classList.remove('is-open');
        });
    });
});
