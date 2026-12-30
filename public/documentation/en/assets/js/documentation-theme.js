const themeButton = document.querySelector('[data-documentation-theme-toggle]');

function updateThemeButton() {
    if (!themeButton) {
        return;
    }
    const isDark = document.documentElement.dataset.theme === 'dark';
    const label = isDark ? 'Helle Ansicht aktivieren' : 'Dunkle Ansicht aktivieren';
    themeButton.setAttribute('aria-label', label);
    themeButton.setAttribute('title', label);
}

if (themeButton) {
    themeButton.addEventListener('click', () => {
        const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = theme;
        document.documentElement.dataset.themeChoice = theme;

        try {
            localStorage.setItem('theme', theme);
        } catch {
            // The selected theme still applies when preference storage is unavailable.
        }

        updateThemeButton();
    });

    updateThemeButton();
}

const navbar = document.querySelector('.student-docs .navbar');
const menuToggle = navbar?.querySelector('[data-sepp-menu-toggle]');

if (navbar && menuToggle) {
    const panel = document.createElement('div');
    panel.className = 'sepp-navbar-mobile-menu';
    panel.id = menuToggle.getAttribute('aria-controls') || 'sepp-navbar-menu';
    panel.hidden = true;

    navbar.querySelectorAll('.navbar__inner a.navbar__item[href]').forEach((sourceLink) => {
        const link = document.createElement('a');
        link.href = sourceLink.getAttribute('href');
        link.textContent = sourceLink.textContent;
        link.className = 'sepp-navbar-mobile-link';

        if (sourceLink.classList.contains('navbar__link--active')) {
            link.classList.add('sepp-navbar-mobile-link--active');
        }

        if (sourceLink.hasAttribute('aria-current')) {
            link.setAttribute('aria-current', sourceLink.getAttribute('aria-current'));
        }

        link.addEventListener('click', () => closeMenu(false));
        panel.appendChild(link);
    });

    navbar.appendChild(panel);

    const desktopMedia = window.matchMedia('(min-width: 997px)');

    function setMenuOpen(isOpen, restoreFocus = false) {
        menuToggle.setAttribute('aria-expanded', String(isOpen));
        menuToggle.setAttribute('aria-label', isOpen ? 'Navigationsmenü schließen' : 'Navigationsmenü öffnen');
        panel.hidden = !isOpen;

        if (!isOpen && restoreFocus) {
            menuToggle.focus();
        }
    }

    function closeMenu(restoreFocus = false) {
        setMenuOpen(false, restoreFocus);
    }

    menuToggle.addEventListener('click', () => {
        const isOpen = menuToggle.getAttribute('aria-expanded') === 'true';
        setMenuOpen(!isOpen);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menuToggle.getAttribute('aria-expanded') === 'true') {
            closeMenu(true);
        }
    });

    document.addEventListener('click', (event) => {
        if (
            menuToggle.getAttribute('aria-expanded') === 'true' &&
            !navbar.contains(event.target)
        ) {
            closeMenu(false);
        }
    });

    const handleDesktopChange = (event) => {
        if (event.matches) {
            closeMenu(false);
        }
    };

    if (desktopMedia.addEventListener) {
        desktopMedia.addEventListener('change', handleDesktopChange);
    } else {
        desktopMedia.addListener(handleDesktopChange);
    }
}
