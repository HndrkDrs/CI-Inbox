/**
 * Email Composer Module
 * 
 * Wiederverwendbarer Email Composer für Reply/Forward/New Email
 * Usage:
 *   showEmailComposer('reply', { threadId: 123, to: 'email@example.com' })
 *   showEmailComposer('forward', { threadId: 123 })
 *   showEmailComposer('new', {})
 */

// API Base URL
const EMAIL_API = '/api';

// Current composer state
let currentComposerMode = null;
let currentComposerData = null;
let composerElement = null;

/**
 * Show email composer modal
 * @param {string} mode - 'reply' | 'forward' | 'new' | 'private-reply'
 * @param {object} data - Context data (threadId, to, subject, etc.)
 */
async function showEmailComposer(mode, data = {}) {
    // Callers use a few aliases for the same modes
    if (mode === 'reply-private') mode = 'private-reply';
    if (mode === 'replyAll' || mode === 'reply-all') mode = 'reply';

    // Callers often only know the thread: fill recipient and subject from it
    if ((mode === 'reply' || mode === 'private-reply' || mode === 'forward') && data.threadId && (!data.to || !data.subject)) {
        const ctx = await loadThreadReplyContext(data.threadId);
        if (mode === 'forward') delete ctx.to; // forward goes to someone new
        data = { ...ctx, ...data };
    }

    currentComposerMode = mode;
    currentComposerData = data;
    
    // Create or get composer element
    if (!composerElement) {
        composerElement = createComposerElement();
        document.body.appendChild(composerElement);
    }
    
    // Ready to send again (the button stays disabled after the last send)
    const sendButton = composerElement.querySelector('#composer-send');
    sendButton.disabled = false;
    sendButton.classList.remove('is-loading');

    // Update composer for mode
    await updateComposerForMode(mode, data);
    
    // Show modal
    composerElement.classList.add('c-modal--open');

    // Tell the others that someone is replying here (collision warning)
    if (data.threadId && mode !== 'new') {
        window.ciPresence?.composing(true, data.threadId);
    }
    
    // Focus first input
    // Replies: recipient and subject are fixed, so start typing the message
    const firstInput = (mode === 'reply' || mode === 'private-reply')
        ? composerElement.querySelector('#composer-message')
        : composerElement.querySelector('.c-email-composer__input:not([readonly]), .c-email-composer__textarea');
    if (firstInput) {
        setTimeout(() => firstInput.focus(), 100);
    }
}

/**
 * Recipient and subject for a reply: the sender of the latest incoming mail.
 */
async function loadThreadReplyContext(threadId) {
    try {
        const res = await fetch(`/api/threads/${encodeURIComponent(threadId)}`, { credentials: 'same-origin' });
        if (!res.ok) return {};
        const json = await res.json();
        const thread = json.thread || json;
        const emails = Array.isArray(thread.emails) ? thread.emails : [];
        const lastIncoming = [...emails].reverse().find(e => e.direction === 'incoming') || emails[emails.length - 1];
        const subject = (thread.subject || lastIncoming?.subject || '').replace(/^((re|aw|fwd?|wg)\s*:\s*)+/i, '');
        return {
            to: lastIncoming?.from_email || '',
            toName: lastIncoming?.from_name || '',
            mailboxId: thread.imap_account_id || null,
            subject
        };
    } catch (e) {
        console.warn('[EmailComposer] Could not load thread context', e);
        return {};
    }
}

/**
 * Create composer DOM element
 */
