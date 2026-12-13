/**
 * Push Client Module
 *
 * Toggle in the user menu to enable/disable Web Push on this device.
 * Server: /api/push/{public-key,subscribe,unsubscribe}; display: sw.js.
 * Requires HTTPS and a browser with PushManager (on iOS only for the
 * installed home-screen app, iOS 16.4+).
 */
(function () {
    'use strict';

    const btn = document.getElementById('push-toggle-btn');
    const label = document.getElementById('push-toggle-label');
    if (!btn) return;

    const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
    const isStandalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const supported = window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

    // iOS Safari tab: push only works after installing to the home screen
    if (!supported && !(isIos && !isStandalone)) return;
    btn.hidden = false;

    const ok = (msg) => (window.showSuccessMessage ? window.showSuccessMessage(msg) : console.info(msg));
    const fail = (msg) => (window.UiComponents?.showErrorMessage ? window.UiComponents.showErrorMessage(msg) : console.warn(msg));

    function urlBase64ToUint8Array(base64) {
        const padding = '='.repeat((4 - (base64.length % 4)) % 4);
        const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
    }

    async function currentSubscription() {
        const reg = await navigator.serviceWorker.ready;
        return reg.pushManager.getSubscription();
    }

    function render(enabled) {
        label.textContent = _t(enabled ? 'push.disable' : 'push.enable');
        btn.setAttribute('aria-pressed', String(enabled));
    }

    async function enable() {
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            fail(_t('push.denied'));
            return false;
        }
        const keyRes = await fetch('/api/push/public-key');
        const { public_key: publicKey } = await keyRes.json();
        const reg = await navigator.serviceWorker.ready;
        const sub = await reg.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(publicKey),
        });
        const res = await fetch('/api/push/subscribe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(sub.toJSON()),
        });
        if (!res.ok) throw new Error('subscribe failed: ' + res.status);
        ok(_t('push.enabled'));
        return true;
    }

    async function disable(sub) {
        await fetch('/api/push/unsubscribe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ endpoint: sub.endpoint }),
        });
        await sub.unsubscribe();
        ok(_t('push.disabled'));
    }

    btn.addEventListener('click', async () => {
        if (!supported) {
            fail(_t('push.ios_hint'));
            return;
        }
        btn.disabled = true;
        try {
            const sub = await currentSubscription();
            if (sub) {
                await disable(sub);
                render(false);
            } else {
                render(await enable());
            }
        } catch (err) {
            console.error('[Push]', err);
            fail(_t('push.error'));
        } finally {
            btn.disabled = false;
        }
    });

    if (supported) {
        currentSubscription().then((sub) => render(Boolean(sub))).catch(() => render(false));
    }
})();
