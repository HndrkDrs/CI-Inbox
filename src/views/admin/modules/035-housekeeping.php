<?php
/**
 * Admin Tab Module: Erinnerungen & Aufbewahrung
 *
 * - Reminder when a conversation waits X days for our reply
 * - Closed conversations move to the archive after X days
 * - Archived conversations are deleted after X months (DSGVO retention)
 *
 * The webcron runs these jobs once per hour.
 * API: /api/admin/housekeeping (HousekeepingController)
 */

return [
    'id' => 'housekeeping',
    'title' => 'Aufbewahrung',
    'priority' => 35,
    'icon' => '<path d="M20 6h-8l-2-2H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-1 8h-3v3h-2v-3h-3v-2h3V9h2v3h3v2z"/>',

    'card' => function () {
        ?>
        <div class="c-admin-card" data-module="housekeeping" style="cursor: pointer;">
            <div class="c-admin-card__header">
                <div class="c-admin-card__icon">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M20 6h-8l-2-2H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2zm-1 8h-3v3h-2v-3h-3v-2h3V9h2v3h3v2z"/>
                    </svg>
                </div>
                <div>
                    <h3 class="c-admin-card__title">Erinnerungen &amp; Aufbewahrung</h3>
                </div>
            </div>
            <p class="c-admin-card__description">Erinnerung bei unbeantworteten Anfragen, automatisches Archivieren und Löschfristen.</p>
            <div class="c-admin-card__content">
                <div class="c-info-row">
                    <span class="c-info-row__label">Erinnerung</span>
                    <span class="c-info-row__value" id="hk-card-reminder">–</span>
                </div>
                <div class="c-info-row">
                    <span class="c-info-row__label">Löschfrist</span>
                    <span class="c-info-row__value" id="hk-card-delete">–</span>
                </div>
            </div>
        </div>
        <?php
    },

    'content' => function () {
        ?>
        <div style="margin-bottom: 1.5rem;">
            <h3 style="margin: 0 0 0.5rem 0; font-size: 1.25rem; font-weight: 600;">Erinnerungen &amp; Aufbewahrung</h3>
            <p style="margin: 0; color: var(--text-muted, #666); font-size: 0.875rem; max-width: 65ch;">
                Der Webcron prüft das einmal pro Stunde. 0 schaltet die jeweilige Regel ab.
            </p>
        </div>

        <div id="hk-alert"></div>

        <form id="hk-form" style="display: grid; gap: 1.25rem; max-width: 40rem;">
            <div class="c-input-group">
                <label for="hk-reminder-days">Erinnern, wenn eine Anfrage so viele Tage unbeantwortet ist</label>
                <input type="number" id="hk-reminder-days" class="c-input" min="0" max="365" style="max-width: 8rem;">
                <small style="color: #666;">Push an die zugewiesenen Personen, sonst an alle, die das Postfach sehen. In der Inbox erscheint ein Hinweis „wartet seit … Tagen“. Gilt nicht für erledigte Konversationen.</small>
            </div>
            <div class="c-input-group">
                <label for="hk-archive-days">Erledigte Konversationen nach so vielen Tagen archivieren</label>
                <input type="number" id="hk-archive-days" class="c-input" min="0" max="3650" style="max-width: 8rem;">
                <small style="color: #666;">Archivierte Konversationen bleiben unter „Archiv“ auffindbar. Schreibt der Kontakt erneut, kommt die Konversation zurück in den Posteingang.</small>
            </div>
            <div class="c-input-group">
                <label for="hk-delete-months">Archivierte Konversationen nach so vielen Monaten löschen (DSGVO)</label>
                <input type="number" id="hk-delete-months" class="c-input" min="0" max="240" style="max-width: 8rem;">
                <small style="color: #666;">Gezählt ab der letzten Nachricht. Gelöscht werden Mails, interne Notizen und Anhänge in CI-Inbox. Die Kopien auf dem Mailserver löscht das nicht; dafür im Postfach beim Anbieter eine eigene Aufbewahrungsregel einrichten.</small>
            </div>
            <div style="display: flex; gap: 0.5rem;">
                <button type="submit" class="c-button c-button--primary">Speichern</button>
                <button type="button" id="hk-run" class="c-button c-button--secondary">Jetzt ausführen</button>
            </div>
        </form>
        <?php
    },

    'script' => function () {
        ?>
        const HousekeepingModule = {
            init() {
                document.getElementById('hk-form')?.addEventListener('submit', (e) => { e.preventDefault(); this.save(); });
                document.getElementById('hk-run')?.addEventListener('click', () => this.run());
                this.load();
            },

            async load() {
                try {
                    const res = await fetch('/api/admin/housekeeping');
                    const data = await res.json();
                    if (!data.success) throw new Error(data.error || 'Laden fehlgeschlagen');
                    this.show(data.data);
                } catch (e) {
                    this.alert(e.message, 'error');
                }
            },

            show(s) {
                document.getElementById('hk-reminder-days').value = s.reminder_days;
                document.getElementById('hk-archive-days').value = s.archive_after_days;
                document.getElementById('hk-delete-months').value = s.delete_after_months;
                const card = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
                card('hk-card-reminder', s.reminder_days ? `nach ${s.reminder_days} Tagen` : 'aus');
                card('hk-card-delete', s.delete_after_months ? `nach ${s.delete_after_months} Monaten` : 'aus');
            },

            async save() {
                const months = parseInt(document.getElementById('hk-delete-months').value || '0', 10);
                const res = await fetch('/api/admin/housekeeping', {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        reminder_days: document.getElementById('hk-reminder-days').value || '0',
                        archive_after_days: document.getElementById('hk-archive-days').value || '0',
                        delete_after_months: String(months),
                    }),
                });
                const data = await res.json();
                if (data.success) {
                    this.show(data.data);
                    this.alert('Gespeichert', 'success');
                } else {
                    this.alert(data.error || 'Speichern fehlgeschlagen', 'error');
                }
            },

            async run() {
                if (parseInt(document.getElementById('hk-delete-months').value || '0', 10) > 0
                    && !confirm('Abgelaufene archivierte Konversationen werden dabei endgültig gelöscht. Fortfahren?')) {
                    return;
                }
                const res = await fetch('/api/admin/housekeeping/run', { method: 'POST' });
                const data = await res.json();
                if (!data.success) {
                    this.alert(data.error || 'Fehlgeschlagen', 'error');
                    return;
                }
                const r = data.data;
                const n = (v) => (typeof v === 'number' ? v : 'Fehler');
                this.alert(`Erinnert: ${n(r.reminders)} · Archiviert: ${n(r.archived)} · Gelöscht: ${n(r.deleted)}`, 'success');
            },

            alert(message, type) {
                const container = document.getElementById('hk-alert');
                const cls = type === 'success' ? 'c-alert--success' : type === 'error' ? 'c-alert--error' : 'c-alert--info';
                const div = document.createElement('div');
                div.className = `c-alert ${cls} is-visible`;
                div.setAttribute('role', 'status');
                div.textContent = message;
                container.replaceChildren(div);
            }
        };

        HousekeepingModule.init();
        <?php
    }
];