function createComposerElement() {
    const div = document.createElement('div');
    div.className = 'c-modal c-modal--composer';
    div.id = 'email-composer';
    
    div.innerHTML = `
        <div class="c-modal__dialog">
            <div class="c-modal__header">
                <div>
                    <h2 class="c-modal__title" id="composer-title">${_t('composer.compose_default')}</h2>
                    <div class="c-email-composer__sender" id="composer-sender"></div>
                    <div class="c-email-composer__presence" id="composer-presence" role="alert" hidden></div>
                </div>
                <button type="button" class="c-modal__close" id="composer-close" aria-label="${_t('common.close')}">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            
            <div class="c-modal__body" id="composer-modal-body">
                <!-- Dynamic content will be inserted here -->
            </div>
            
            <div class="c-modal__footer">
                <button type="button" class="c-button c-button--secondary c-button--sm" id="composer-cancel">
                    ${_t('common.cancel')}
                </button>
                <button type="button" class="c-button c-button--primary c-button--sm" id="composer-send">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                    </svg>
                    <span id="composer-send-text">${_t('composer.send')}</span>
                </button>
            </div>
        </div>
    `;
    
    // Attach event listeners
    attachComposerEventListeners(div);

    // Show chosen attachments with size
    div.addEventListener('change', (e) => {
        if (e.target.id !== 'composer-attachments') return;
        const list = div.querySelector('#composer-attachment-list');
        if (!list) return;
        list.innerHTML = Array.from(e.target.files || []).map(f =>
            `<li>${escapeHtml(f.name)} <span>(${f.size >= 1048576 ? (f.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(f.size / 1024)) + ' KB'})</span></li>`
        ).join('');
    });
    
    return div;
}

/**
 * Attach event listeners
 */
function attachComposerEventListeners(element) {
    // Close button
    element.querySelector('#composer-close').addEventListener('click', closeEmailComposer);
    element.querySelector('#composer-cancel').addEventListener('click', closeEmailComposer);
    
    // Send button
    element.querySelector('#composer-send').addEventListener('click', sendEmail);
    
    // ESC key to close
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && element.classList.contains('c-modal--open')) {
            closeEmailComposer();
        }
    });
    
    // Click outside to close
    element.addEventListener('click', (e) => {
        if (e.target === element) {
            closeEmailComposer();
        }
    });
}

/**
 * Update composer content based on mode
 */
async function updateComposerForMode(mode, data) {
    const title = composerElement.querySelector('#composer-title');
    const senderInfo = composerElement.querySelector('#composer-sender');
    const body = composerElement.querySelector('#composer-modal-body');
    const sendText = composerElement.querySelector('#composer-send-text');
    
    // Clear previous errors
    const existingError = body.querySelector('.c-email-composer__error');
    if (existingError) existingError.remove();
    
    // Update title, sender info and send button text
    const titles = {
        'reply': _t('composer.reply_title'),
        'forward': _t('composer.forward_title'),
        'new': _t('composer.new_email_title'),
        'private-reply': _t('composer.private_reply_title')
    };
    
    title.textContent = titles[mode] || _t('composer.compose_default');
    sendText.textContent = _t('composer.send');
    
    // Set sender info
    if (mode === 'private-reply') {
        senderInfo.textContent = _t('composer.from_select');
    } else {
        const mailboxes = window.ciMailboxes || {};
        const label = mailboxes[data.mailboxId] || data.fromEmail || Object.values(mailboxes)[0] || 'Team-Postfach';
        senderInfo.textContent = _t('composer.from_prefix') + label;
    }
    
    // Build form based on mode
    if (mode === 'reply' || mode === 'private-reply') {
        body.innerHTML = await buildReplyForm(data, mode === 'private-reply');
    } else if (mode === 'forward') {
        body.innerHTML = await buildForwardForm(data);
    } else if (mode === 'new') {
        body.innerHTML = await buildNewEmailForm(data);
        const select = body.querySelector('#composer-mailbox');
        if (select) {
            const showMailbox = () => {
                senderInfo.textContent = _t('composer.from_prefix') + select.options[select.selectedIndex].text;
            };
            select.addEventListener('change', showMailbox);
            showMailbox();
        }
    }
    
    // Text templates (Textbausteine) above the message field
    await setupTemplatePicker(body, data);

    // Load IMAP accounts for private reply
    if (mode === 'private-reply') {
        await loadImapAccounts();
    }
}

