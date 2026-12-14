/**
 * Inbox Application Logic
 * 
 * Main inbox page controller: thread selection, sorting, multi-select,
 * thread detail loading, search, auto-refresh polling, and sidebar filters.
 * 
 * Dependencies: utils.js (escapeHtml), _t() i18n helper (inline), 
 *               window.currentUser, window.currentUserSettings (inline).
 * 
 * @file inbox-app.js
 */
(function() {
    'use strict';

    // ========================================================================
    // MULTI-SELECT & SORT STATE
    // ========================================================================

    let multiSelectMode = false;
    const selectedThreads = new Set();

    // Thread sort order (default: desc = newest first)
    let sortOrder = 'desc';

    // Toggle thread sort order
    document.getElementById('toggle-sort')?.addEventListener('click', function() {
        sortOrder = sortOrder === 'desc' ? 'asc' : 'desc';

        // Toggle icon visibility
        const descIcon = this.querySelector('.sort-icon-desc');
        const ascIcon = this.querySelector('.sort-icon-asc');

        if (sortOrder === 'desc') {
            descIcon.style.display = 'block';
            ascIcon.style.display = 'none';
        } else {
            descIcon.style.display = 'none';
            ascIcon.style.display = 'block';
        }

        // Reverse thread list
        const threadList = document.querySelector('.c-thread-list');
        const threads = Array.from(threadList.querySelectorAll('.c-thread-item'));
        threads.reverse().forEach(thread => threadList.appendChild(thread));
    });

    document.getElementById('toggle-multiselect')?.addEventListener('click', (e) => {
        multiSelectMode = !multiSelectMode;
        e.currentTarget.classList.toggle('is-active', multiSelectMode);

        if (!multiSelectMode) {
            // Clear selections
            selectedThreads.clear();
            document.querySelectorAll('.c-thread-item.is-selected').forEach(item => {
                item.classList.remove('is-selected');
            });
        }
    });

    // ========================================================================
    // THREAD ITEM CLICK HANDLERS
    // ========================================================================

    // Thread item click
    document.querySelectorAll('.c-thread-item').forEach(item => {
        item.addEventListener('click', (e) => {
            // Ctrl/Cmd + Click is handled by initThreadMultiSelect() in thread-detail-renderer.js
            if (e.ctrlKey || e.metaKey) {
                return; // Let the other handler manage it
            }

            const threadId = item.dataset.threadId;

            if (multiSelectMode) {
                // Toggle selection
                if (selectedThreads.has(threadId)) {
                    selectedThreads.delete(threadId);
                    item.classList.remove('is-selected');
                } else {
                    selectedThreads.add(threadId);
                    item.classList.add('is-selected');
                }
            } else {
                // Single select - remove previous selection and add is-active class
                document.querySelectorAll('.c-thread-item.is-selected, .c-thread-item.is-active').forEach(i => {
                    i.classList.remove('is-selected', 'is-active');
                });
                item.classList.add('is-selected', 'is-active');

                // Load thread details
                loadThreadDetail(threadId);
            }
        });
    });

    // ========================================================================
    // THREAD DETAIL LOADING
    // ========================================================================

    async function loadThreadDetail(threadId) {
        const detailPanel = document.querySelector('.c-inbox__thread-detail');
        const detailTitle = document.getElementById('detail-title');
        const detailActions = document.getElementById('detail-actions');

        // Show loading state
        detailPanel.innerHTML = `
            <div class="c-inbox__thread-detail-empty">
                <svg width="40" height="40" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <circle cx="12" cy="12" r="10" stroke-width="2"/>
                </svg>
                <p>${_t('inbox.loading_thread')}</p>
            </div>
        `;

        if (detailTitle) detailTitle.textContent = _t('common.loading');
        if (detailActions) detailActions.style.display = 'none';

        try {
            const response = await fetch('/api/threads/' + threadId + '/details');

            if (!response.ok) {
                throw new Error('Failed to load thread');
            }

            const data = await response.json();

            // Render HTML using renderer module (updates toolbar automatically)
            const html = renderThreadDetail(data);
            detailPanel.innerHTML = html;

            // Collision warning: who else has it open or is replying
            window.ciPresence?.watch(threadId);

            // Auto-resize iframes
            detailPanel.querySelectorAll('.c-email-message__iframe').forEach(iframe => {
                iframe.onload = function() {
                    iframe.style.height = iframe.contentWindow.document.body.scrollHeight + 'px';
                };
            });

            // Attach note form handler
            const noteForm = detailPanel.querySelector('.c-note-form');
            if (noteForm) {
                noteForm.addEventListener('submit', handleNoteSubmit);
            }

        } catch (error) {
            console.error('Error loading thread:', error);
            detailPanel.innerHTML = `
                <div class="c-inbox__thread-detail-empty">
                    <svg width="80" height="80" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <h3>${_t('inbox.load_error')}</h3>
                    <p>${_t('inbox.load_error_desc')}</p>
                </div>
            `;
            if (detailTitle) detailTitle.textContent = _t('common.error');
            if (detailActions) detailActions.style.display = 'none';
        }
    }

    // Expose globally for other modules
    window.loadThreadDetail = loadThreadDetail;

    // ========================================================================
    // NOTE FORM HANDLING
    // ========================================================================

    async function handleNoteSubmit(e) {
        e.preventDefault();

        const form = e.target;
        const threadId = form.dataset.threadId;
        const textarea = form.querySelector('textarea');
        const content = textarea.value.trim();

        if (!content) return;

        try {
            const response = await fetch('/api/threads/' + threadId + '/notes', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
                },
                body: JSON.stringify({ content })
            });

            if (!response.ok) {
                throw new Error('Failed to add note');
            }

            // Reload thread details
            textarea.value = '';
            loadThreadDetail(threadId);

        } catch (error) {
            console.error('Error adding note:', error);
            alert(_t('inbox.note_add_error'));
        }
    }

    // ========================================================================
    // USER DROPDOWN
    // ========================================================================

    document.addEventListener('DOMContentLoaded', () => {
        const trigger = document.getElementById('user-dropdown-trigger');
        const menu = document.getElementById('user-dropdown-menu');

        if (!trigger || !menu) return;

        // Toggle dropdown
        trigger.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = menu.classList.contains('is-open');

            if (isOpen) {
                closeDropdown();
            } else {
                openDropdown();
            }
        });

        // Close on click outside
        document.addEventListener('click', (e) => {
            if (!trigger.contains(e.target) && !menu.contains(e.target)) {
                closeDropdown();
            }
        });

        // Close on ESC key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && menu.classList.contains('is-open')) {
                closeDropdown();
                trigger.focus();
            }
        });

        function openDropdown() {
            menu.classList.add('is-open');
            trigger.setAttribute('aria-expanded', 'true');
        }

        function closeDropdown() {
            menu.classList.remove('is-open');
            trigger.setAttribute('aria-expanded', 'false');
        }
    });

    // ========================================================================
    // AUTO-REFRESH POLLING (15 seconds interval)
    // ========================================================================

    let pollingInterval = null;
    let lastRefreshTime = Date.now();
    let isRefreshing = false;

    async function refreshThreadList() {
        if (isRefreshing) return; // Prevent concurrent refreshes

        isRefreshing = true;
        const refreshBtn = document.getElementById('refresh-threads-btn');

        try {
            // Visual feedback: rotate icon
            if (refreshBtn) {
                refreshBtn.classList.add('is-loading');
            }

            // Fetch updated thread list
            const response = await fetch('/api/threads?limit=50&sort=desc');

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const result = await response.json();

            if (result.success && result.data) {
                // Remember currently selected thread
                const activeThreadId = document.querySelector('.c-thread-item.is-active')?.dataset.threadId;

                // Update thread list container
                const threadListContainer = document.querySelector('.c-thread-list');
                if (threadListContainer) {
                    threadListContainer.innerHTML = ''; // Clear existing

                    result.data.forEach(thread => {
                        const threadElement = createThreadElement(thread);
                        threadListContainer.appendChild(threadElement);

                        // Restore active state if thread still exists
                        if (activeThreadId && thread.id == activeThreadId) {
                            threadElement.classList.add('is-active');
                        }
                    });

                    // Re-attach click handlers
                    attachThreadClickHandlers();

                    // Re-apply current filters
                    applyFilters();

                    console.log('[Polling] Thread list refreshed:', result.data.length, 'threads');
                }

                lastRefreshTime = Date.now();
            }
        } catch (error) {
            console.error('[Polling] Refresh failed:', error);
            // Silent fail - don't interrupt user workflow
        } finally {
            isRefreshing = false;

            // Remove loading state
            if (refreshBtn) {
                refreshBtn.classList.remove('is-loading');
            }
        }
    }

    // Expose globally
    window.refreshThreadList = refreshThreadList;

    // Start polling on page load
    function startPolling() {
        if (pollingInterval) {
            clearInterval(pollingInterval);
        }

        pollingInterval = setInterval(() => {
            refreshThreadList();
        }, 15000); // 15 seconds

        console.log('[Polling] Auto-refresh started (15s interval)');
    }

    // Stop polling (e.g., when user is idle or tab is hidden)
    function stopPolling() {
        if (pollingInterval) {
            clearInterval(pollingInterval);
            pollingInterval = null;
            console.log('[Polling] Auto-refresh stopped');
        }
    }

    // Pause polling when tab is hidden (battery saving)
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            stopPolling();
        } else {
            startPolling();
            refreshThreadList(); // Immediate refresh when tab becomes visible
        }
    });

    // Start polling immediately
    startPolling();

    // ========================================================================
    // BUTTON HANDLERS
    // ========================================================================

    // Refresh Threads Button (manual trigger)
    document.getElementById('refresh-threads-btn')?.addEventListener('click', function() {
        refreshThreadList();
    });

    // New Email Button
    document.getElementById('new-email-btn')?.addEventListener('click', function() {
        if (typeof showEmailComposer === 'function') {
            showEmailComposer('new', {
                fromEmail: 'Shared Inbox'
            });
        } else {
            console.error('[Inbox] Email composer not loaded');
        }
    });

    // Sidebar "Neue E-Mail" Button
    document.getElementById('sidebar-new-email-btn')?.addEventListener('click', function() {
        if (typeof showEmailComposer === 'function') {
            showEmailComposer('new', {
                fromEmail: 'Shared Inbox'
            });
        } else {
            console.error('[Inbox] Email composer not loaded');
        }
    });

    // ========================================================================
    // SEARCH FUNCTIONALITY
    // ========================================================================

    let searchTimeout;
    const searchInput = document.querySelector('.c-header__search');

    if (searchInput) {
        searchInput.addEventListener('input', function(e) {
            const query = e.target.value.trim();

            // Clear previous timeout
            if (searchTimeout) {
                clearTimeout(searchTimeout);
            }

            // Debounce search (300ms)
            searchTimeout = setTimeout(() => {
                performSearch(query);
            }, 300);
        });

        // Clear search on ESC key
        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                this.value = '';
                performSearch('');
            }
        });
    }

    // Global keyboard shortcut: Ctrl+E to focus search
    document.addEventListener('keydown', function(e) {
        // Ctrl+E or Cmd+E (Mac)
        if ((e.ctrlKey || e.metaKey) && e.key === 'e') {
            e.preventDefault();
            const searchInput = document.getElementById('global-search');
            if (searchInput) {
                searchInput.focus();
                searchInput.select();
            }
        }
    });

    async function performSearch(query) {
        const threadList = document.querySelector('.c-thread-list');

        if (!threadList) return;

        // Show loading state
        threadList.style.opacity = '0.5';

        try {
            // Build API URL with search parameter (empty query returns all with relations)
            let url = '/api/threads?limit=100';
            if (query && query.trim() !== '') {
                url += '&search=' + encodeURIComponent(query);
            }

            const response = await fetch(url);

            if (!response.ok) {
                throw new Error('Search failed');
            }

            const data = await response.json();

            // Clear current list
            threadList.innerHTML = '';

            if (data.threads && data.threads.length > 0) {
                // Render threads
                data.threads.forEach(thread => {
                    const threadItem = createThreadItem(thread);
                    threadList.appendChild(threadItem);
                });

                // Re-attach click handlers
                attachThreadClickHandlers();
            } else {
                // No results
                threadList.innerHTML = `
                    <div class="c-thread-list__empty">
                        <svg width="48" height="48" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                        </svg>
                        <p>${query ? _t('inbox.search_no_results') : _t('inbox.search_no_threads')}</p>
                    </div>
                `;
            }

            console.log('[Search] Results:', data.threads.length, 'threads');

        } catch (error) {
            console.error('[Search] Failed:', error);
            threadList.innerHTML = `
                <div class="c-thread-list__empty">
                    <p>${_t('inbox.search_error')}</p>
                </div>
            `;
        } finally {
            threadList.style.opacity = '1';
        }
    }

    // ========================================================================
    // THREAD ITEM CREATION
    // ========================================================================

    /**
     * Days a thread has been waiting for our reply, once past the reminder
     * threshold (Admin > Aufbewahrung); 0 = not overdue
     */
    function overdueDays(thread) {
        const limit = window.ciReminderDays || 0;
        if (!limit || !thread.awaiting_reply_since || !['open', 'assigned'].includes(thread.status)) return 0;
        const days = Math.floor((Date.now() - new Date(thread.awaiting_reply_since).getTime()) / 86400000);
        return days >= limit ? days : 0;
    }

    function createThreadItem(thread) {
        const div = document.createElement('div');
        div.className = 'c-thread-item';
        if (!thread.is_read) div.classList.add('is-unread');
        div.dataset.threadId = thread.id;
        div.dataset.mailboxId = thread.imap_account_id || 0;
        const mailboxes = window.ciMailboxes || {};
        const mailboxTag = Object.keys(mailboxes).length > 1 && mailboxes[thread.imap_account_id]
            ? `<span class="c-mailbox-tag">${escapeHtml(mailboxes[thread.imap_account_id])}</span>`
            : '';
        const waitingDays = overdueDays(thread);
        if (waitingDays) div.dataset.overdue = '1';
        const overdueTag = waitingDays
            ? `<span class="c-overdue-tag" title="${escapeHtml(_t('inbox.overdue_title'))}">${escapeHtml(_t('inbox.overdue_days').replace('%d', waitingDays))}</span>`
            : '';

        // Get status badge
        const statusColors = {
            'open': 'primary',
            'assigned': 'warning',
            'pending': 'warning',
            'closed': 'success',
            'archived': 'neutral'
        };
        const statusLabels = {
            'open': _t('inbox.status.open'),
            'assigned': _t('inbox.status.assigned'),
            'pending': _t('inbox.status.pending'),
            'closed': _t('inbox.status.closed'),
            'archived': _t('inbox.status.archived')
        };

        // Build labels HTML
        let labelsHtml = '';
        if (thread.labels && thread.labels.length > 0) {
            labelsHtml = thread.labels.map(label =>
                `<span class="c-label-tag" style="--label-color: ${escapeHtml(label.color)}">${escapeHtml(label.name)}</span>`
            ).join('');
        }

        // Build assigned users HTML
        let assignedHtml = '';
        if (thread.assigned_users && thread.assigned_users.length > 0) {
            const avatars = thread.assigned_users.map(user => {
                const name = user.name || user.email;
                let initials = name.charAt(0).toUpperCase();
                if (name.includes(' ')) {
                    const parts = name.split(' ');
                    initials = parts[0].charAt(0).toUpperCase() + parts[parts.length - 1].charAt(0).toUpperCase();
                }
                // Use avatar_color from database (with fallback)
                const colorNum = user.avatar_color || ((user.id % 8) + 1);
                const colorClass = `c-avatar--color-${colorNum}`;
                return `<div class="c-avatar c-avatar--xs ${colorClass}" title="${escapeHtml(name)}">${escapeHtml(initials)}</div>`;
            }).join('');
            assignedHtml = `<div class="c-thread-item__assigned">${avatars}</div>`;
        }

        div.innerHTML = `
            <div class="c-thread-item__content">
                <div class="c-thread-item__header">
                    <span class="c-thread-item__sender">${escapeHtml(thread.sender_name || thread.sender_email)}</span>
                    <span class="c-thread-item__time">${formatTimestamp(thread.last_message_at)}</span>
                </div>
                <div class="c-thread-item__subject">
                    ${thread.message_count > 1 ? `<span class="c-badge c-badge--primary">${thread.message_count}</span>` : ''}
                    ${escapeHtml(thread.subject || _t('inbox.no_subject'))}
                </div>
                <div class="c-thread-item__meta">
                    <span class="c-badge c-badge--${statusColors[thread.status] || 'neutral'}">${statusLabels[thread.status] || thread.status}</span>
                    ${mailboxTag}${overdueTag}
                    ${labelsHtml}
                    ${assignedHtml}
                </div>
            </div>
        `;

        return div;
    }

    // Alias for backward compatibility
    function createThreadElement(thread) {
        return createThreadItem(thread);
    }

    // Expose globally for polling/search
    window.createThreadItem = createThreadItem;
    window.createThreadElement = createThreadElement;

    // ========================================================================
    // HELPER: FORMAT TIMESTAMP
    // ========================================================================

    function formatTimestamp(timestamp) {
        const date = new Date(timestamp);
        const now = new Date();
        const diff = now - date;

        // Less than 24 hours: show time
        if (diff < 86400000) {
            return date.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
        }

        // Same year: show date without year
        if (date.getFullYear() === now.getFullYear()) {
            return date.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' });
        }

        // Different year: show full date
        return date.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: '2-digit' });
    }

    // Expose globally
    window.formatTimestamp = formatTimestamp;

    // ========================================================================
    // HELPER: RE-ATTACH CLICK HANDLERS
    // ========================================================================

    function attachThreadClickHandlers() {
        document.querySelectorAll('.c-thread-item').forEach(item => {
            item.addEventListener('click', (e) => {
                if (e.ctrlKey || e.metaKey) return;

                const threadId = item.dataset.threadId;

                if (multiSelectMode) {
                    if (selectedThreads.has(threadId)) {
                        selectedThreads.delete(threadId);
                        item.classList.remove('is-selected');
                    } else {
                        selectedThreads.add(threadId);
                        item.classList.add('is-selected');
                    }
                } else {
                    document.querySelectorAll('.c-thread-item.is-selected, .c-thread-item.is-active').forEach(i => {
                        i.classList.remove('is-selected', 'is-active');
                    });
                    item.classList.add('is-selected', 'is-active');
                    loadThreadDetail(threadId);
                }
            });
        });
    }

    // Expose globally
    window.attachThreadClickHandlers = attachThreadClickHandlers;

    // ========================================================================
    // STATUS FILTER
    // ========================================================================

    let activeStatusFilters = new Set();
    let activeMailboxFilter = null; // team mailbox id (string) or null = all
    let overdueOnly = false;        // "Wartet auf Antwort"

    document.getElementById('status-filter-toggle')?.addEventListener('click', function(e) {
        e.preventDefault();
        const dropdown = document.getElementById('status-filter-dropdown');
        const isExpanded = this.classList.contains('is-expanded');

        if (isExpanded) {
            dropdown.style.display = 'none';
            this.classList.remove('is-expanded');
        } else {
            dropdown.style.display = 'block';
            this.classList.add('is-expanded');

            // Add click handlers if not already added
            if (!dropdown.dataset.initialized) {
                dropdown.querySelectorAll('.c-status-filter__item').forEach(item => {
                    item.addEventListener('click', function() {
                        toggleStatusFilter(this.dataset.status);
                    });
                });
                dropdown.dataset.initialized = 'true';
            }
        }
    });

    // Team-Postfach: only threads of one mailbox (click again = all)
    document.querySelectorAll('.js-mailbox-filter').forEach(link => {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            const id = this.dataset.mailboxId;
            activeMailboxFilter = activeMailboxFilter === id ? null : id;
            document.querySelectorAll('.js-mailbox-filter').forEach(l => {
                l.classList.toggle('is-active', l.dataset.mailboxId === activeMailboxFilter);
            });
            applyFilters();
        });
    });

    // Posteingang - Zeigt alle nicht-archivierten Threads (Standard)
    document.getElementById('filter-inbox')?.addEventListener('click', function(e) {
        e.preventDefault();
        activeMailboxFilter = null;
        overdueOnly = false;
        document.querySelectorAll('.js-mailbox-filter').forEach(l => l.classList.remove('is-active'));

        // Clear all filters (shows all non-archived)
        activeStatusFilters.clear();
        activeLabelFilters.clear();
        activeUserFilters.clear();

        // Update UI
        updateStatusFilterUI();

        // Apply filters (will hide archived by default)
        applyFilters();

        // Visual feedback: Mark link as active
        document.querySelectorAll('.c-sidebar__link').forEach(link => {
            link.classList.remove('is-active');
        });
        this.classList.add('is-active');
    });

    // Wartet auf Antwort - open threads past the reminder threshold
    function showOverdue(link) {
        overdueOnly = true;
        activeStatusFilters.clear();
        activeLabelFilters.clear();
        activeUserFilters.clear();
        updateStatusFilterUI();
        applyFilters();
        document.querySelectorAll('.c-sidebar__link').forEach(l => l.classList.remove('is-active'));
        link.classList.add('is-active');
    }
    const overdueLink = document.getElementById('show-overdue-filter');
    overdueLink?.addEventListener('click', function(e) {
        e.preventDefault();
        showOverdue(this);
    });
    if (overdueLink && new URLSearchParams(location.search).get('view') === 'overdue') {
        setTimeout(() => showOverdue(overdueLink), 0); // after the filter state below is set up
    }

    // Archiv anzeigen - Nur archivierte Threads
    document.getElementById('show-archived-filter')?.addEventListener('click', function(e) {
        e.preventDefault();
        overdueOnly = false;

        // Clear all other filters
        activeStatusFilters.clear();
        activeLabelFilters.clear();
        activeUserFilters.clear();

        // Activate only "archived" status
        activeStatusFilters.add('archived');

        // Update UI
        updateStatusFilterUI();

        // Apply filters
        applyFilters();

        // Visual feedback: Mark link as active
        document.querySelectorAll('.c-sidebar__link').forEach(link => {
            link.classList.remove('is-active');
        });
        this.classList.add('is-active');
    });

    function toggleStatusFilter(status) {
        if (activeStatusFilters.has(status)) {
            activeStatusFilters.delete(status);
        } else {
            activeStatusFilters.add(status);
        }

        updateStatusFilterUI();
        applyFilters();
    }

    function updateStatusFilterUI() {
        const items = document.querySelectorAll('.c-status-filter__item');

        if (activeStatusFilters.size === 0) {
            items.forEach(item => {
                item.classList.remove('is-active', 'is-inactive');
            });
        } else {
            items.forEach(item => {
                const status = item.dataset.status;
                if (activeStatusFilters.has(status)) {
                    item.classList.add('is-active');
                    item.classList.remove('is-inactive');
                } else {
                    item.classList.remove('is-active');
                    item.classList.add('is-inactive');
                }
            });
        }
    }

    // ========================================================================
    // LABEL FILTER
    // ========================================================================

    let activeLabelFilters = new Set();
    let allLabels = [];

    document.getElementById('labels-filter-toggle')?.addEventListener('click', async function(e) {
        e.preventDefault();
        const dropdown = document.getElementById('label-filter-dropdown');
        const isExpanded = this.classList.contains('is-expanded');

        if (isExpanded) {
            dropdown.style.display = 'none';
            this.classList.remove('is-expanded');
        } else {
            dropdown.style.display = 'block';
            this.classList.add('is-expanded');

            // Load labels on first open
            if (allLabels.length === 0) {
                await loadLabelFilters();
            }
        }
    });

    async function loadLabelFilters() {
        const dropdown = document.getElementById('label-filter-dropdown');

        try {
            const response = await fetch('/api/labels');
            if (!response.ok) throw new Error('Failed to load labels');
            const data = await response.json();
            allLabels = Array.isArray(data) ? data : (data.labels || []);

            if (allLabels.length === 0) {
                dropdown.innerHTML = '<div class="c-label-filter__loading">' + _t('inbox.no_labels') + '</div>';
                return;
            }

            // Render label filter items
            const itemsHtml = allLabels.map(label => `
                <div class="c-label-filter__item" data-label-id="${label.id}">
                    <div class="c-label-filter__color" style="background-color: ${escapeHtml(label.color)}"></div>
                    <div class="c-label-filter__name">${escapeHtml(label.name)}</div>
                </div>
            `).join('');

            dropdown.innerHTML = itemsHtml;

            // Add click handlers
            dropdown.querySelectorAll('.c-label-filter__item').forEach(item => {
                item.addEventListener('click', function() {
                    toggleLabelFilter(parseInt(this.dataset.labelId));
                });
            });

        } catch (error) {
            console.error('Error loading label filters:', error);
            dropdown.innerHTML = '<div class="c-label-filter__loading">' + _t('inbox.load_error_short') + '</div>';
        }
    }

    function toggleLabelFilter(labelId) {
        if (activeLabelFilters.has(labelId)) {
            activeLabelFilters.delete(labelId);
        } else {
            activeLabelFilters.add(labelId);
        }

        updateFilterUI();
        applyFilters();
    }

    // ========================================================================
    // USER FILTER
    // ========================================================================

    let activeUserFilters = new Set();
    let allUsers = [];

    document.getElementById('users-filter-toggle')?.addEventListener('click', async function(e) {
        e.preventDefault();
        const dropdown = document.getElementById('user-filter-dropdown');
        const isExpanded = this.classList.contains('is-expanded');

        if (isExpanded) {
            dropdown.style.display = 'none';
            this.classList.remove('is-expanded');
        } else {
            dropdown.style.display = 'block';
            this.classList.add('is-expanded');

            // Load users on first open
            if (allUsers.length === 0) {
                await loadUserFilters();
            }
        }
    });

    async function loadUserFilters() {
        const dropdown = document.getElementById('user-filter-dropdown');

        try {
            const response = await fetch('/api/users');
            if (!response.ok) throw new Error('Failed to load users');
            const data = await response.json();
            allUsers = Array.isArray(data) ? data : (data.users || []);

            if (allUsers.length === 0) {
                dropdown.innerHTML = '<div class="c-label-filter__loading">' + _t('inbox.no_users') + '</div>';
                return;
            }

            // Render user filter items with avatars
            let itemsHtml = allUsers.map(user => {
                const name = user.name || user.username || user.email;
                let initials = name.charAt(0).toUpperCase();
                if (name.includes(' ')) {
                    const parts = name.split(' ');
                    initials = parts[0].charAt(0).toUpperCase() + parts[parts.length - 1].charAt(0).toUpperCase();
                }
                // Use avatar_color from database (with fallback)
                const colorNum = user.avatar_color || ((user.id % 8) + 1);
                const colorClass = `c-avatar--color-${colorNum}`;
                return `
                    <div class="c-label-filter__item" data-user-id="${user.id}">
                        <div class="c-avatar c-avatar--xs ${colorClass}">${escapeHtml(initials)}</div>
                        <div class="c-label-filter__name">${escapeHtml(name)}</div>
                    </div>
                `;
            }).join('');

            dropdown.innerHTML = itemsHtml;

            // Add click handlers
            dropdown.querySelectorAll('.c-label-filter__item').forEach(item => {
                item.addEventListener('click', function() {
                    const userId = this.dataset.userId;
                    toggleUserFilter(userId === 'unassigned' ? 'unassigned' : parseInt(userId));
                });
            });

        } catch (error) {
            console.error('Error loading user filters:', error);
            dropdown.innerHTML = '<div class="c-label-filter__loading">' + _t('inbox.load_error_short') + '</div>';
        }
    }

    function toggleUserFilter(userId) {
        if (activeUserFilters.has(userId)) {
            activeUserFilters.delete(userId);
        } else {
            activeUserFilters.add(userId);
        }

        updateFilterUI();
        applyFilters();
    }

    // ========================================================================
    // FILTER UI UPDATE
    // ========================================================================

    function updateFilterUI() {
        // Update label filter items
        const labelItems = document.querySelectorAll('#label-filter-dropdown .c-label-filter__item');

        if (activeLabelFilters.size === 0) {
            labelItems.forEach(item => {
                item.classList.remove('is-active', 'is-inactive');
            });
        } else {
            labelItems.forEach(item => {
                const labelId = parseInt(item.dataset.labelId);
                if (activeLabelFilters.has(labelId)) {
                    item.classList.add('is-active');
                    item.classList.remove('is-inactive');
                } else {
                    item.classList.remove('is-active');
                    item.classList.add('is-inactive');
                }
            });
        }

        // Update user filter items
        const userItems = document.querySelectorAll('#user-filter-dropdown .c-label-filter__item');

        if (activeUserFilters.size === 0) {
            userItems.forEach(item => {
                item.classList.remove('is-active', 'is-inactive');
            });
        } else {
            userItems.forEach(item => {
                const userId = item.dataset.userId === 'unassigned' ? 'unassigned' : parseInt(item.dataset.userId);
                if (activeUserFilters.has(userId)) {
                    item.classList.add('is-active');
                    item.classList.remove('is-inactive');
                } else {
                    item.classList.remove('is-active');
                    item.classList.add('is-inactive');
                }
            });
        }
    }

    // ========================================================================
    // APPLY FILTERS (combined status + labels + users)
    // ========================================================================

    function applyFilters() {
        const threadItems = document.querySelectorAll('.c-thread-item');

        // Special case: If no filters active, hide archived threads by default
        const shouldHideArchived = activeStatusFilters.size === 0 ||
                                   (activeStatusFilters.size > 0 && !activeStatusFilters.has('archived'));

        // Combined filter: Status AND Labels AND Users
        threadItems.forEach(item => {
            let visible = true;

            const statusBadge = item.querySelector('.c-badge');
            const threadStatus = getThreadStatus(statusBadge);

            // Always hide archived unless explicitly filtered
            if (shouldHideArchived && threadStatus === 'archived') {
                item.style.display = 'none';
                return;
            }

            if (overdueOnly) {
                visible = visible && item.dataset.overdue === '1';
            }

            // Team mailbox filter (if active)
            if (activeMailboxFilter !== null) {
                visible = visible && item.dataset.mailboxId === String(activeMailboxFilter);
            }

            // Status filter (if active)
            if (activeStatusFilters.size > 0) {
                visible = visible && activeStatusFilters.has(threadStatus);
            }

            // Label filter (if active)
            if (activeLabelFilters.size > 0) {
                const threadLabels = Array.from(item.querySelectorAll('.c-label-tag'))
                    .map(tag => tag.textContent.trim());

                const hasActiveLabel = allLabels.some(label =>
                    activeLabelFilters.has(label.id) && threadLabels.includes(label.name)
                );

                visible = visible && hasActiveLabel;
            }

            // User filter (if active)
            if (activeUserFilters.size > 0) {
                const assignedAvatars = item.querySelectorAll('.c-thread-item__assigned .c-avatar');

                // Show threads assigned to selected users
                const assignedUserNames = Array.from(assignedAvatars)
                    .map(avatar => avatar.getAttribute('title'));

                const hasActiveUser = allUsers.some(user => {
                    const userName = user.name || user.username || user.email;
                    return activeUserFilters.has(user.id) && assignedUserNames.includes(userName);
                });

                visible = visible && hasActiveUser;
            }

            item.style.display = visible ? 'flex' : 'none';
        });
    }

    // Expose globally for polling refresh
    window.applyFilters = applyFilters;

    function getThreadStatus(badgeElement) {
        if (!badgeElement) return 'open';

        const text = badgeElement.textContent.trim();

        if (text === _t('inbox.status.open')) return 'open';
        if (text === _t('inbox.status.assigned')) return 'assigned';
        if (text === _t('inbox.status.closed')) return 'closed';
        if (text === _t('inbox.status.pending')) return 'pending';
        if (text === _t('inbox.status.archived')) return 'archived';

        return 'open';
    }

})();
