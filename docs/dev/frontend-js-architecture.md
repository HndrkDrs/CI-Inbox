# CI-Inbox Frontend JavaScript Architecture

> **Generated:** 2025-01-XX | **Scope:** Complete mapping of all JS files, load order, module dependencies, inline scripts, and i18n bridge

---

## Table of Contents

1. [File Inventory](#1-file-inventory)
2. [Script Loading per PHP Page](#2-script-loading-per-php-page)
3. [Inline JavaScript per Page](#3-inline-javascript-per-page)
4. [i18n Bridge (`window.i18n` / `_t()`)](#4-i18n-bridge)
5. [Cross-Module Dependencies](#5-cross-module-dependencies)
6. [Module API Reference](#6-module-api-reference)
7. [thread-detail-renderer.js vs thread-renderer.js](#7-thread-detail-renderer-vs-thread-renderer)
8. [Global Window Namespace Map](#8-global-window-namespace-map)
9. [Architectural Patterns & Observations](#9-architectural-patterns--observations)

---

## 1. File Inventory

**17 total JavaScript files** across two directories. `src/public/js/` exists but is **empty**.

### Top-Level: `src/public/assets/js/` (7 files)

| File | Lines | Pattern | Loaded By |
|------|-------|---------|-----------|
| `theme-switcher.js` | ~130 | IIFE → `window.themeManager` | All pages (universal) |
| `email-composer.js` | 598 | Global functions | inbox.php |
| `thread-detail-renderer.js` | 2390 | Global functions | **NOT LOADED** (legacy) |
| `user-settings.js` | 819 | Procedural (top-level) | settings.php |
| `user-management.js` | ~300 | Procedural (top-level) | user-management.php |
| `admin-settings.js` | 1109 | Procedural (top-level) | admin-settings-new.php |
| `error-handler-integration-guide.js` | 221 | Documentation only | **NOT LOADED** (reference) |

### Modules: `src/public/assets/js/modules/` (10 files)

| File | Lines | Pattern | Exposed As |
|------|-------|---------|------------|
| `error-handler.js` | ~300 | IIFE | `window.ErrorHandler` |
| `api-client.js` | ~350 | IIFE | `window.ApiClient` |
| `ui-components.js` | 898 | IIFE | `window.UiComponents` |
| `thread-renderer.js` | 581 | IIFE | `window.ThreadRenderer` |
| `inbox-manager.js` | 1199 | IIFE | `window.InboxManager` |
| `skeleton-loader.js` | ~220 | IIFE | `SkeletonLoader` (no window. prefix) |
| `keyboard-shortcuts.js` | 820 | IIFE | `KeyboardShortcuts` (via closure) |
| `accessibility.js` | ~350 | IIFE | `window.Accessibility` |
| `user-onboarding.js` | ~440 | IIFE | `UserOnboarding` (via closure) |
| `loading-state-manager.js` | ~350 | IIFE | `window.LoadingStateManager` |

---

## 2. Script Loading per PHP Page

### inbox.php (Main Application — 11 scripts)

Load order in `<head>` (all with `defer`-equivalent placement):

```
1. theme-switcher.js              (universal)
2. modules/error-handler.js       (error handling foundation)
3. modules/accessibility.js       (ARIA live regions, skip links)
4. modules/api-client.js          (fetch wrapper)
5. modules/ui-components.js       (dialogs, pickers)
6. modules/thread-renderer.js     (thread detail rendering)
7. modules/inbox-manager.js       (thread actions orchestrator)
8. modules/skeleton-loader.js     (loading skeletons)
9. modules/keyboard-shortcuts.js  (keyboard navigation)
10. modules/user-onboarding.js    (guided tours)
11. email-composer.js             (email compose modal)
```

**Note:** `loading-state-manager.js` is defined but **NOT loaded** in inbox.php.

### settings.php (2 scripts)
```
1. theme-switcher.js
2. user-settings.js
```

### admin-settings-new.php (1 script + dynamic module scripts)
```
1. theme-switcher.js
(+ admin modules inject their own scripts via PHP callbacks)
```

### admin-settings.php (1 script + large inline `<script>`)
```
1. theme-switcher.js
(+ ~500 lines inline JS for IMAP/SMTP/Cron config)
```

### user-management.php (2 scripts)
```
1. theme-switcher.js
2. Bootstrap 5 JS (CDN)
(+ user-management.js inline or linked)
```

### backup-management.php, system-health.php (1 script each)
```
1. theme-switcher.js
(+ inline <script> blocks)
```

### login.php (0 external scripts)
```
(small inline <script> for OAuth provider loading)
```

### forgot-password.php, reset-password.php (0 scripts)
```
(pure server-side PHP forms, zero JavaScript)
```

---

## 3. Inline JavaScript per Page

### inbox.php (~500 lines inline)

The largest inline `<script>` block, containing:

| Function/Feature | Purpose |
|-----------------|---------|
| `window.currentUserId` | Logged-in user ID (from PHP session) |
| `window.currentUserEmail` | Logged-in user email |
| `window.userHasPersonalImap` | Boolean: user has personal IMAP account |
| `window.currentUserSettings` | User settings object (signature, etc.) |
| `window.currentUser` | Full user object `{id, name, email, role, avatar_color}` |
| `window.i18n` | Translation dictionary (~170+ keys) |
| `_t(key, params)` | Translation lookup function |
| `loadThreadDetail(threadId)` | Fetch + render thread detail via API |
| `handleNoteSubmit()` | Internal note creation handler |
| `refreshThreadList()` | Auto-refresh thread list (15s polling interval) |
| `createThreadItem(thread)` | Build thread list item HTML |
| `applyFilters()` | Filter threads by status/label/user |
| `escapeHtml(text)` | HTML entity escaping |
| `formatTimestamp(date)` | Relative time formatting |
| Search with debounce | 300ms debounce on `#global-search` input |
| User dropdown toggle | Avatar click → dropdown menu |
| Bulk action bar | Select-all checkbox, bulk operations bar |

### admin-settings.php (~500 lines inline)

| Feature | Purpose |
|---------|---------|
| IMAP configuration | Load/save/test IMAP settings |
| SMTP configuration | Load/save/test SMTP settings |
| Cron monitor | Status, history, auto-refresh (60s) |
| Tab switching | Module tab navigation |
| Dropdown menus | Custom dropdown logic |

**Note:** Uses **hardcoded German strings** — does NOT use i18n system.

### backup-management.php (~100 lines inline)

| Feature | Purpose |
|---------|---------|
| `createBackup()` | POST /api/admin/backup |
| `downloadBackup(filename)` | Trigger backup download |
| `deleteBackup(filename)` | Delete backup with confirmation |
| `_i18n` object | Own local translations (not `window.i18n`) |

### system-health.php (~100 lines inline)

| Feature | Purpose |
|---------|---------|
| `refreshCronStatus()` | Poll /api/admin/cron/status |
| Metrics display | System health visual indicators |

### login.php (~20 lines inline)

| Feature | Purpose |
|---------|---------|
| OAuth provider loading | `fetch('/api/oauth/providers')` |

---

## 4. i18n Bridge

### Architecture

```
PHP __('key') ──server-side──> HTML output
                                    │
PHP window.i18n = {...}  ──────> JavaScript _t('key')
```

### Definition (inbox.php, lines ~1200-1700)

```javascript
window.i18n = {
    // ~170+ keys organized by namespace:
    'inbox.title': '<?= __("inbox.title") ?>',
    'thread.subject': '<?= __("thread.subject") ?>',
    'common.save': '<?= __("common.save") ?>',
    // ... etc
};

function _t(key, params = {}) {
    let text = window.i18n[key] || key;
    Object.keys(params).forEach(param => {
        text = text.replace(new RegExp(`{${param}}`, 'g'), params[param]);
    });
    return text;
}
```

### Namespace Coverage

| Namespace | Example Keys | Used By |
|-----------|-------------|---------|
| `inbox.*` | `inbox.title`, `inbox.status.open`, `inbox.status.assigned` | inbox-manager, keyboard-shortcuts |
| `thread.*` | `thread.subject`, `thread.note`, `thread.note_insert` | thread-renderer, inbox-manager |
| `common.*` | `common.save`, `common.cancel`, `common.close`, `common.loading` | All modules |
| `action.*` | `action.thread_archived`, `action.archive_undo` | inbox-manager, keyboard-shortcuts |
| `context.*` | `context.assign_label`, `context.change_status` | inbox-manager (context menu) |
| `note.*` | `note.add_placeholder`, `note.confirm_delete` | inbox-manager |
| `email.*` | `email.show_details`, `email.hide_details` | inbox-manager |
| `label.*` | `label.manage`, `label.search` | ui-components |
| `assign.*` | `assign.title`, `assign.search` | ui-components |
| `status.*` | `status.current_badge`, `status.click_to_set` | ui-components |
| `composer.*` | `composer.send`, `composer.reply_title` | email-composer |
| `keyboard.*` | `keyboard.next_thread`, `keyboard.reply` | keyboard-shortcuts |
| `error.*` | `error.network`, `error.server` | error-handler |
| `onboarding.*` | `onboarding.welcome_title`, `onboarding.skip` | user-onboarding |
| `a11y.*` | `a11y.skip_to_content`, `a11y.skip_to_nav` | accessibility |

### Pages NOT Using i18n

- `admin-settings.php` — hardcoded German strings
- `backup-management.php` — own local `_i18n` object
- `system-health.php` — hardcoded strings
- `user-management.php` — hardcoded English strings
- `user-settings.js` — hardcoded English strings
- `admin-settings.js` — hardcoded English strings

---

## 5. Cross-Module Dependencies

### Dependency Graph (inbox.php context)

```
                    ┌─────────────────┐
                    │    _t() / i18n  │  (inline global function)
                    └───────┬─────────┘
                            │ used by ALL modules below
          ┌─────────────────┼─────────────────────────────┐
          │                 │                               │
    ┌─────▼──────┐   ┌─────▼───────┐              ┌───────▼────────┐
    │ErrorHandler│   │  ApiClient  │              │  Accessibility │
    └─────┬──────┘   └──────┬──────┘              └───────┬────────┘
          │                 │                              │
          │     ┌───────────┼──────────┐                   │
          │     │           │          │                   │
    ┌─────▼─────▼──┐  ┌────▼─────┐   │          ┌────────▼──────────┐
    │ UiComponents │  │ThreadRen.│   │          │LoadingStateManager│
    └──────┬───────┘  └────┬─────┘   │          └───────────────────┘
           │               │         │
    ┌──────▼───────────────▼─────────▼──┐
    │         InboxManager              │
    │  (orchestrator — calls all above) │
    └──────┬────────────────────────────┘
           │
    ┌──────▼──────────────┐     ┌──────────────────┐
    │ KeyboardShortcuts   │────▶│  showEmailComposer│ (global fn)
    └─────────────────────┘     └──────────────────┘
           │
    ┌──────▼──────────┐
    │ UserOnboarding   │
    └─────────────────┘
    
    ┌─────────────────┐
    │ SkeletonLoader  │  (standalone, used by inline JS)
    └─────────────────┘
    
    ┌─────────────────┐
    │  ThemeManager   │  (standalone, loaded on ALL pages)
    └─────────────────┘
```

### Detailed Dependency Matrix

| Module | Depends On | Depended On By |
|--------|-----------|----------------|
| `_t()` (inline) | `window.i18n` (inline) | All IIFE modules |
| `ErrorHandler` | `_t()`, `UiComponents` (optional) | error display fallback |
| `ApiClient` | `_t()` | `InboxManager`, `UiComponents`, `KeyboardShortcuts` |
| `Accessibility` | `_t()` | `LoadingStateManager` |
| `UiComponents` | `_t()`, `ApiClient`, `escapeHtml` (global) | `InboxManager` |
| `ThreadRenderer` | `_t()`, `escapeHtml` (global) | `InboxManager`, inline `loadThreadDetail()` |
| `InboxManager` | `ApiClient`, `UiComponents`, `_t()`, `showEmailComposer` (global), `loadThreadDetail` (inline), `ThreadRenderer` | `KeyboardShortcuts` (indirect) |
| `SkeletonLoader` | `_t()` (for button text) | inline JS |
| `KeyboardShortcuts` | `_t()`, `showEmailComposer` (global), `refreshThreadList` (inline) | `UserOnboarding` (for toast) |
| `UserOnboarding` | `_t()`, `KeyboardShortcuts.showToast()` | — |
| `LoadingStateManager` | `window.Accessibility` (optional) | — |
| `ThemeManager` | — (standalone) | `user-settings.js` |
| `email-composer.js` | `_t()`, `escapeHtml` (own copy), `loadThreadDetail` (inline), `window.currentUserSettings`, `window.currentUserId` | `InboxManager`, `KeyboardShortcuts` |

### Critical Global Functions (defined inline in inbox.php)

| Function | Consumers |
|----------|-----------|
| `loadThreadDetail(threadId)` | InboxManager, KeyboardShortcuts, email-composer |
| `refreshThreadList()` | KeyboardShortcuts |
| `escapeHtml(text)` | ThreadRenderer, UiComponents, InboxManager, email-composer |
| `showEmailComposer(mode, data)` | InboxManager, KeyboardShortcuts |
| `_t(key, params)` | All IIFE modules |

---

## 6. Module API Reference

### `window.themeManager` (ThemeManager)

```javascript
themeManager.init()
themeManager.applyTheme(theme)        // 'auto' | 'light' | 'dark'
themeManager.setUserTheme(theme)      // Persist to API + localStorage
themeManager.getUserTheme()           // Read from data-user-theme attr
themeManager.detectSystemTheme()      // Media query check
```

### `window.ErrorHandler`

```javascript
ErrorHandler.handleError(error, options)
ErrorHandler.handleFetchError(response, context)
ErrorHandler.wrapAsync(asyncFn, options)         // Returns wrapped function
ErrorHandler.detectErrorType(error)              // Returns ErrorTypes enum value
ErrorHandler.getUserMessage(error)               // Human-readable message
ErrorHandler.showValidationErrors(errors, formSelector)
ErrorHandler.retryWithBackoff(operation, options) // Exponential retry

// ErrorTypes: NETWORK, API, VALIDATION, AUTHENTICATION, PERMISSION, NOT_FOUND, SERVER, UNKNOWN
```

### `window.ApiClient`

```javascript
// Core
ApiClient.request(url, options)

// Threads
ApiClient.getThread(id)
ApiClient.getThreadDetails(id)
ApiClient.updateThread(id, data)
ApiClient.deleteThread(id)
ApiClient.markThreadRead(id)
ApiClient.markThreadUnread(id)
ApiClient.updateThreadStatus(id, status)
ApiClient.assignThread(id, userIds)
ApiClient.updateThreadLabels(id, labelIds)

// Bulk
ApiClient.bulkUpdateStatus(ids, data)
ApiClient.bulkDelete(ids)
ApiClient.bulkAddLabels(ids, labelIds)

// Email
ApiClient.markEmailRead(emailId)

// Notes
ApiClient.addNote(threadId, content, position)
ApiClient.updateNote(threadId, noteId, content)
ApiClient.deleteNote(threadId, noteId)

// Data
ApiClient.getLabels()
ApiClient.getUsers()

// Helpers
ApiClient.escapeHtml(text)
ApiClient.getCurrentThreadId()
```

### `window.UiComponents`

```javascript
// Dialogs
UiComponents.showConfirmDialog(options)    // {title, message, confirmText, cancelText, danger, onConfirm, isHtml}
UiComponents.showSuccessMessage(message)
UiComponents.showErrorMessage(message)

// Pickers
UiComponents.showLabelPicker(threadId)
UiComponents.showBulkLabelPicker(threadIds)
UiComponents.showAssignmentPicker(threadId)
UiComponents.showStatusPicker(threadId)
UiComponents.showBulkStatusPicker(threadIds, threadElements)

// UI Updates
UiComponents.updateThreadListStatus(threadId, newStatus)
UiComponents.updateThreadListAssignments(threadId, assignedUsers)

// Config
UiComponents.STATUS_CONFIG   // {open, assigned, in_progress, closed, archived}
```

### `window.ThreadRenderer`

```javascript
// Main render
ThreadRenderer.render(data)              // Alias for renderThreadDetail
ThreadRenderer.renderThreadDetail(data)
ThreadRenderer.updateToolbarDetail(thread, labels)

// Email rendering
ThreadRenderer.renderEmailMessage(email, index, totalEmails)
ThreadRenderer.renderAttachments(attachments)

// Note rendering
ThreadRenderer.renderNoteItem(note)
ThreadRenderer.renderLabels(labels)

// Helpers
ThreadRenderer.escapeHtml(text)
ThreadRenderer.trimEmailContent(content)
ThreadRenderer.autoResizeIframe(iframe)

// Config
ThreadRenderer.STATUS_CONFIG
```

### `window.InboxManager`

```javascript
// Init
InboxManager.init()
InboxManager.initContextMenu()
InboxManager.initThreadMultiSelect()
InboxManager.initDropdowns()
InboxManager.initEmailCollapse()
InboxManager.initNoteMode()
InboxManager.initAutoReadEmails()

// Actions
InboxManager.handleThreadAction(action, element)
InboxManager.handleThreadActionWithId(action, threadId, element)
InboxManager.handleBulkAction(action, threadIds, threadElements)

// Thread actions
InboxManager.markThreadAsRead()
InboxManager.markThreadAsUnread()
InboxManager.archiveThread()
InboxManager.deleteThread()

// Notes
InboxManager.saveNote(threadId, content, position)
InboxManager.updateNote(threadId, noteId, content)
InboxManager.deleteNote(threadId, noteId)

// Helpers
InboxManager.getCurrentThreadId()
InboxManager.clearDetailView()
```

### `window.Accessibility`

```javascript
// Announcements
Accessibility.announce(message, priority)    // priority: 'polite' | 'assertive'
Accessibility.announceStatus(status)

// Focus management
Accessibility.setFocus(target, delay)
Accessibility.trapFocus(container)           // Returns cleanup function
Accessibility.saveFocus()                    // Returns restore function

// Keyboard navigation
Accessibility.enableListNavigation(listSelector, itemSelector, options)

// ARIA attributes
Accessibility.setAriaLabel(target, label)
Accessibility.setAriaDescribedBy(target, descriptionId)
Accessibility.setLoadingState(target, isLoading, message)
Accessibility.setExpandedState(button, isExpanded)

// Enhancements
Accessibility.ensureButton(element)
Accessibility.enhanceIconButtons(containerSelector)
Accessibility.addSkipLinks()
```

### `KeyboardShortcuts` (not on window.*)

```javascript
KeyboardShortcuts.init(options)
KeyboardShortcuts.enable()
KeyboardShortcuts.disable()
KeyboardShortcuts.isEnabled()
KeyboardShortcuts.showToast(message, type, duration, options)
KeyboardShortcuts.openHelpModal()
KeyboardShortcuts.closeHelpModal()

// Actions (external access)
KeyboardShortcuts.actions.selectNext()
KeyboardShortcuts.actions.selectPrev()
KeyboardShortcuts.actions.openSelected()
KeyboardShortcuts.actions.close()
KeyboardShortcuts.actions.reply()
KeyboardShortcuts.actions.archive()
KeyboardShortcuts.actions.setStatus(status)
KeyboardShortcuts.actions.compose()
KeyboardShortcuts.actions.search()
KeyboardShortcuts.actions.refresh()
```

**Shortcut Map:**

| Key | Action |
|-----|--------|
| `j` / `↓` | Next thread |
| `k` / `↑` | Previous thread |
| `Enter` / `o` | Open thread |
| `Esc` / `u` | Close thread / exit input |
| `r` | Reply |
| `a` | Reply all |
| `f` | Forward |
| `e` | Archive |
| `#` / `Delete` | Delete |
| `l` | Labels |
| `g` | Assign |
| `1` / `2` / `3` | Status: open / assigned / closed |
| `s` | Star (not yet implemented) |
| `c` | Compose new |
| `/` / `Ctrl+E` | Focus search |
| `Shift+N` | Refresh |
| `?` | Keyboard shortcuts help |
| `Ctrl+Enter` | Send email (in composer) |

### `SkeletonLoader` (not on window.*)

```javascript
SkeletonLoader.show(container, type, options)     // type: 'thread-list' | 'thread-detail'
SkeletonLoader.hide(container, newContent)
SkeletonLoader.withLoading(container, asyncFn, type)
SkeletonLoader.createInlineLoader()
SkeletonLoader.showButtonLoading(button, loadingText)
SkeletonLoader.hideButtonLoading(button)
SkeletonLoader.generateThreadSkeletons(count)
SkeletonLoader.generateDetailSkeleton()
```

### `UserOnboarding` (not on window.*)

```javascript
UserOnboarding.init()
UserOnboarding.startTour(tourId)         // 'inbox_welcome' | 'compose_tour' | 'labels_tour'
UserOnboarding.skipTour()
UserOnboarding.nextStep()
UserOnboarding.prevStep()
UserOnboarding.isTourCompleted(tourId)
UserOnboarding.resetAllTours()
UserOnboarding.tours                     // Array of available tour IDs
```

### `window.LoadingStateManager`

```javascript
LoadingStateManager.show(target, options)       // Returns loading ID
LoadingStateManager.hide(target, successMessage)
LoadingStateManager.showButtonLoading(button, loadingText)  // Returns cleanup fn
LoadingStateManager.showOverlay(message)        // Returns hide fn
LoadingStateManager.hideOverlay()
LoadingStateManager.showProgress(container, progress)       // Returns {update, hide}
LoadingStateManager.showSkeleton(container, type, count)
LoadingStateManager.hideSkeleton(container)
LoadingStateManager.isLoading(target)
LoadingStateManager.getActiveStates()
LoadingStateManager.clearAll()
```

### Global Functions (email-composer.js)

```javascript
window.showEmailComposer(mode, data)   // mode: 'reply' | 'forward' | 'new' | 'private-reply'
window.closeEmailComposer()
```

---

## 7. thread-detail-renderer.js vs thread-renderer.js

### Summary

| Aspect | `thread-detail-renderer.js` | `thread-renderer.js` |
|--------|---------------------------|---------------------|
| **Location** | `assets/js/` (top-level) | `assets/js/modules/` |
| **Lines** | 2390 | 581 |
| **Pattern** | Global functions (no IIFE) | IIFE → `window.ThreadRenderer` |
| **i18n** | ❌ Hardcoded German strings | ✅ Uses `_t()` throughout |
| **Loaded** | **❌ NOT in any `<script>` tag** | ✅ Loaded in inbox.php |
| **Status** | Legacy / deprecated | Active / production |

### Evidence

1. **inbox.php** loads `modules/thread-renderer.js` — never loads `thread-detail-renderer.js`
2. `thread-renderer.js` creates backwards-compatibility aliases:
   ```javascript
   window.ThreadDetailRenderer = {
       render: ThreadRenderer.renderThreadDetail,
       autoResizeIframe: ThreadRenderer.autoResizeIframe
   };
   window.renderThreadDetail = ThreadRenderer.renderThreadDetail;
   ```
3. The only reference to "thread-detail-renderer" in the codebase is a stale comment in `inbox.php` line 808:
   ```javascript
   // Ctrl/Cmd + Click is handled by initThreadMultiSelect() in thread-detail-renderer.js
   ```
   (This function actually lives in `inbox-manager.js` now.)

### Recommendation

`thread-detail-renderer.js` can be **safely deleted** or moved to an archive folder. It's 2390 lines of dead code.

---

## 8. Global Window Namespace Map

All `window.*` assignments across all JS files:

```
window.themeManager          ← theme-switcher.js
window.ErrorHandler          ← modules/error-handler.js
window.Accessibility         ← modules/accessibility.js
window.ApiClient             ← modules/api-client.js
window.UiComponents          ← modules/ui-components.js
window.ThreadRenderer        ← modules/thread-renderer.js
window.InboxManager          ← modules/inbox-manager.js
window.LoadingStateManager   ← modules/loading-state-manager.js

// Backwards compatibility aliases
window.ThreadDetailRenderer  ← modules/thread-renderer.js (alias)
window.renderThreadDetail    ← modules/thread-renderer.js (alias)
window.showConfirmDialog     ← modules/ui-components.js (alias)
window.showSuccessMessage    ← modules/ui-components.js (alias)
window.showLabelPicker       ← modules/ui-components.js (alias)
window.showBulkLabelPicker   ← modules/ui-components.js (alias)
window.showAssignmentPicker  ← modules/ui-components.js (alias)
window.showStatusPicker      ← modules/ui-components.js (alias)
window.getCurrentThreadId    ← modules/inbox-manager.js (alias)
window.saveNote              ← modules/inbox-manager.js (alias)
window.updateNote            ← modules/inbox-manager.js (alias)
window.deleteNote            ← modules/inbox-manager.js (alias)
window.initContextMenu       ← modules/inbox-manager.js (alias)
window.initThreadMultiSelect ← modules/inbox-manager.js (alias)
window.initAutoReadEmails    ← modules/inbox-manager.js (alias)
window.showEmailComposer     ← email-composer.js
window.closeEmailComposer    ← email-composer.js

// Data globals (set by inline PHP)
window.currentUserId         ← inbox.php inline
window.currentUserEmail      ← inbox.php inline
window.userHasPersonalImap   ← inbox.php inline
window.currentUserSettings   ← inbox.php inline
window.currentUser           ← inbox.php inline
window.i18n                  ← inbox.php inline
```

---

## 9. Architectural Patterns & Observations

### Module Pattern

All modules under `modules/` use the **IIFE (Immediately Invoked Function Expression)** pattern:

```javascript
const ModuleName = (function() {
    'use strict';
    // private state and functions
    return { /* public API */ };
})();
window.ModuleName = ModuleName;
```

**Exception:** `email-composer.js`, `user-settings.js`, `user-management.js`, and `admin-settings.js` use **procedural top-level** code (no IIFE wrapping).

### Auto-Initialization

Most modules self-initialize on `DOMContentLoaded`:
- `ThemeManager.init()` — on DOMContentLoaded
- `Accessibility.init()` — on DOMContentLoaded (or immediately if DOM ready)
- `InboxManager.init()` — on DOMContentLoaded
- `KeyboardShortcuts.init()` — on DOMContentLoaded
- `UserOnboarding.init()` — on DOMContentLoaded
- `user-settings.js` — `loadProfile()` on DOMContentLoaded
- `admin-settings.js` — `loadImapConfig() + loadSmtpConfig() + loadCronStatus()` on DOMContentLoaded

### Duplicate `escapeHtml()` Implementations

Found in **5 separate locations**:
1. `inbox.php` inline
2. `email-composer.js` (own copy)
3. `user-settings.js` (own copy)
4. `user-management.js` (own copy)
5. `admin-settings.js` (own copy)

All use the same `div.textContent` → `div.innerHTML` technique. `ApiClient` and `ThreadRenderer` also expose `escapeHtml()` in their public API.

### Duplicate Loading Implementations

Two overlapping loading modules exist:
- `SkeletonLoader` — focused on skeleton HTML generation
- `LoadingStateManager` — broader scope (buttons, overlays, progress bars, skeletons)

`LoadingStateManager` has its own skeleton implementation that duplicates `SkeletonLoader`. Only `SkeletonLoader` is loaded in inbox.php; `LoadingStateManager` is **not loaded**.

### i18n Coverage Gap

Only `inbox.php` defines and injects `window.i18n` and `_t()`. Pages that load IIFE modules expecting `_t()` will fail if they don't include the i18n bridge. Currently this works because:
- All IIFE modules (except `ThemeManager`) are only loaded by inbox.php
- Standalone pages (settings, admin, etc.) use their own hardcoded strings

### CSS Architecture (for context)

inbox.php uses ITCSS methodology with these layers loaded in order:
```
settings/variables.css → settings/tokens.css → generic/reset.css → 
elements/base.css → objects/layout.css → components/*.css → utilities/helpers.css
```

Other pages use `main.css` (consolidated stylesheet).

### Potential Issues

1. **Dead code:** `thread-detail-renderer.js` (2390 lines) and `error-handler-integration-guide.js` (221 lines) serve no runtime purpose
2. **Inconsistent module patterns:** Top-level JS files use procedural style vs IIFE for modules
3. **No build step:** All 11+ scripts loaded as separate HTTP requests in inbox.php
4. **Tight coupling to inline globals:** Modules depend on `loadThreadDetail()`, `refreshThreadList()`, and `escapeHtml()` being defined in the page's inline `<script>`
5. **`loading-state-manager.js`** is defined but never loaded by any page
6. **i18n fragmentation:** 5 of 10 pages use hardcoded strings instead of the i18n system