/**
 * Build reply form HTML
 */
async function buildReplyForm(data, isPrivate) {
    let html = '';
    
    // Show account selector for private reply
    if (isPrivate) {
        html += `
            <div class="c-email-composer__field">
                <label class="c-email-composer__label c-email-composer__label--required" for="composer-account">
                    ${_t('composer.from_account')}
                </label>
                <select class="c-email-composer__select" id="composer-account" required>
                    <option value="">${_t('composer.loading_accounts')}</option>
                </select>
            </div>
        `;
    }
    
    html += `
        <div class="c-email-composer__field">
            <label class="c-email-composer__label" for="composer-to">
                ${_t('composer.to')}
            </label>
            <input 
                type="email" 
                class="c-email-composer__input" 
                id="composer-to" 
                value="${escapeHtml(data.to || '')}"
                readonly
            />
        </div>
        
        <div class="c-email-composer__field">
            <label class="c-email-composer__label" for="composer-subject">
                ${_t('composer.subject')}
            </label>
            <input 
                type="text" 
                class="c-email-composer__input" 
                id="composer-subject" 
                value="${escapeHtml(data.subject ? 'Re: ' + data.subject : '')}"
                readonly
            />
        </div>
        
        <div class="c-email-composer__field">
            <label class="c-email-composer__label c-email-composer__label--required" for="composer-message">
                ${_t('composer.message')}
            </label>
            <textarea 
                class="c-email-composer__textarea" 
                id="composer-message" 
                placeholder="${_t('composer.message_placeholder')}"
                required
            ></textarea>
            
            <label class="c-email-composer__signature-option">
                <input 
                    type="checkbox" 
                    class="c-email-composer__signature-checkbox" 
                    id="composer-include-signature"
                    checked
                />
                <span>${_t('composer.attach_signature')}</span>
            </label>
        </div>
        ${attachmentFieldHtml()}
    `;
    
    return html;
}

/**
 * Build forward form HTML
 */
async function buildForwardForm(data) {
    return `
        <div class="c-email-composer__field">
            <label class="c-email-composer__label c-email-composer__label--required" for="composer-recipients">
                ${_t('composer.to_comma_separated')}
            </label>
            <input 
                type="text" 
                class="c-email-composer__input" 
                id="composer-recipients" 
                placeholder="email@example.com, another@example.com"
                required
            />
        </div>
        
        <div class="c-email-composer__field">
            <label class="c-email-composer__label" for="composer-note">
                ${_t('composer.note_optional')}
            </label>
            <textarea 
                class="c-email-composer__textarea" 
                id="composer-note" 
                placeholder="${_t('composer.note_placeholder')}"
                style="min-height: 120px;"
            ></textarea>
        </div>
        
        <div class="c-email-composer__account-info">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" class="c-email-composer__account-icon">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            <span>${_t('composer.full_thread_forwarded')}</span>
        </div>
        ${attachmentFieldHtml()}
    `;
}

/**
 * Build new email form HTML
 */
async function buildNewEmailForm(data) {
    return `
        ${mailboxSelectHtml()}
        <div class="c-email-composer__field">
            <label class="c-email-composer__label c-email-composer__label--required" for="composer-to">
                ${_t('composer.to')}
            </label>
            <input 
                type="email" 
                class="c-email-composer__input" 
                id="composer-to" 
                placeholder="email@example.com"
                value="${escapeHtml(data.to || '')}"
                required
            />
        </div>
        
        <div class="c-email-composer__field">
            <label class="c-email-composer__label c-email-composer__label--required" for="composer-subject">
                ${_t('composer.subject')}
            </label>
            <input 
                type="text" 
                class="c-email-composer__input" 
                id="composer-subject" 
                placeholder="${_t('composer.subject_placeholder')}"
                required
            />
        </div>
        
        <div class="c-email-composer__field">
            <label class="c-email-composer__label c-email-composer__label--required" for="composer-message">
                ${_t('composer.message')}
            </label>
            <textarea 
                class="c-email-composer__textarea" 
                id="composer-message" 
                placeholder="${_t('composer.message_placeholder')}"
                required
            ></textarea>
            
            <label class="c-email-composer__signature-option">
                <input 
                    type="checkbox" 
                    class="c-email-composer__signature-checkbox" 
                    id="composer-include-signature"
                    checked
                />
                <span>${_t('composer.attach_signature')}</span>
            </label>
        </div>
        ${attachmentFieldHtml()}
    `;
}

