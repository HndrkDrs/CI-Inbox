/**
 * Mobile Navigation Module
 *
 * Below 768px the inbox behaves like an app with single screens:
 * - Hamburger opens the sidebar as a drawer (navigation + filters)
 * - Tapping a thread shows the detail screen (body.is-detail-open)
 * - Back button and the browser/Android back gesture return to the list
 * - Floating button opens the composer
 *
 * Layout lives in css/6-components/_mobile.css. Desktop is unaffected:
 * the classes set here only have styles inside the mobile media query.
 */
(function () {
    'use strict';

    const mobileQuery = window.matchMedia('(max-width: 768px)');
    const body = document.body;
    const sidebar = document.getElementById('app-sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    const menuBtn = document.getElementById('mobile-menu-btn');
    const backBtn = document.getElementById('mobile-back-btn');
    const fab = document.getElementById('mobile-new-email-btn');
    const threadList = document.querySelector('.c-inbox__thread-list');

    // ------------------------------------------------------------------
    // Drawer
    // ------------------------------------------------------------------

    function setDrawer(open) {
        if (!sidebar) return;
        sidebar.classList.toggle('is-open', open);
        if (backdrop) backdrop.hidden = !open;
        if (menuBtn) menuBtn.setAttribute('aria-expanded', String(open));
    }

    menuBtn?.addEventListener('click', () => {
        setDrawer(!sidebar.classList.contains('is-open'));
    });

    backdrop?.addEventListener('click', () => setDrawer(false));

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && sidebar?.classList.contains('is-open')) {
            setDrawer(false);
        }
    });

    // Close the drawer once a view or filter value was chosen
    // (but not when only a filter group is expanded).
    sidebar?.addEventListener('click', (e) => {
        if (!mobileQuery.matches) return;
        const target = e.target.closest('a, button, [data-status], [data-label-id], [data-user-id]');
        if (!target || (target.id && target.id.endsWith('-toggle'))) return;
        setTimeout(() => setDrawer(false), 150);
    });

    // ------------------------------------------------------------------
    // List <-> detail screens
    // ------------------------------------------------------------------

    function setDetail(open) {
        body.classList.toggle('is-detail-open', open);
    }

    threadList?.addEventListener('click', (e) => {
        if (!mobileQuery.matches) return;
        const item = e.target.closest('.c-thread-item');
        if (!item || e.ctrlKey || e.metaKey) return;
        if (document.getElementById('toggle-multiselect')?.classList.contains('is-active')) return;

        setDetail(true);
        // One history entry per opened thread so "back" returns to the list
        if (!(history.state && history.state.ciInboxDetail)) {
            history.pushState({ ciInboxDetail: true }, '');
        }
    });

    backBtn?.addEventListener('click', () => {
        if (history.state && history.state.ciInboxDetail) {
            history.back(); // popstate closes the detail
        } else {
            setDetail(false);
        }
    });

    window.addEventListener('popstate', (e) => {
        setDetail(Boolean(e.state && e.state.ciInboxDetail));
    });

    // Leaving mobile width: drop mobile-only state
    mobileQuery.addEventListener('change', (e) => {
        if (!e.matches) {
            setDrawer(false);
            setDetail(false);
        }
    });

    // ------------------------------------------------------------------
    // Floating "new email" button
    // ------------------------------------------------------------------

    fab?.addEventListener('click', () => {
        document.getElementById('new-email-btn')?.click();
    });
})();
