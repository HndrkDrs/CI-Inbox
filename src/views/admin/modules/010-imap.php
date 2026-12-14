<?php
/**
 * Admin Tab Module: Team-Postfächer
 *
 * - Several team mailboxes (e.g. info@ and kasse@), imported by the webcron
 * - Sign-in per mailbox: password (IMAP) or OAuth2 (Microsoft 365 / Google)
 * - Optional own SMTP server per mailbox (otherwise Admin > SMTP)
 * - Which users see which mailbox (none selected = everyone)
 *
 * API: /api/admin/mailboxes (TeamMailboxController)
 */

return [
    'id' => 'imap',
    'title' => 'Team-Postfächer',
    'priority' => 10,
    'icon' => '<path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/>',

    'card' => function () {
        ?>
        <div class="c-admin-card" data-module="imap" style="cursor: pointer;">
            <div class="c-admin-card__header">
                <div class="c-admin-card__icon">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/>
                    </svg>
                </div>
                <div>
                    <h3 class="c-admin-card__title">Team-Postfächer</h3>
                </div>
            </div>
            <p class="c-admin-card__description">Gemeinsame Postfächer, die der Webcron in den Posteingang importiert, und wer sie sieht.</p>
            <div class="c-admin-card__content">
                <div class="c-info-row">
                    <span class="c-info-row__label">Status</span>
                    <span id="imap-status-badge" class="c-status-badge c-status-badge--warning">
                        <span class="status-dot"></span>
                        Nicht eingerichtet
                    </span>
                </div>
                <div class="c-info-row">
                    <span class="c-info-row__label">Postfächer</span>
                    <span class="c-info-row__value" id="imap-mailbox-count">–</span>
                </div>
            </div>
        </div>
        <?php
    },

    'content' => function () {
        ?>
        <div style="margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap;">
            <div>
                <h3 style="margin: 0 0 0.5rem 0; font-size: 1.25rem; font-weight: 600;">Team-Postfächer</h3>
                <p style="margin: 0; color: var(--text-muted, #666); font-size: 0.875rem; max-width: 60ch;">
                    Jedes Postfach wird vom Webcron abgerufen; Antworten gehen von der Adresse des Postfachs raus.
                    Ohne zugeordnete Nutzer sieht jeder das Postfach, sonst nur die ausgewählten Nutzer (Admins sehen immer alles).
                </p>
            </div>
            <button type="button" id="mailbox-add-btn" class="c-button c-button--primary">+ Postfach hinzufügen</button>
        </div>

        <div id="mailbox-alert" style="margin-bottom: 1rem;"></div>

        <div style="background: var(--surface, white); border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 1.5rem; overflow-x: auto;">
            <table class="c-table" style="width: 100%; border-collapse: collapse;">
                <thead>
                    <tr style="text-align: left; border-bottom: 1px solid var(--border-color, #eee);">
                        <th style="padding: 0.75rem 1rem;">Postfach</th>
                        <th style="padding: 0.75rem 1rem;">Anmeldung</th>
                        <th style="padding: 0.75rem 1rem;">Sichtbar für</th>
                        <th style="padding: 0.75rem 1rem;">Letzter Abruf</th>
                        <th style="padding: 0.75rem 1rem; text-align: right;">Aktionen</th>
                    </tr>
                </thead>
                <tbody id="mailbox-table-body">
                    <tr><td colspan="5" style="padding: 2rem; text-align: center; color: #666;">Lade …</td></tr>
                </tbody>
            </table>
        </div>

        <!-- OAuth2 app registration -->
        <details id="mailbox-oauth-section" style="background: var(--surface, white); border-radius: 12px; padding: 1rem 1.5rem; box-shadow: 0 2px 8px rgba(0,0,0,0.08); margin-bottom: 1.5rem;">
            <summary style="cursor: pointer; font-weight: 600;">Microsoft 365 und Google (OAuth2) einrichten</summary>
            <p style="color: var(--text-muted, #666); font-size: 0.875rem; margin: 1rem 0;">
                Microsoft 365 und Google Workspace erlauben keine Anmeldung per Passwort mehr. Dafür wird einmalig eine App beim Anbieter
                registriert (Anleitung in <code>docs/installation.md</code>, Abschnitt „Microsoft 365 / Google“). Als Weiterleitungs-URI
                (Redirect URI) dort eintragen:
            </p>
            <div style="display: flex; gap: 0.5rem; margin-bottom: 1.25rem;">
                <input type="text" id="oauth-redirect-uri" class="c-input" readonly style="font-family: monospace;">
                <button type="button" class="c-button c-button--secondary" id="oauth-redirect-copy">Kopieren</button>
            </div>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.5rem;">
                <div>
                    <h4 style="margin: 0 0 0.75rem 0;">Microsoft 365</h4>
                    <div class="c-input-group" style="margin-bottom: 0.75rem;">
                        <label for="oauth-ms-client-id">Anwendungs-ID (Client-ID)</label>
                        <input type="text" id="oauth-ms-client-id" class="c-input" autocomplete="off">
                    </div>
                    <div class="c-input-group" style="margin-bottom: 0.75rem;">
                        <label for="oauth-ms-secret">Geheimer Clientschlüssel (Wert)</label>
                        <input type="password" id="oauth-ms-secret" class="c-input" autocomplete="new-password" placeholder="leer lassen = unverändert">
                    </div>
                    <div class="c-input-group">
                        <label for="oauth-ms-tenant">Verzeichnis-ID (Tenant)</label>
                        <input type="text" id="oauth-ms-tenant" class="c-input" placeholder="common">
                        <small style="color: #666;">„common“ passt meistens; bei Einschränkung auf eine Organisation deren Tenant-ID.</small>
                    </div>
                </div>
                <div>
                    <h4 style="margin: 0 0 0.75rem 0;">Google</h4>
                    <div class="c-input-group" style="margin-bottom: 0.75rem;">
                        <label for="oauth-google-client-id">Client-ID</label>
                        <input type="text" id="oauth-google-client-id" class="c-input" autocomplete="off">
                    </div>
                    <div class="c-input-group">
                        <label for="oauth-google-secret">Clientschlüssel</label>
                        <input type="password" id="oauth-google-secret" class="c-input" autocomplete="new-password" placeholder="leer lassen = unverändert">
                    </div>
                </div>
            </div>
            <div style="margin-top: 1.25rem; text-align: right;">
                <button type="button" class="c-button c-button--primary" id="oauth-config-save">App-Daten speichern</button>
            </div>
        </details>

        <!-- Edit modal -->
        <div class="c-modal" id="mailbox-modal">
            <div class="c-modal__content" style="max-width: 640px;">
                <div class="c-modal__header">
                    <h2 id="mailbox-modal-title">Postfach</h2>
                    <button class="c-modal__close" id="mailbox-modal-close" aria-label="Schließen">&times;</button>
                </div>
                <div class="c-modal__body">
                    <div id="mailbox-modal-alert"></div>
                    <input type="hidden" id="mb-id">

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
                        <div class="c-input-group">
                            <label for="mb-email">E-Mail-Adresse <span style="color: #f44336;">*</span></label>
                            <input type="email" id="mb-email" class="c-input" placeholder="info@verein.de">
                        </div>
                        <div class="c-input-group">
                            <label for="mb-name">Anzeigename</label>
                            <input type="text" id="mb-name" class="c-input" placeholder="z. B. Info oder Kasse">
                        </div>
                    </div>

                    <div class="c-input-group" style="margin-top: 1rem;">
                        <label for="mb-auth">Anmeldung</label>
                        <select id="mb-auth" class="c-input">
                            <option value="password">Passwort (IMAP/SMTP)</option>
                            <option value="microsoft">Microsoft 365 (OAuth2)</option>
                            <option value="google">Google Workspace / Gmail (OAuth2)</option>
                        </select>
                        <small id="mb-auth-hint" style="color: #666;"></small>
                    </div>

                    <div id="mb-password-fields">
                        <h4 style="margin: 1.25rem 0 0.5rem 0; display: flex; justify-content: space-between; align-items: center;">
                            Posteingang (IMAP)
                            <button type="button" class="c-button c-button--secondary c-button--sm" id="mb-autodiscover">Server automatisch finden</button>
                        </h4>
                        <div style="display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 0.75rem;">
                            <div class="c-input-group">
                                <label for="mb-imap-host">Server</label>
                                <input type="text" id="mb-imap-host" class="c-input" placeholder="imap.example.org">
                            </div>
                            <div class="c-input-group">
                                <label for="mb-imap-port">Port</label>
                                <input type="number" id="mb-imap-port" class="c-input" value="993">
                            </div>
                            <div class="c-input-group">
                                <label for="mb-imap-encryption">Verschlüsselung</label>
                                <select id="mb-imap-encryption" class="c-input">
                                    <option value="ssl">SSL/TLS</option>
                                    <option value="tls">STARTTLS</option>
                                    <option value="none">keine</option>
                                </select>
                            </div>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; margin-top: 0.75rem;">
                            <div class="c-input-group">
                                <label for="mb-imap-username">Benutzername</label>
                                <input type="text" id="mb-imap-username" class="c-input" placeholder="meist die E-Mail-Adresse" autocomplete="off">
                            </div>
                            <div class="c-input-group">
                                <label for="mb-imap-password">Passwort</label>
                                <input type="password" id="mb-imap-password" class="c-input" autocomplete="new-password">
                            </div>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; margin-top: 0.75rem; align-items: end;">
                            <div class="c-input-group">
                                <label for="mb-folder">Ordner</label>
                                <input type="text" id="mb-folder" class="c-input" value="INBOX">
                            </div>
                            <label style="padding-bottom: 0.5rem;">
                                <input type="checkbox" id="mb-validate-cert" checked>
                                Zertifikat prüfen
                            </label>
                        </div>

                        <h4 style="margin: 1.25rem 0 0.25rem 0;">Versand (SMTP)</h4>
                        <small style="color: #666; display: block; margin-bottom: 0.5rem;">Leer lassen = Server aus Admin &gt; SMTP, Absender ist trotzdem die Adresse dieses Postfachs.</small>
                        <div style="display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 0.75rem;">
                            <div class="c-input-group">
                                <label for="mb-smtp-host">Server</label>
                                <input type="text" id="mb-smtp-host" class="c-input" placeholder="smtp.example.org">
                            </div>
                            <div class="c-input-group">
                                <label for="mb-smtp-port">Port</label>
                                <input type="number" id="mb-smtp-port" class="c-input" value="587">
                            </div>
                            <div class="c-input-group">
                                <label for="mb-smtp-encryption">Verschlüsselung</label>
                                <select id="mb-smtp-encryption" class="c-input">
                                    <option value="tls">STARTTLS</option>
                                    <option value="ssl">SSL/TLS</option>
                                    <option value="none">keine</option>
                                </select>
                            </div>
                        </div>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; margin-top: 0.75rem;">
                            <div class="c-input-group">
                                <label for="mb-smtp-username">Benutzername</label>
                                <input type="text" id="mb-smtp-username" class="c-input" autocomplete="off">
                            </div>
                            <div class="c-input-group">
                                <label for="mb-smtp-password">Passwort</label>
                                <input type="password" id="mb-smtp-password" class="c-input" autocomplete="new-password">
                            </div>
                        </div>
                        <label style="display: block; margin-top: 0.75rem;">
                            <input type="checkbox" id="mb-save-sent" checked>
                            Gesendete Mails im Ordner „Gesendet“ des Postfachs ablegen
                        </label>
                        <small style="color: #666;" id="mb-sent-folder-hint"></small>
                    </div>

                    <h4 style="margin: 1.25rem 0 0.25rem 0;">Sichtbar für</h4>
                    <small style="color: #666; display: block; margin-bottom: 0.5rem;">Niemand ausgewählt = alle Nutzer. Admins sehen immer alle Postfächer.</small>
                    <div id="mb-members" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 0.25rem 1rem; max-height: 180px; overflow-y: auto;"></div>

                    <label style="display: block; margin-top: 1rem;">
                        <input type="checkbox" id="mb-active" checked>
                        Aktiv (wird abgerufen)
                    </label>
                </div>
                <div class="c-modal__footer">
                    <button type="button" class="c-button c-button--secondary" id="mailbox-modal-cancel">Abbrechen</button>
                    <button type="button" class="c-button c-button--primary" id="mailbox-modal-save">Speichern</button>
                </div>
            </div>
        </div>
        <?php
    },

    'script' => function () {
        ?>
        const MailboxModule = {
            mailboxes: [],
            users: [],
            oauth: {},

            init() {
                document.getElementById('mailbox-add-btn')?.addEventListener('click', () => this.openModal(null));
                document.getElementById('mailbox-modal-close')?.addEventListener('click', () => this.closeModal());
                document.getElementById('mailbox-modal-cancel')?.addEventListener('click', () => this.closeModal());
                document.getElementById('mailbox-modal-save')?.addEventListener('click', () => this.save());
                document.getElementById('mb-auth')?.addEventListener('change', () => this.updateAuthFields());
                document.getElementById('mb-autodiscover')?.addEventListener('click', () => this.autodiscover());
                document.getElementById('oauth-config-save')?.addEventListener('click', () => this.saveOAuthConfig());
                document.getElementById('oauth-redirect-copy')?.addEventListener('click', () => {
                    const input = document.getElementById('oauth-redirect-uri');
                    input.select();
                    navigator.clipboard?.writeText(input.value);
                });
                document.getElementById('mb-imap-encryption')?.addEventListener('change', (e) => {
                    document.getElementById('mb-imap-port').value = e.target.value === 'ssl' ? 993 : 143;
                });
                document.getElementById('mailbox-table-body')?.addEventListener('click', (e) => {
                    const btn = e.target.closest('button[data-action]');
                    if (btn) this.action(btn.dataset.action, parseInt(btn.dataset.id, 10));
                });

                // Back from Microsoft/Google sign-in
                const params = new URLSearchParams(location.search);
                if (params.has('oauth_connected')) {
                    this.alert('mailbox-alert', 'Verbunden: ' + params.get('oauth_connected'), 'success');
                } else if (params.has('oauth_error')) {
                    this.alert('mailbox-alert', params.get('oauth_error'), 'error');
                }
                if (params.has('oauth_connected') || params.has('oauth_error')) {
                    history.replaceState(null, '', location.pathname + '#imap');
                }

                this.load();
            },

            async load() {
                try {
                    const [mbRes, userRes] = await Promise.all([
                        fetch('/api/admin/mailboxes'),
                        fetch('/api/users?limit=500')
                    ]);
                    const mb = await mbRes.json();
                    const users = await userRes.json();
                    if (!mb.success) throw new Error(mb.error || 'Laden fehlgeschlagen');
                    this.mailboxes = mb.data || [];
                    this.oauth = mb.oauth || {};
                    this.users = users.data || [];
                    document.getElementById('oauth-redirect-uri').value = mb.oauth_redirect_uri || '';
                    this.renderOAuthConfig();
                    this.render();
                } catch (error) {
                    this.alert('mailbox-alert', error.message, 'error');
                }
            },

            render() {
                const tbody = document.getElementById('mailbox-table-body');
                const count = document.getElementById('imap-mailbox-count');
                const badge = document.getElementById('imap-status-badge');
                if (count) count.textContent = this.mailboxes.length;
                if (badge) {
                    const problems = this.mailboxes.filter(m => m.last_error || (m.auth_type === 'oauth' && !m.oauth_connected));
                    const ok = this.mailboxes.length > 0 && problems.length === 0;
                    badge.className = 'c-status-badge ' + (ok ? 'c-status-badge--success' : 'c-status-badge--warning');
                    badge.innerHTML = '<span class="status-dot"></span>' + (this.mailboxes.length === 0 ? 'Nicht eingerichtet' : (ok ? 'Eingerichtet' : 'Prüfen'));
                }

                if (this.mailboxes.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="5" style="padding: 2rem; text-align: center; color: #666;">Noch kein Team-Postfach. Mit „Postfach hinzufügen“ anlegen.</td></tr>';
                    return;
                }

                const esc = (s) => this.escape(s);
                tbody.innerHTML = this.mailboxes.map(m => {
                    let auth = 'Passwort';
                    if (m.auth_type === 'oauth') {
                        const name = m.oauth_provider === 'google' ? 'Google' : 'Microsoft 365';
                        auth = m.oauth_connected
                            ? `${name} <span style="color:#2E7D32;">✓ verbunden</span>`
                            : `${name} <span style="color:#C62828;">nicht verbunden</span>`;
                    }
                    const members = m.user_ids.length === 0
                        ? 'Alle Nutzer'
                        : m.user_ids.map(id => (this.users.find(u => u.id === id) || {}).name || ('#' + id)).map(esc).join(', ');
                    const sync = m.last_sync_at ? new Date(m.last_sync_at).toLocaleString() : '–';
                    const error = m.last_error ? `<div style="color:#C62828; font-size: 0.8rem; max-width: 40ch;">${esc(m.last_error)}</div>` : '';
                    const connect = m.auth_type === 'oauth'
                        ? `<button class="c-button c-button--primary c-button--sm" data-action="connect" data-id="${m.id}">${m.oauth_connected ? 'Neu verbinden' : 'Verbinden'}</button>`
                        : '';
                    return `
                        <tr style="border-bottom: 1px solid var(--border-color, #eee); ${m.is_active ? '' : 'opacity: 0.6;'}">
                            <td style="padding: 0.75rem 1rem;"><strong>${esc(m.name || m.email)}</strong>${m.name ? `<div style="color:#666; font-size:0.8rem;">${esc(m.email)}</div>` : ''}${m.is_active ? '' : '<div style="font-size:0.8rem;">deaktiviert</div>'}</td>
                            <td style="padding: 0.75rem 1rem;">${auth}</td>
                            <td style="padding: 0.75rem 1rem;">${members}</td>
                            <td style="padding: 0.75rem 1rem;">${sync}${error}</td>
                            <td style="padding: 0.75rem 1rem; text-align: right; white-space: nowrap;">
                                ${connect}
                                <button class="c-button c-button--secondary c-button--sm" data-action="test" data-id="${m.id}">Testen</button>
                                <button class="c-button c-button--secondary c-button--sm" data-action="edit" data-id="${m.id}">Bearbeiten</button>
                                <button class="c-button c-button--secondary c-button--sm" data-action="delete" data-id="${m.id}" aria-label="Löschen">✕</button>
                            </td>
                        </tr>`;
                }).join('');
            },

            renderOAuthConfig() {
                const ms = this.oauth.microsoft || {};
                const g = this.oauth.google || {};
                document.getElementById('oauth-ms-client-id').value = ms.client_id || '';
                document.getElementById('oauth-ms-tenant').value = ms.tenant || 'common';
                document.getElementById('oauth-ms-secret').placeholder = ms.has_secret ? 'gespeichert, leer lassen = unverändert' : '';
                document.getElementById('oauth-google-client-id').value = g.client_id || '';
                document.getElementById('oauth-google-secret').placeholder = g.has_secret ? 'gespeichert, leer lassen = unverändert' : '';
                if (this.mailboxes.some(m => m.auth_type === 'oauth') && !(ms.configured || g.configured)) {
                    document.getElementById('mailbox-oauth-section').open = true;
                }
            },

            async saveOAuthConfig() {
                const body = {
                    microsoft: {
                        client_id: document.getElementById('oauth-ms-client-id').value,
                        client_secret: document.getElementById('oauth-ms-secret').value,
                        tenant: document.getElementById('oauth-ms-tenant').value
                    },
                    google: {
                        client_id: document.getElementById('oauth-google-client-id').value,
                        client_secret: document.getElementById('oauth-google-secret').value
                    }
                };
                const res = await fetch('/api/admin/mailboxes/oauth-config', {
                    method: 'PUT', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
                });
                const data = await res.json();
                if (data.success) {
                    this.oauth = data.data;
                    document.getElementById('oauth-ms-secret').value = '';
                    document.getElementById('oauth-google-secret').value = '';
                    this.renderOAuthConfig();
                    this.alert('mailbox-alert', 'App-Daten gespeichert', 'success');
                } else {
                    this.alert('mailbox-alert', data.error || 'Speichern fehlgeschlagen', 'error');
                }
            },

            async action(action, id) {
                const m = this.mailboxes.find(x => x.id === id);
                if (!m) return;
                if (action === 'edit') return this.openModal(m);
                if (action === 'connect') {
                    location.href = `/api/admin/mailboxes/${id}/oauth/start`;
                    return;
                }
                if (action === 'test') {
                    this.alert('mailbox-alert', `Teste ${m.email} …`, 'info');
                    const res = await fetch(`/api/admin/mailboxes/${id}/test`, { method: 'POST' });
                    const data = await res.json();
                    this.alert('mailbox-alert', data.success
                        ? `${m.email}: Verbindung erfolgreich (${(data.data || []).length} Ordner)`
                        : `${m.email}: ${data.message || data.error}`, data.success ? 'success' : 'error');
                    return;
                }
                if (action === 'delete') {
                    if (!confirm(`Postfach ${m.email} löschen?`)) return;
                    const res = await fetch(`/api/admin/mailboxes/${id}`, { method: 'DELETE' });
                    const data = await res.json();
                    if (data.success) {
                        this.alert('mailbox-alert', 'Postfach gelöscht', 'success');
                        this.load();
                    } else {
                        this.alert('mailbox-alert', data.error || 'Löschen fehlgeschlagen', 'error');
                    }
                }
            },

            openModal(m) {
                const set = (id, v) => { document.getElementById(id).value = v ?? ''; };
                document.getElementById('mailbox-modal-title').textContent = m ? 'Postfach bearbeiten' : 'Postfach hinzufügen';
                document.getElementById('mailbox-modal-alert').innerHTML = '';
                set('mb-id', m ? m.id : '');
                set('mb-email', m?.email);
                set('mb-name', m?.name);
                set('mb-auth', m ? (m.auth_type === 'oauth' ? m.oauth_provider : 'password') : 'password');
                set('mb-imap-host', m?.auth_type === 'oauth' ? '' : m?.imap_host);
                set('mb-imap-port', m?.imap_port || 993);
                set('mb-imap-encryption', m?.imap_encryption || 'ssl');
                set('mb-imap-username', m?.auth_type === 'oauth' ? '' : m?.imap_username);
                set('mb-imap-password', '');
                document.getElementById('mb-imap-password').placeholder = m?.has_password ? 'gespeichert, leer lassen = unverändert' : '';
                set('mb-folder', m?.inbox_folder || 'INBOX');
                document.getElementById('mb-validate-cert').checked = m ? m.validate_cert : true;
                set('mb-smtp-host', m?.smtp_host);
                set('mb-smtp-port', m?.smtp_port || 587);
                set('mb-smtp-encryption', m?.smtp_encryption || 'tls');
                set('mb-smtp-username', m?.smtp_username);
                set('mb-smtp-password', '');
                document.getElementById('mb-smtp-password').placeholder = m?.has_smtp_password ? 'gespeichert, leer lassen = unverändert' : '';
                document.getElementById('mb-active').checked = m ? m.is_active : true;
                document.getElementById('mb-save-sent').checked = m ? m.save_to_sent : true;
                document.getElementById('mb-sent-folder-hint').textContent = m?.sent_folder ? `Erkannter Ordner: ${m.sent_folder}` : '';

                const selected = new Set(m ? m.user_ids : []);
                document.getElementById('mb-members').innerHTML = this.users
                    .filter(u => u.role !== 'admin')
                    .map(u => `<label><input type="checkbox" value="${u.id}" ${selected.has(u.id) ? 'checked' : ''}> ${this.escape(u.name || u.email)}</label>`)
                    .join('') || '<small style="color:#666;">Keine Nutzer außer Admins.</small>';

                this.updateAuthFields();
                document.getElementById('mailbox-modal').classList.add('show');
            },

            closeModal() {
                document.getElementById('mailbox-modal').classList.remove('show');
            },

            updateAuthFields() {
                const auth = document.getElementById('mb-auth').value;
                const hint = document.getElementById('mb-auth-hint');
                document.getElementById('mb-password-fields').style.display = auth === 'password' ? '' : 'none';
                const provider = this.oauth[auth];
                if (auth === 'password') {
                    hint.textContent = '';
                } else if (!(provider && provider.configured)) {
                    hint.textContent = 'Zuerst unten unter „Microsoft 365 und Google (OAuth2) einrichten“ die App-Daten eintragen.';
                } else {
                    hint.textContent = 'Nach dem Speichern auf „Verbinden“ klicken und mit diesem Postfach anmelden. Gesendete Mails legt der Anbieter selbst im Gesendet-Ordner ab.';
                }
            },

            async autodiscover() {
                const email = document.getElementById('mb-email').value;
                if (!email) {
                    this.alert('mailbox-modal-alert', 'Bitte zuerst die E-Mail-Adresse eingeben', 'error');
                    return;
                }
                this.alert('mailbox-modal-alert', 'Suche Server …', 'info');
                try {
                    const res = await fetch('/api/admin/settings/imap/autodiscover', {
                        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ email })
                    });
                    const data = await res.json();
                    const cfg = data.config || data.data;
                    if (data.success && cfg && cfg.host) {
                        document.getElementById('mb-imap-host').value = cfg.host;
                        document.getElementById('mb-imap-port').value = cfg.port || 993;
                        if (cfg.encryption) document.getElementById('mb-imap-encryption').value = cfg.encryption;
                        if (!document.getElementById('mb-imap-username').value) document.getElementById('mb-imap-username').value = email;
                        this.alert('mailbox-modal-alert', 'Gefunden: ' + cfg.host, 'success');
                    } else {
                        this.alert('mailbox-modal-alert', 'Nicht gefunden, bitte von Hand eintragen', 'error');
                    }
                } catch (e) {
                    this.alert('mailbox-modal-alert', e.message, 'error');
                }
            },

            async save() {
                const val = (id) => document.getElementById(id).value;
                const id = val('mb-id');
                const auth = val('mb-auth');
                const body = {
                    email: val('mb-email'),
                    name: val('mb-name'),
                    auth_type: auth === 'password' ? 'password' : 'oauth',
                    oauth_provider: auth === 'password' ? null : auth,
                    imap_host: val('mb-imap-host'),
                    imap_port: parseInt(val('mb-imap-port'), 10) || 993,
                    imap_encryption: val('mb-imap-encryption'),
                    imap_username: val('mb-imap-username'),
                    imap_password: val('mb-imap-password'),
                    inbox_folder: val('mb-folder'),
                    validate_cert: document.getElementById('mb-validate-cert').checked,
                    smtp_host: val('mb-smtp-host'),
                    smtp_port: parseInt(val('mb-smtp-port'), 10) || 587,
                    smtp_encryption: val('mb-smtp-encryption'),
                    smtp_username: val('mb-smtp-username'),
                    smtp_password: val('mb-smtp-password'),
                    is_active: document.getElementById('mb-active').checked,
                    save_to_sent: document.getElementById('mb-save-sent').checked,
                    user_ids: Array.from(document.querySelectorAll('#mb-members input:checked')).map(i => parseInt(i.value, 10))
                };
                const res = await fetch(id ? `/api/admin/mailboxes/${id}` : '/api/admin/mailboxes', {
                    method: id ? 'PUT' : 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
                });
                const data = await res.json();
                if (!data.success) {
                    this.alert('mailbox-modal-alert', data.error || 'Speichern fehlgeschlagen', 'error');
                    return;
                }
                this.closeModal();
                const needsConnect = data.data.auth_type === 'oauth' && !data.data.oauth_connected;
                this.alert('mailbox-alert', needsConnect
                    ? 'Gespeichert. Jetzt auf „Verbinden“ klicken und mit dem Postfach anmelden.'
                    : 'Gespeichert', 'success');
                this.load();
            },

            alert(containerId, message, type) {
                const container = document.getElementById(containerId);
                if (!container) return;
                const cls = type === 'success' ? 'c-alert--success' : type === 'error' ? 'c-alert--error' : 'c-alert--info';
                container.innerHTML = `<div class="c-alert ${cls} is-visible" role="status">${this.escape(message)}</div>`;
            },

            escape(text) {
                const div = document.createElement('div');
                div.textContent = text == null ? '' : String(text);
                return div.innerHTML;
            }
        };

        MailboxModule.init();
        <?php
    }
];
