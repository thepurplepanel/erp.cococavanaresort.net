const themeToggle = document.querySelector('[data-theme-toggle]');

if (themeToggle instanceof HTMLButtonElement) {
    const root = document.documentElement;
    const systemColorScheme = window.matchMedia('(prefers-color-scheme: dark)');
    const moonIcon = themeToggle.querySelector('[data-theme-icon="moon"]');
    const sunIcon = themeToggle.querySelector('[data-theme-icon="sun"]');

    const isDarkMode = () => root.dataset.theme === 'dark'
        || (!root.dataset.theme && systemColorScheme.matches);

    const updateThemeToggle = () => {
        const darkModeEnabled = isDarkMode();
        const label = darkModeEnabled ? 'Switch to light mode' : 'Switch to dark mode';

        themeToggle.setAttribute('aria-label', label);
        themeToggle.setAttribute('title', label);

        if (moonIcon) {
            moonIcon.hidden = darkModeEnabled;
        }

        if (sunIcon) {
            sunIcon.hidden = !darkModeEnabled;
        }
    };

    updateThemeToggle();

    themeToggle.addEventListener('click', () => {
        const theme = isDarkMode() ? 'light' : 'dark';
        root.dataset.theme = theme;

        try {
            window.localStorage.setItem('theme', theme);
        } catch (error) {
            console.warn('Unable to save the selected theme preference.', error);
        }

        updateThemeToggle();
    });

    systemColorScheme.addEventListener('change', () => {
        if (!root.dataset.theme) {
            updateThemeToggle();
        }
    });
}

const navToggle = document.querySelector('[data-nav-toggle]');
const sidebar = document.getElementById('sidebar');

if (navToggle instanceof HTMLButtonElement && sidebar) {
    const mobileNavigation = window.matchMedia('(max-width: 62rem)');

    const closeNavigation = () => {
        document.body.classList.remove('nav-open');
        navToggle.setAttribute('aria-expanded', 'false');
        navToggle.setAttribute('aria-label', 'Open navigation');
    };

    const updateNavigation = () => {
        navToggle.hidden = !mobileNavigation.matches;

        if (!mobileNavigation.matches) {
            closeNavigation();
        }
    };

    navToggle.addEventListener('click', () => {
        const isOpen = document.body.classList.toggle('nav-open');
        navToggle.setAttribute('aria-expanded', String(isOpen));
        navToggle.setAttribute('aria-label', isOpen ? 'Close navigation' : 'Open navigation');
    });

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Node)) {
            return;
        }

        if (
            document.body.classList.contains('nav-open')
            && !sidebar.contains(event.target)
            && !navToggle.contains(event.target)
        ) {
            closeNavigation();
        }

        document.querySelectorAll('details.sidebar-account-menu[open], details.branch-switcher[open], details.header-popover[open]').forEach((menu) => {
            if (!menu.contains(event.target)) {
                menu.removeAttribute('open');
            }
        });
    });

    sidebar.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', closeNavigation);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeNavigation();
            document.querySelectorAll('details.sidebar-account-menu[open], details.branch-switcher[open], details.header-popover[open]').forEach((menu) => {
                menu.removeAttribute('open');
            });
        }
    });

    mobileNavigation.addEventListener('change', updateNavigation);
    updateNavigation();
}
