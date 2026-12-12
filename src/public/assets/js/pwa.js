/**
 * PWA bootstrap: registers the service worker (/sw.js).
 * Service workers need HTTPS (or localhost); on plain HTTP this is a no-op.
 */
(function () {
    'use strict';
    // App shortcut "Neue E-Mail" (manifest shortcuts) opens the composer
    if (new URLSearchParams(location.search).get('compose') === '1') {
        window.addEventListener('load', function () {
            document.getElementById('new-email-btn')?.click();
        });
    }

    if (!('serviceWorker' in navigator) || !window.isSecureContext) return;

    window.addEventListener('load', function () {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function (err) {
            console.warn('[PWA] Service worker registration failed:', err);
        });
    });
})();