/**
 * Load user IMAP accounts for private reply
 */
async function loadImapAccounts() {
    const select = composerElement.querySelector('#composer-account');
    if (!select) return;
    
    try {
        const response = await fetch(`${EMAIL_API}/user/imap-accounts`);
        
        if (!response.ok) {
            throw new Error('Failed to load accounts');
        }
        
        const data = await response.json();
        const accounts = data.accounts || [];
        
        select.innerHTML = '<option value="">' + _t('composer.select_account') + '</option>';
        accounts.forEach(account => {
            const option = document.createElement('option');
            option.value = account.id;
            option.textContent = `${account.email} (${account.host})`;
            option.dataset.email = account.email; // Store email for header update
            select.appendChild(option);
        });
        
        // Update sender info when account is selected
        select.addEventListener('change', function() {
            const selectedOption = this.options[this.selectedIndex];
            const senderInfo = composerElement.querySelector('#composer-sender');
            
            if (selectedOption.dataset.email) {
                senderInfo.textContent = _t('composer.from_prefix') + selectedOption.dataset.email;
            } else {
                senderInfo.textContent = _t('composer.from_select');
            }
        });
        
        console.log('[EmailComposer] Loaded IMAP accounts:', accounts.length);
        
    } catch (error) {
        console.error('[EmailComposer] Failed to load accounts:', error);
        select.innerHTML = '<option value="">' + _t('composer.load_error') + '</option>';
    }
}

/**
 * Text template picker: inserts the chosen template at the cursor of the
 * message (or forward note) and fills placeholders like {vorname}.
 */
async function setupTemplatePicker(body, data) {
    const target = body.querySelector('#composer-message') || body.querySelector('#composer-note');
    if (!target) return;

    let templates = [];
    try {
        const res = await fetch('/api/templates', { credentials: 'same-origin' });
        if (res.ok) templates = (await res.json()).data || [];
    } catch (e) {
        console.warn('[EmailComposer] Could not load templates', e);
    }
    if (templates.length === 0) return;

    const field = document.createElement('div');
    field.className = 'c-email-composer__template';
    field.innerHTML = `
        <select id="composer-template" class="c-email-composer__input" aria-label="${_t('composer.template_insert')}">
            <option value="">${_t('composer.template_insert')}</option>
            ${templates.map(t => `<option value="${t.id}">${escapeHtml(t.title)}${t.scope === 'personal' ? ' ' + _t('composer.template_personal') : ''}</option>`).join('')}
        </select>
    `;
    target.closest('.c-email-composer__field').insertBefore(field, target);

    const select = field.querySelector('select');
    select.addEventListener('change', () => {
        const template = templates.find(t => String(t.id) === select.value);
        select.value = '';
        if (!template) return;
        insertAtCursor(target, fillTemplate(template.body, data));
    });
}

/**
 * Placeholders: {name}, {vorname}, {mein_name}, {postfach}, {betreff}
 */
function fillTemplate(text, data) {
    const mailboxSelect = composerElement?.querySelector('#composer-mailbox');
    const contact = (data.toName || '').trim()
        || (composerElement?.querySelector('#composer-to')?.value || data.to || '').trim();
    const mailbox = mailboxSelect
        ? mailboxSelect.options[mailboxSelect.selectedIndex].text
        : ((window.ciMailboxes || {})[data.mailboxId] || '');
    const values = {
        name: contact,
        vorname: contact.includes('@') ? '' : contact.split(/\s+/)[0] || '',
        mein_name: window.currentUser?.name || '',
        postfach: mailbox,
        betreff: data.subject || composerElement?.querySelector('#composer-subject')?.value || '',
    };
    return text.replace(/\{(name|vorname|mein_name|postfach|betreff)\}/g, (_, key) => values[key]);
}

