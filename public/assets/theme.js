'use strict';

(() => {
    const storageKey = 'credena.theme';
    const root = document.documentElement;
    const system = window.matchMedia('(prefers-color-scheme: dark)');
    const validTheme = (value) => value === 'dark' || value === 'light' ? value : null;
    let preference = null;
    let toggle = null;

    try {
        preference = validTheme(localStorage.getItem(storageKey));
    } catch {
        // The current page can still switch themes when storage is unavailable.
    }

    function applyTheme() {
        const theme = preference ?? (system.matches ? 'dark' : 'light');
        root.dataset.bsTheme = theme;
        toggle?.setAttribute('aria-pressed', String(theme === 'dark'));
    }

    applyTheme();
    system.addEventListener('change', applyTheme);
    window.addEventListener('storage', (event) => {
        if (event.key === storageKey || event.key === null) {
            preference = validTheme(event.newValue);
            applyTheme();
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        toggle = document.querySelector('[data-theme-toggle]');
        if (!toggle) {
            return;
        }
        applyTheme();
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            preference = root.dataset.bsTheme === 'dark' ? 'light' : 'dark';
            try {
                localStorage.setItem(storageKey, preference);
            } catch {
                // Keep the choice for this page.
            }
            applyTheme();
        });
    });
})();
