function swapCities() {
    const depEl = document.getElementById('line_search_departure') || document.querySelector('[name$="[departure]"]');
    const arrEl = document.getElementById('destination') || document.querySelector('[name$="[arrival]"]');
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

    const tmp = depEl.value;
    depEl.value = arrEl.value;
    arrEl.value = tmp;
}

async function fillRoute(depName, arrName) {
    const depEl = document.getElementById('line_search_departure') || document.querySelector('[name$="[departure]"]');
    const arrEl = document.getElementById('destination') || document.querySelector('[name$="[arrival]"]');
    if (!depEl || !arrEl) return;

    if (depEl.tomselect && arrEl.tomselect) {
        const selectByName = (ts, name) => new Promise((resolve) => {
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
}
