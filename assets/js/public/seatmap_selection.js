// public/js/public/seatmap_selection.js

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('dynamic-booking-form') || document.querySelector('.settings-form-layout');
    if (!form) return;

    const seatInputs = Array.from(form.querySelectorAll('[data-seat-input]'));
    const maxSeats = Math.max(1, seatInputs.length);
    const summaryBadge = document.getElementById('js-summary-seat-badge');

    function syncSeatInputs() {
        const checkedBoxes = Array.from(form.querySelectorAll('.js-seat-btn:checked'));

        // Si on dépasse maxSeats (ex: 1 place au guichet), décocher les plus anciens
        while (checkedBoxes.length > maxSeats) {
            const oldest = checkedBoxes.shift();
            if (oldest) oldest.checked = false;
        }

        const selectedLabels = [];
        checkedBoxes.forEach((chk, index) => {
            const labelEl = form.querySelector(`label[for="${chk.id}"]`);
            const labelText = labelEl?.querySelector('.-number')?.textContent?.trim()
                || labelEl?.textContent?.trim()
                || chk.value;
            selectedLabels.push(labelText);

            if (seatInputs[index]) {
                seatInputs[index].value = labelText;
            }
        });

        // Vider les inputs cachés restants
        for (let i = selectedLabels.length; i < seatInputs.length; i++) {
            seatInputs[i].value = '';
        }

        if (summaryBadge) {
            if (selectedLabels.length === 0) {
                summaryBadge.textContent = 'Aucun choisi';
                summaryBadge.className = 'font-bold text-danger-color';
            } else {
                summaryBadge.textContent = `N° ${selectedLabels.join(', ')}`;
                summaryBadge.className = 'font-bold text-success';
            }
        }
    }

    form.addEventListener('change', (e) => {
        if (e.target.classList.contains('js-seat-btn')) {
            syncSeatInputs();
        }
    });

    syncSeatInputs();
});
