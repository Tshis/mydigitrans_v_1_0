document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.js-dual-copy-trigger').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const targetId = btn.dataset.target;
            const input = targetId ? document.getElementById(targetId) : null;
            const url = input ? input.value : btn.dataset.link;

            if (!url) return;

            try {
                await navigator.clipboard.writeText(url);
            } catch {
                if (input) {
                    input.select();
                    document.execCommand('copy');
                }
            }

            const originalHtml = btn.innerHTML;
            btn.innerHTML = '<i class="fa-solid fa-check"></i> Lien copié !';
            setTimeout(() => {
                btn.innerHTML = originalHtml;
            }, 2000);
        });
    });
});
