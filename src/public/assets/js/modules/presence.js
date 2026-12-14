/**
 * Collision warning ("Anna schreibt gerade")
 *
 * While a conversation is open the browser pings /api/threads/{id}/presence
 * every 15 s (polling, no websockets: shared hosting). The answer lists the
 * other people who have it open or are writing a reply, and the newest mail,
 * so the composer can warn when someone answered in the meantime.
 *
 * window.ciPresence.watch(threadId)        thread opened in the detail panel
 * window.ciPresence.composing(on, threadId) reply/forward composer opened/closed
 */
(function () {
    const PING_MS = 15000;

    let threadId = null;
    let state = 'viewing';
    let timer = null;
    let baselineEmailId = null; // newest mail when the composer was opened
    let lastAnswer = null;

    const t = (key, fallback) => {
        const value = typeof _t === 'function' ? _t(key) : key;
        return value && value !== key ? value : fallback;
    };
    const names = (list) => list.map(o => o.name).join(', ');

    async function send(id, st, keepalive = false) {
        try {
            const res = await fetch(`/api/threads/${encodeURIComponent(id)}/presence`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ state: st }),
                keepalive,
            });
            if (!res.ok) return null;
            return (await res.json()).data || null;
        } catch (e) {
            return null; // offline: no warning, nothing to break
        }
    }

    async function ping() {
        if (threadId === null || document.hidden) return;
        const id = threadId;
        const answer = await send(id, state);
        if (!answer || id !== threadId) return;
        lastAnswer = answer;
        if (state === 'composing' && baselineEmailId === null) {
            baselineEmailId = answer.latest_email ? answer.latest_email.id : 0;
        }
        render();
    }

    function render() {
        const others = lastAnswer ? lastAnswer.others : [];
        const composing = others.filter(o => o.state === 'composing');
        const viewing = others.filter(o => o.state !== 'composing');

        // Banner above the conversation
        const panel = document.querySelector('.c-inbox__thread-detail');
        if (panel) {
            let banner = panel.querySelector('#presence-banner');
            const parts = [];
            if (composing.length) parts.push(t('presence.composing', '%s schreibt gerade eine Antwort.').replace('%s', names(composing)));
            if (viewing.length) parts.push(t('presence.viewing', '%s hat die Konversation auch geöffnet.').replace('%s', names(viewing)));
            if (parts.length && !banner) {
                banner = document.createElement('div');
                banner.id = 'presence-banner';
                banner.className = 'c-presence-banner';
                banner.setAttribute('role', 'status');
                panel.prepend(banner);
            }
            if (banner) {
                banner.textContent = parts.join(' ');
                banner.hidden = parts.length === 0;
                banner.classList.toggle('c-presence-banner--warning', composing.length > 0);
            }
        }

        // Warning inside the composer
        const composerWarning = document.getElementById('composer-presence');
        if (composerWarning) {
            const lines = [];
            if (state === 'composing' && composing.length) {
                lines.push(t('presence.composer_also_writing', 'Achtung: %s schreibt gerade ebenfalls eine Antwort.').replace('%s', names(composing)));
            }
            const latest = lastAnswer && lastAnswer.latest_email;
            if (state === 'composing' && latest && baselineEmailId !== null && latest.id > baselineEmailId) {
                lines.push(latest.direction === 'outgoing'
                    ? t('presence.composer_answered', 'Inzwischen hat jemand aus dem Team geantwortet. Bitte prüfe die Konversation vor dem Senden.')
                    : t('presence.composer_new_mail', 'Inzwischen ist eine neue Nachricht von %s eingegangen.').replace('%s', latest.from || ''));
            }
            composerWarning.textContent = lines.join(' ');
            composerWarning.hidden = lines.length === 0;
        }
    }

    function start() {
        clearInterval(timer);
        timer = setInterval(ping, PING_MS);
        ping();
    }

    function leave() {
        if (threadId !== null) send(threadId, 'left', true);
        clearInterval(timer);
        timer = null;
        threadId = null;
        lastAnswer = null;
    }

    function watch(id) {
        id = String(id);
        if (threadId === id) {
            render(); // panel re-rendered: show the banner again
            return;
        }
        leave();
        threadId = id;
        state = 'viewing';
        baselineEmailId = null;
        start();
    }

    function composing(on, id) {
        if (id !== undefined && id !== null && String(id) !== threadId) watch(id);
        if (threadId === null) return;
        state = on ? 'composing' : 'viewing';
        baselineEmailId = null;
        if (!on) {
            const warning = document.getElementById('composer-presence');
            if (warning) warning.hidden = true;
        }
        ping();
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && threadId !== null) ping();
    });
    window.addEventListener('pagehide', leave);

    window.ciPresence = { watch, composing, leave };
})();
