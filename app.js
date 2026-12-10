document.addEventListener('DOMContentLoaded', () => {
    // Responsive Authenticated Mobile Sidebar Drawer
    const mobileToggles = document.querySelectorAll('.mobile-nav-toggle');
    const sidebar = document.querySelector('.admin-sidebar, .user-sidebar');
    const sidebarCloseBtns = document.querySelectorAll('.sidebar-close-btn');
    const backdrop = document.getElementById('fibDrawerBackdrop');

    function closeSidebar(animate = true) {
        if (!sidebar) return;
        if (animate) {
            sidebar.classList.add('drawer-animate');
        } else {
            sidebar.classList.remove('drawer-animate');
        }
        sidebar.classList.remove('drawer-open');
        if (backdrop) backdrop.classList.remove('open');
        mobileToggles.forEach(btn => btn.setAttribute('aria-expanded', 'false'));
    }

    if (sidebar) {
        sidebar.addEventListener('transitionend', (e) => {
            if (e.propertyName === 'transform') {
                sidebar.classList.remove('drawer-animate');
            }
        });
    }

    if (mobileToggles.length > 0 && sidebar) {
        mobileToggles.forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                sidebar.classList.add('drawer-animate');
                const isOpen = sidebar.classList.toggle('drawer-open');
                if (backdrop) backdrop.classList.toggle('open', isOpen);
                mobileToggles.forEach(b => b.setAttribute('aria-expanded', isOpen ? 'true' : 'false'));
            });
        });

        sidebarCloseBtns.forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                closeSidebar(true);
            });
        });

        if (backdrop) {
            backdrop.addEventListener('click', () => closeSidebar(true));
        }

        document.addEventListener('click', (e) => {
            if (sidebar.classList.contains('drawer-open') && !sidebar.contains(e.target)) {
                closeSidebar(true);
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && sidebar.classList.contains('drawer-open')) {
                closeSidebar(true);
            }
        });

        const desktopMedia = window.matchMedia('(min-width: 901px)');
        desktopMedia.addEventListener('change', (e) => {
            if (e.matches) {
                closeSidebar(false);
            }
        });
    }

    // Public Mobile Navbar Toggle
    const publicToggle = document.querySelector('.public-mobile-toggle');
    const publicNav = document.querySelector('.public-nav-container');

    if (publicToggle && publicNav) {
        publicToggle.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = publicNav.classList.toggle('open');
            publicToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });

        document.addEventListener('click', (e) => {
            if (publicNav.classList.contains('open') && !publicNav.contains(e.target) && !publicToggle.contains(e.target)) {
                publicNav.classList.remove('open');
                publicToggle.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && publicNav.classList.contains('open')) {
                publicNav.classList.remove('open');
                publicToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Accessible Password Visibility Toggles ([data-toggle-password])
    document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-toggle-password');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) return;

            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');

            const eyeShow = btn.querySelector('.icon-eye-show');
            const eyeHide = btn.querySelector('.icon-eye-hide');
            if (eyeShow && eyeHide) {
                eyeShow.style.display = show ? 'none' : 'inline-flex';
                eyeHide.style.display = show ? 'inline-flex' : 'none';
            }
        });
    });

    // Safe delegated confirmation dialogs reading plain text from data attributes (never JS string concatenation)
    document.addEventListener('click', (e) => {
        const target = e.target.closest('button[data-confirm-message], a[data-confirm-message]');
        if (!target) return;
        const msg = target.getAttribute('data-confirm-message');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
        }
    });

    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        const msg = form.getAttribute('data-confirm-message');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
        }
    });

    // Keyboard Left/Right/Home/End navigation for ARIA tablists
    document.querySelectorAll('[role="tablist"]').forEach((tablist) => {
        const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
        if (tabs.length < 2) return;
        tablist.addEventListener('keydown', (e) => {
            const idx = tabs.indexOf(document.activeElement);
            if (idx === -1) return;
            let nextIdx = null;
            if (e.key === 'ArrowRight') nextIdx = (idx + 1) % tabs.length;
            else if (e.key === 'ArrowLeft') nextIdx = (idx - 1 + tabs.length) % tabs.length;
            else if (e.key === 'Home') nextIdx = 0;
            else if (e.key === 'End') nextIdx = tabs.length - 1;
            if (nextIdx !== null) {
                e.preventDefault();
                tabs[nextIdx].focus();
                tabs[nextIdx].click();
            }
        });
    });
});
