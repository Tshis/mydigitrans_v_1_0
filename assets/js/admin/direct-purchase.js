// public/js/admin/direct-purchase.js

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('dynamic-booking-form');
    if (!form) return;

    const pricingMatrix = JSON.parse(form.dataset.pricing || '{}');
    const fareCategories = JSON.parse(form.dataset.fares || '{}');
    const currencyCode = form.dataset.currencyCode || 'CDF';

    const depSelect = document.getElementById('departure-stop');
    const arrSelect = document.getElementById('arrival-stop');
    const summarySeatBadge = document.getElementById('js-summary-seat-badge');
    const summaryFare = document.getElementById('summary-fare-type');
    const summaryTotal = document.getElementById('summary-total-price');

    // Verrouiller les arrêts d'arrivée antérieurs ou égaux à l'arrêt de départ
    function enforceStopOrder() {
        if (!depSelect || !arrSelect) return;
        const depOption = depSelect.options[depSelect.selectedIndex];
        const depOrder = parseInt(depOption?.dataset.order || '0', 10);

        let firstValidIndex = -1;
        Array.from(arrSelect.options).forEach((opt, idx) => {
            const arrOrder = parseInt(opt.dataset.order || '0', 10);
            const isInvalid = arrOrder <= depOrder;
            opt.disabled = isInvalid;
            if (!isInvalid && firstValidIndex === -1) {
                firstValidIndex = idx;
            }
        });

        const currentArrOrder = parseInt(arrSelect.options[arrSelect.selectedIndex]?.dataset.order || '0', 10);
        if (currentArrOrder <= depOrder && firstValidIndex !== -1) {
            arrSelect.selectedIndex = firstValidIndex;
        }
    }

    function updateSummary() {
        enforceStopOrder();

        const checkedSeats = Array.from(form.querySelectorAll('.js-seat-btn:checked'));
        const key = `${depSelect?.value}-${arrSelect?.value}`;
        const base = parseFloat(pricingMatrix[key] || 0);
        const vipExtra = parseFloat(fareCategories.vip || 0);

        let total = 0;
        let hasVip = false;
        const seatLabels = [];

        checkedSeats.forEach((chk) => {
            const labelEl = form.querySelector(`label[for="${chk.id}"]`);
            const labelNum = labelEl?.querySelector('.-number')?.textContent?.trim() || labelEl?.textContent?.trim() || chk.value;
            seatLabels.push(labelNum);

            const isVip = labelEl && labelEl.dataset.type === 'vip';
            if (isVip) hasVip = true;
            total += base + (isVip ? vipExtra : 0);
        });

        // Synchronisation explicite avec l'input caché Symfony booking[seats][0]
        const hiddenSeatInput = document.getElementById('js-selected-seat-input') || form.querySelector('[data-seat-input="0"]');
        if (hiddenSeatInput) {
            hiddenSeatInput.value = seatLabels.length > 0 ? seatLabels[0] : '';
        }

        if (summarySeatBadge) {
            if (seatLabels.length === 0) {
                summarySeatBadge.textContent = 'Aucun choisi';
                summarySeatBadge.className = 'font-bold text-danger-color';
            } else {
                summarySeatBadge.textContent = `N° ${seatLabels.join(', ')}`;
                summarySeatBadge.className = 'font-bold text-success';
            }
        }

        if (summaryFare) {
            summaryFare.textContent = seatLabels.length === 0 ? 'Standard' : (hasVip ? 'VIP / Mixte' : 'Standard');
        }

        if (summaryTotal) {
            summaryTotal.textContent = `${total.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${currencyCode}`;
        }
    }

    form.addEventListener('change', (e) => {
        if (e.target.classList.contains('js-seat-btn') || e.target === depSelect || e.target === arrSelect) {
            updateSummary();
        }
    });

    updateSummary();
});
