/**
 * Settings > Textbausteine: list, add, edit and delete text templates.
 * The composer inserts them (email-composer.js, setupTemplatePicker).
 */
(function () {
    const T = window.ciTemplateText || {};
    const modal = document.getElementById('template-modal');
    const form = document.getElementById('template-form');
    if (!modal || !form) return;

    let templates = [];

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    async function api(url, options = {}) {
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            ...options,
        });
        const json = await res.json().catch(() => ({}));
        if (!res.ok || json.success === false) {
            throw new Error(json.error || `HTTP ${res.status}`);
        }
        return json;
    }

    function render() {
        const list = document.getElementById('templates-list');
        const empty = document.getElementById('templates-empty-state');
        empty.style.display = templates.length ? 'none' : 'block';
        list.innerHTML = templates.map(t => `
            <li class="c-settings-list__item">
                <div class="c-settings-list__item-info">
                    <h3 class="c-settings-list__item-title">
                        ${esc(t.title)}
                        <span class="c-badge ${t.scope === 'team' ? 'c-badge--primary' : 'c-badge--neutral'}">${esc(t.scope === 'team' ? T.team : T.personal)}</span>
                    </h3>
                    <p class="c-settings-list__item-description">${esc(t.body.length > 140 ? t.body.slice(0, 140) + '…' : t.body)}</p>
                </div>
                <div class="c-settings-list__item-actions">
                    <button type="button" class="c-button c-button--secondary c-button--sm" data-edit="${t.id}">${esc(T.editButton)}</button>
                    <button type="button" class="c-button c-button--danger c-button--sm" data-delete="${t.id}">${esc(T.deleteButton)}</button>
                </div>
            </li>
        `).join('');
    }

    window.loadTemplates = async function () {
        try {
            templates = (await api('/api/templates')).data || [];
            render();
        } catch (e) {
            showAlert('template-alert', e.message, 'error');
        }
    };

    function open(template) {
        form.reset();
        document.getElementById('template-modal-alert').className = 'c-alert is-hidden';
        document.getElementById('template-modal-title').textContent = template ? T.edit : T.add;
        document.getElementById('template-id').value = template ? template.id : '';
        document.getElementById('template-title').value = template ? template.title : '';
        document.getElementById('template-body').value = template ? template.body : '';
        const scope = template ? template.scope : 'team';
        form.querySelector(`input[name="template-scope"][value="${scope}"]`).checked = true;
        modal.classList.add('is-open');
        document.getElementById('template-title').focus();
    }

    function close() {
        modal.classList.remove('is-open');
    }

    document.getElementById('add-template-btn').addEventListener('click', () => open(null));
    document.getElementById('template-modal-close').addEventListener('click', close);
    document.getElementById('template-cancel-btn').addEventListener('click', close);
    modal.addEventListener('click', (e) => { if (e.target === modal) close(); });

    document.getElementById('templates-list').addEventListener('click', async (e) => {
        const editId = e.target.closest('[data-edit]')?.dataset.edit;
        const deleteId = e.target.closest('[data-delete]')?.dataset.delete;
        if (editId) {
            open(templates.find(t => String(t.id) === editId));
        } else if (deleteId && confirm(T.confirmDelete)) {
            try {
                await api(`/api/templates/${deleteId}`, { method: 'DELETE' });
                showAlert('template-alert', T.deleted, 'success');
                await window.loadTemplates();
            } catch (err) {
                showAlert('template-alert', err.message, 'error');
            }
        }
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const id = document.getElementById('template-id').value;
        const payload = {
            title: document.getElementById('template-title').value,
            body: document.getElementById('template-body').value,
            scope: form.querySelector('input[name="template-scope"]:checked').value,
        };
        try {
            await api(id ? `/api/templates/${id}` : '/api/templates', {
                method: id ? 'PUT' : 'POST',
                body: JSON.stringify(payload),
            });
            close();
            showAlert('template-alert', T.saved, 'success');
            await window.loadTemplates();
        } catch (err) {
            showAlert('template-modal-alert', err.message, 'error');
        }
    });
})();
