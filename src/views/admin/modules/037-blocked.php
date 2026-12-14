<?php
/**
 * Admin Tab Module: Blockierte Absender ("digitales Hausrecht")
 *
 * Mail from these addresses or domains is not imported. Users block from
 * a conversation (Mehr > Absender blockieren); admins see and lift blocks.
 *
 * API: /api/admin/blocked-senders (BlockedSenderController)
 */

return [
    'id' => 'blocked',
    'title' => 'Blockiert',
    'priority' => 37,
    'icon' => '<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zM4 12c0-4.42 3.58-8 8-8 1.85 0 3.55.63 4.9 1.69L5.69 16.9A7.902 7.902 0 014 12zm8 8c-1.85 0-3.55-.63-4.9-1.69L18.31 7.1A7.902 7.902 0 0120 12c0 4.42-3.58 8-8 8z"/>',

    'card' => function () {
        ?>
        <div class="c-admin-card" data-module="blocked" style="cursor: pointer;">
            <div class="c-admin-card__header">
                <div class="c-admin-card__icon">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zM4 12c0-4.42 3.58-8 8-8 1.85 0 3.55.63 4.9 1.69L5.69 16.9A7.902 7.902 0 014 12zm8 8c-1.85 0-3.55-.63-4.9-1.69L18.31 7.1A7.902 7.902 0 0120 12c0 4.42-3.58 8-8 8z"/>
                    </svg>
                </div>
                <div>
                    <h3 class="c-admin-card__title">Blockierte Absender</h3>
                </div>
            </div>
            <p class="c-admin-card__description">Absender, deren Mails nicht mehr in die Inbox übernommen werden.</p>
            <div class="c-admin-card__content">
                <div class="c-info-row">
                    <span class="c-info-row__label">Einträge</span>
                    <span class="c-info-row__value" id="blocked-card-count">–</span>
                </div>
            </div>
        </div>
        <?php
    },

    'content' => function () {
        ?>
        <div style="margin-bottom: 1.5rem;">
            <h3 style="margin: 0 0 0.5rem 0; font-size: 1.25rem; font-weight: 600;">Blockierte Absender</h3>
            <p style="margin: 0; color: var(--text-muted, #666); font-size: 0.875rem; max-width: 65ch;">
                Mails dieser Adressen oder Domains übernimmt der Abruf nicht in die Inbox; sie bleiben auf dem Mailserver.
                Im Team blockiert man über eine Konversation: Mehr &gt; Absender blockieren.
            </p>
        </div>

        <div id="blocked-alert"></div>

        <form id="blocked-form" style="display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: flex-end; margin-bottom: 1.5rem;">
            <div class="c-input-group" style="margin: 0;">
                <label for="blocked-pattern">Adresse oder @domain</label>
                <input type="text" id="blocked-pattern" class="c-input" placeholder="spam@example.com oder @example.com" required style="min-width: 18rem;">
            </div>
            <div class="c-input-group" style="margin: 0;">
                <label for="blocked-reason">Grund (optional)</label>
                <input type="text" id="blocked-reason" class="c-input" maxlength="255" style="min-width: 14rem;">
            </div>
            <button type="submit" class="c-button c-button--primary">Blockieren</button>
        </form>

        <table class="c-table" style="width: 100%;">
            <thead>
                <tr><th>Absender</th><th>Grund</th><th>Blockiert von</th><th>Abgewiesen</th><th></th></tr>
            </thead>
            <tbody id="blocked-table-body"></tbody>
        </table>
        <?php
    },

    'script' => function () {
        ?>
        const BlockedModule = {
            init() {
                document.getElementById('blocked-form')?.addEventListener('submit', (e) => { e.preventDefault(); this.add(); });
                document.getElementById('blocked-table-body')?.addEventListener('click', (e) => {
                    const btn = e.target.closest('button[data-id]');
                    if (btn) this.remove(parseInt(btn.dataset.id, 10), btn.dataset.pattern);
                });
                this.load();
            },

            async load() {
                const res = await fetch('/api/admin/blocked-senders');
                const data = await res.json();
                if (!data.success) {
                    this.alert(data.error || 'Laden fehlgeschlagen', 'error');
                    return;
                }
                const rows = data.data;
                const count = document.getElementById('blocked-card-count');
                if (count) count.textContent = rows.length;
                const body = document.getElementById('blocked-table-body');
                if (!rows.length) {
                    body.innerHTML = '<tr><td colspan="5" style="color: #666;">Noch niemand blockiert.</td></tr>';
                    return;
                }
                body.innerHTML = rows.map(r => `
                    <tr>
                        <td><strong>${this.escape(r.pattern)}</strong></td>
                        <td>${this.escape(r.reason || '')}</td>
                        <td>${this.escape(r.created_by_name || '')}<br><small style="color:#666;">${this.escape((r.created_at || '').slice(0, 10))}</small></td>
                        <td>${r.blocked_count}${r.last_blocked_at ? `<br><small style="color:#666;">zuletzt ${this.escape(r.last_blocked_at.slice(0, 16))}</small>` : ''}</td>
                        <td style="text-align: right;"><button type="button" class="c-button c-button--secondary c-button--sm" data-id="${r.id}" data-pattern="${this.escape(r.pattern)}">Aufheben</button></td>
                    </tr>`).join('');
            },

            async add() {
                const res = await fetch('/api/admin/blocked-senders', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        pattern: document.getElementById('blocked-pattern').value,
                        reason: document.getElementById('blocked-reason').value,
                    }),
                });
                const data = await res.json();
                if (data.success) {
                    document.getElementById('blocked-form').reset();
                    this.alert(`${data.data.pattern} ist blockiert.`, 'success');
                    this.load();
                } else {
                    this.alert(data.error || 'Fehlgeschlagen', 'error');
                }
            },

            async remove(id, pattern) {
                if (!confirm(`Sperre für ${pattern} aufheben? Neue Mails werden dann wieder übernommen; bereits abgewiesene bleiben nur auf dem Mailserver.`)) return;
                const res = await fetch(`/api/admin/blocked-senders/${id}`, { method: 'DELETE' });
                const data = await res.json();
                this.alert(data.success ? `Sperre für ${pattern} aufgehoben.` : (data.error || 'Fehlgeschlagen'), data.success ? 'success' : 'error');
                this.load();
            },

            alert(message, type) {
                const div = document.createElement('div');
                div.className = `c-alert ${type === 'success' ? 'c-alert--success' : 'c-alert--error'} is-visible`;
                div.setAttribute('role', 'status');
                div.textContent = message;
                document.getElementById('blocked-alert').replaceChildren(div);
            },

            escape(text) {
                const div = document.createElement('div');
                div.textContent = text == null ? '' : String(text);
                return div.innerHTML;
            }
        };

        BlockedModule.init();
        <?php
    }
];
