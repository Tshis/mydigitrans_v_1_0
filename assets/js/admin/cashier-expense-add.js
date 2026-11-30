// public/js/admin/cashier-expense-add.js

document.addEventListener('DOMContentLoaded', () => {
    const typeSelect = document.getElementById('expense-type-select') || document.querySelector('[name$="[type]"]');
    const branchWrapper = document.getElementById('branch-field-wrapper');
    const fundingWrapper = document.getElementById('funding-source-wrapper');
    const sourceSelect = document.getElementById('expense-funding-source') || document.querySelector('[name$="[fundingSource]"]');
    const cashWrapper = document.getElementById('cash-session-field-wrapper');
    const cashSelect = document.getElementById('expense-cash-session') || document.querySelector('[name$="[cashRegister]"]');

    const subscriptionDatesWrapper = document.getElementById('subscription-dates-wrapper');
    const validFromInput = document.getElementById('valid-from-input') || document.querySelector('[name$="[validFrom]"]');
    const validUntilInput = document.getElementById('valid-until-input') || document.querySelector('[name$="[validUntil]"]');

    if (!typeSelect) return;

    function toggleFormState() {
        const isSubscription = typeSelect.value === 'subscription';

        if (subscriptionDatesWrapper) {
            subscriptionDatesWrapper.classList.toggle('is-hidden', !isSubscription);
        }
        if (validFromInput) validFromInput.required = isSubscription;
        if (validUntilInput) validUntilInput.required = isSubscription;

        if (isSubscription) {
            branchWrapper?.classList.add('is-hidden');
            fundingWrapper?.classList.add('is-hidden');
            cashWrapper?.classList.add('is-hidden');

            if (sourceSelect) sourceSelect.value = 'bank';
            if (cashSelect) {
                cashSelect.required = false;
                cashSelect.value = '';
                cashSelect.tomselect?.clear(true);
            }
        } else {
            branchWrapper?.classList.remove('is-hidden');
            fundingWrapper?.classList.remove('is-hidden');
            handleFundingSourceState();
        }
    }

    function handleFundingSourceState() {
        if (typeSelect.value === 'subscription') return;

        const isCashRegister = !sourceSelect || sourceSelect.value === 'cash_register';
        cashWrapper?.classList.toggle('is-hidden', !isCashRegister);

        if (cashSelect) {
            cashSelect.required = isCashRegister;
            if (!isCashRegister) {
                cashSelect.value = '';
                cashSelect.tomselect?.clear(true);
            }
        }
    }

    typeSelect.addEventListener('change', toggleFormState);
    sourceSelect?.addEventListener('change', handleFundingSourceState);
    toggleFormState();
});
