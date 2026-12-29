(() => {
    const getCityInputs = () => ({
        depEl: document.getElementById('line_search_departure') || document.querySelector('[name$="[departure]"], [name="departure"]'),
        arrEl: document.getElementById('destination') || document.querySelector('[name$="[arrival]"], [name="arrival"]'),
    });

    window.swapCities = function () {
        const { depEl, arrEl } = getCityInputs();
        if (!depEl || !arrEl) return;

        if (depEl.tomselect && arrEl.tomselect) {
            const depVal = depEl.tomselect.getValue();
            const depOpt = depVal ? depEl.tomselect.options[depVal] : null;
            const arrVal = arrEl.tomselect.getValue();
            const arrOpt = arrVal ? arrEl.tomselect.options[arrVal] : null;

            if (arrOpt) {
                depEl.tomselect.addOption(arrOpt);
                depEl.tomselect.setValue(arrVal, true);
            } else {
                depEl.tomselect.clear(true);
            }

            if (depOpt) {
                arrEl.tomselect.addOption(depOpt);
                arrEl.tomselect.setValue(depVal, true);
            } else {
                arrEl.tomselect.clear(true);
            }
            return;
        }

        [depEl.value, arrEl.value] = [arrEl.value, depEl.value];
    };

    window.fillRoute = async function (depName, arrName) {
        const { depEl, arrEl } = getCityInputs();
        if (!depEl || !arrEl) return;

        const selectCity = async (el, name) => {
            const ts = el.tomselect;
            if (!ts) {
                el.value = name;
                return;
            }

            const existing = Object.values(ts.options).find(
                (opt) => (opt.text || '').toLowerCase().includes(name.toLowerCase())
            );
            if (existing) {
                ts.setValue(existing.value, true);
                return;
            }

            const baseUrl = el.dataset.symfonyAutocompleteUrlValue || '/autocomplete/active_city_autocomplete_field';
            const sep = baseUrl.includes('?') ? '&' : '?';
            const res = await fetch(`${baseUrl}${sep}query=${encodeURIComponent(name)}`, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!res.ok) return;

            const data = await res.json();
            const items = Array.isArray(data.results) ? data.results : (Array.isArray(data) ? data : []);
            if (items.length > 0) {
                const opt = { value: String(items[0].value), text: items[0].text };
                ts.addOption(opt);
                ts.setValue(opt.value, true);
            }
        };

        await Promise.all([
            selectCity(depEl, depName),
            selectCity(arrEl, arrName),
        ]);
    };
})();
