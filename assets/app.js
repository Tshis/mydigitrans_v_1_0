
// assets/app.js
import './bootstrap.js';

document.addEventListener('autocomplete:connect', (event) => {
    if (!event.target.matches('[data-smart-autocomplete]')) return;

    const ts = event.detail.tomSelect;
    ts.control_input.addEventListener('input', () => {
        ts.clearOptions();            // supprime les options périmées (garde la sélection)
        if ('' === ts.control_input.value.trim()) {
            ts.load('');              // saisie effacée : recharge les suggestions
        }
    });
});