function insertAtCursor(textarea, text) {
    const start = textarea.selectionStart ?? textarea.value.length;
    const end = textarea.selectionEnd ?? start;
    textarea.value = textarea.value.slice(0, start) + text + textarea.value.slice(end);
    const pos = start + text.length;
    textarea.focus();
    textarea.setSelectionRange(pos, pos);
}

/**
 * File picker for attachments (sent as multipart)
 */
function attachmentFieldHtml() {
    return `
        <div class="c-email-composer__field">
            <label class="c-email-composer__label" for="composer-attachments">${_t('composer.attachments')}</label>
            <input type="file" id="composer-attachments" class="c-email-composer__file" multiple />
            <ul class="c-email-composer__file-list" id="composer-attachment-list"></ul>
        </div>
    `;
}

/**
 * "From" for new mails when the user sees more than one team mailbox
 */
function mailboxSelectHtml() {
    const mailboxes = window.ciMailboxes || {};
    const ids = Object.keys(mailboxes);
    if (ids.length < 2) return '';
    return `
        <div class="c-email-composer__field">
            <label class="c-email-composer__label" for="composer-mailbox">${_t('composer.from_mailbox')}</label>
            <select id="composer-mailbox" class="c-email-composer__input">
                ${ids.map(id => `<option value="${escapeHtml(id)}">${escapeHtml(mailboxes[id])}</option>`).join('')}
            </select>
        </div>
    `;
}

/**
 * JSON body, or multipart with the JSON in "payload" when files are attached
 */
function buildRequestBody(emailData) {
    const input = composerElement.querySelector('#composer-attachments');
    const files = input ? Array.from(input.files || []) : [];
    if (files.length === 0) {
        return { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(emailData) };
    }
    const form = new FormData();
    form.append('payload', JSON.stringify(emailData));
    files.forEach(file => form.append('attachments[]', file, file.name));
    return { headers: {}, body: form };
}

/**
 * Send email via API
 */
async function sendEmail() {
    const sendButton = composerElement.querySelector('#composer-send');
    const composerBody = composerElement.querySelector('#composer-modal-body');
    
    // Remove previous errors
    const existingError = composerBody.querySelector('.c-email-composer__error');
    if (existingError) existingError.remove();
    
    // Validate and gather data
    const emailData = gatherEmailData();
    
    if (!emailData) {
        showComposerError(_t('composer.fill_required'));
        return;
    }
    
    // Show loading state
    sendButton.disabled = true;
    sendButton.classList.add('is-loading');
    
    try {
        let response;
        
        if (currentComposerMode === 'reply' || currentComposerMode === 'private-reply') {
            response = await fetch(`${EMAIL_API}/threads/${currentComposerData.threadId}/reply`, {
                method: 'POST',
                ...buildRequestBody(emailData)
            });
        } else if (currentComposerMode === 'forward') {
            response = await fetch(`${EMAIL_API}/threads/${currentComposerData.threadId}/forward`, {
                method: 'POST',
                ...buildRequestBody(emailData)
            });
        } else if (currentComposerMode === 'new') {
            response = await fetch(`${EMAIL_API}/emails/send`, {
                method: 'POST',
                ...buildRequestBody(emailData)
            });
        }
        
        if (!response.ok) {
            const error = await response.json();
            throw new Error(error.error || 'Failed to send email');
        }
        
        const result = await response.json();
        
        console.log('[EmailComposer] Email sent successfully:', result);
        
        // Close composer
        closeEmailComposer();
        
        // Reload thread detail if replying
        if (currentComposerMode === 'reply' || currentComposerMode === 'private-reply') {
            if (typeof loadThreadDetail === 'function') {
                loadThreadDetail(currentComposerData.threadId);
            }
        }
        
        // Show success message (could be toast notification)
        console.log('[EmailComposer] ✅ E-Mail erfolgreich gesendet!');
        
    } catch (error) {
        console.error('[EmailComposer] Send failed:', error);
        showComposerError(error.message);
        
        // Reset button
        sendButton.disabled = false;
        sendButton.classList.remove('is-loading');
    }
}

