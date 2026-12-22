document.addEventListener('DOMContentLoaded', () => {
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

        if (depEl.tomselect && arrEl.tomselect) {
            const selectByName = (ts, name) => new Promise((resolve) => {
                ts.clearOptions();
                ts.load(name, (results) => {
                    if (Array.isArray(results) && results.length > 0) {
                        ts.addOption(results[0]);
                        ts.setValue(results[0].value, true);
                    }
                    resolve();
                });
            });

            await Promise.all([
                selectByName(depEl.tomselect, depName),
                selectByName(arrEl.tomselect, arrName),
            ]);
            return;
        }

        depEl.value = depName;
        arrEl.value = arrName;
    };

    document.querySelectorAll('[data-fill-dep][data-fill-arr]').forEach((chip) => {
        chip.addEventListener('click', () => {
            window.fillRoute(chip.dataset.fillDep, chip.dataset.fillArr);
        });
    });
});
