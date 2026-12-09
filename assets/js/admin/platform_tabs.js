// public/js/admin/platform_tabs.js

function initPlatformTabs() {
    const tabBtns = document.querySelectorAll('.platform-tabs-navigation .tab-nav-btn');
    const tabPanels = document.querySelectorAll('.tab-panel-content');

    if (!tabBtns.length || !tabPanels.length) return;

    tabBtns.forEach((btn) => {
        if (btn.dataset.tabsBound === '1') return;
        btn.dataset.tabsBound = '1';

        btn.addEventListener('click', () => {
            const targetId = btn.dataset.target;
            tabBtns.forEach((b) => b.classList.remove('active'));
            tabPanels.forEach((p) => p.classList.remove('active'));

            btn.classList.add('active');
            const targetPanel = document.getElementById(targetId);
            if (targetPanel) {
                targetPanel.classList.add('active');
            }
        });
    });
}

document.addEventListener('DOMContentLoaded', initPlatformTabs);
document.addEventListener('turbo:load', initPlatformTabs);

