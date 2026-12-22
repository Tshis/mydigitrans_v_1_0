document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('trip-plan-form');
    const modal = document.getElementById('tripAlertModal');
    const messageEl = document.getElementById('tripAlertMessage');
    const closeBtn = document.getElementById('tripAlertCloseBtn');

    function showTripAlert(msg) {
        if (modal && messageEl) {
            messageEl.textContent = msg;
            modal.classList.add('is-open');
        } else {
            alert(msg);
        }
    }

    if (closeBtn && modal) {
        closeBtn.addEventListener('click', () => modal.classList.remove('is-open'));
        modal.addEventListener('click', (e) => {
            if (e.target === modal) modal.classList.remove('is-open');
        });
    }

    if (form) {
        form.addEventListener('submit', (e) => {
            const depDate = document.querySelector('input[name="departureDate"]')?.value;
            const depTime = document.querySelector('input[name="departureTime"]')?.value;
            const arrDate = document.querySelector('input[name="arrivalDate"]')?.value;
            const arrTime = document.querySelector('input[name="arrivalTime"]')?.value;

            if (!depDate || !depTime || !arrDate || !arrTime) return;

            const departureDateTime = new Date(`${depDate}T${depTime}`);
            const arrivalDateTime = new Date(`${arrDate}T${arrTime}`);

            if (arrivalDateTime <= departureDateTime) {
                e.preventDefault();
                showTripAlert("La date et l'heure d'arrivée doivent être postérieures à celles du départ du bus.");
            }
        });
    }
});