/**
 * Gather email data from form
 */
function gatherEmailData() {
    const mode = currentComposerMode;
    
    // Check if signature should be included
    const includeSignature = composerElement.querySelector('#composer-include-signature')?.checked;
    
    if (mode === 'reply') {
        const body = composerElement.querySelector('#composer-message')?.value.trim();
        if (!body) return null;
        
        return {
            // Server picks the account the thread was received on
            body: includeSignature ? appendSignature(body) : body
        };
    }
    
    if (mode === 'private-reply') {
        const body = composerElement.querySelector('#composer-message')?.value.trim();
        const accountId = composerElement.querySelector('#composer-account')?.value;
        
        if (!body || !accountId) return null;
        
        return {
            body: includeSignature ? appendSignature(body) : body,
            imap_account_id: parseInt(accountId)
        };
    }
    
    if (mode === 'forward') {
        const recipients = composerElement.querySelector('#composer-recipients')?.value.trim();
        const note = composerElement.querySelector('#composer-note')?.value.trim();
        
        if (!recipients) return null;
        
        // Parse comma-separated emails
        const recipientList = recipients.split(',').map(email => email.trim()).filter(Boolean);
        
        return {
            recipients: recipientList,
            note: note || null
        };
    }
    
    if (mode === 'new') {
        const to = composerElement.querySelector('#composer-to')?.value.trim();
        const subject = composerElement.querySelector('#composer-subject')?.value.trim();
        const body = composerElement.querySelector('#composer-message')?.value.trim();
        const signatureId = composerElement.querySelector('#composer-signature')?.value;
        
        if (!to || !subject || !body) return null;
        
        const emailData = {
            to: [to],
            subject: subject,
            body_text: body,
            // Escape before turning newlines into <br>: the text is user input
            body_html: escapeHtml(body).replace(/\n/g, '<br />')
        };
        
        const mailboxId = composerElement.querySelector('#composer-mailbox')?.value;
        if (mailboxId) {
            emailData.imap_account_id = parseInt(mailboxId, 10);
        }

        // Add signature_id if selected
        if (signatureId && signatureId !== '') {
            emailData.signature_id = parseInt(signatureId);
        }
        
        return emailData;
    }
    
    return null;
}

/**
 * Append user signature to email body
 */
function appendSignature(body) {
    // Get signature from user settings (loaded globally)
    const signature = window.currentUserSettings?.signature || null;
    
    if (!signature) {
        return body;
    }
    
    return body + '\n\n-- \n' + signature;
}

/**
 * Show error message in composer
 */
function showComposerError(message) {
    const composerBody = composerElement.querySelector('#composer-modal-body');
    
    const errorDiv = document.createElement('div');
    errorDiv.className = 'c-email-composer__error';
    errorDiv.innerHTML = `
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" class="c-email-composer__error-icon">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
        <span>${escapeHtml(message)}</span>
    `;
    
    composerBody.insertBefore(errorDiv, composerBody.firstChild);
}

/**
 * Close email composer
 */
function closeEmailComposer() {
    if (composerElement) {
        composerElement.classList.remove('c-modal--open');
        if (currentComposerData?.threadId) {
            window.ciPresence?.composing(false);
        }
        currentComposerMode = null;
        currentComposerData = null;
    }
    
    console.log('[EmailComposer] Closed');
}

// escapeHtml() provided by utils.js

// Export for global access
window.showEmailComposer = showEmailComposer;
window.closeEmailComposer = closeEmailComposer;

console.log('[EmailComposer] Module loaded');
