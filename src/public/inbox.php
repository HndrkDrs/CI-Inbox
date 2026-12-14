<?php
/**
 * Dashboard - Main Inbox View
 */

require_once __DIR__ . '/../bootstrap/page.php';

use CiInbox\App\Models\Thread;
use CiInbox\App\Models\ImapAccount;

$currentUser = ci_require_user();
$userSettings = [
    'signature' => $currentUser->signature ?? null,
    'auto_archive_hours' => $currentUser->auto_archive_hours ?? 72
];

// Check if user has personal IMAP account configured
$hasPersonalImap = ImapAccount::where('user_id', $currentUser->id)
    ->where('is_active', 1)
    ->exists();

// Get user's theme preference for theme module
$themeMode = $currentUser->theme_mode ?? 'auto';

// Team mailboxes this user may see (sidebar filter, labels on threads)
$mailboxAccess = new \CiInbox\App\Services\MailboxAccess();
$visibleMailboxIds = $mailboxAccess->visibleMailboxIds((int) $currentUser->id, (string) $currentUser->role);
$mailboxes = ImapAccount::where('is_shared', true)
    ->when($visibleMailboxIds !== null, fn ($q) => $q->whereIn('id', $visibleMailboxIds ?: [0]))
    ->orderBy('id')
    ->get(['id', 'name', 'email', 'is_active']);
$mailboxLabels = $mailboxes->mapWithKeys(fn ($m) => [$m->id => $m->label()])->all();

// "Waiting for our reply" marker: same number of days as the reminder
$reminderDays = (int) (\CiInbox\App\Models\SystemSetting::where('setting_key', 'housekeeping.reminder_days')->value('setting_value')
    ?? \CiInbox\App\Services\HousekeepingService::DEFAULTS['reminder_days']);
$overdueDays = function (Thread $thread) use ($reminderDays): int {
    if ($reminderDays <= 0 || !$thread->awaiting_reply_since || !in_array($thread->status, ['open', 'assigned'], true)) {
        return 0;
    }
    $days = (int) $thread->awaiting_reply_since->diffInDays(\Carbon\Carbon::now(), true);
    return $days >= $reminderDays ? $days : 0;
};

// Get threads (latest 50) with all needed relations
$threadQuery = Thread::with(['emails', 'labels', 'assignedUsers']);
$mailboxAccess->scopeThreads($threadQuery, (int) $currentUser->id, (string) $currentUser->role);
$threads = $threadQuery
    ->orderBy('last_message_at', 'desc')
    ->limit(50)
    ->get();

// Calculate senders for each thread
foreach ($threads as $thread) {
    $senders = $thread->emails->map(function($email) {
        $name = $email->from_name ?: $email->from_email;
        return [
            'email' => $email->from_email,
            'name' => $name,
            'initials' => ci_initials($name)
        ];
    })->unique('email')->values();
    
    $thread->senders = $senders;
}


$currentUserInitials = ci_initials($currentUser->name, $currentUser->email);
?>
<!DOCTYPE html>
<html lang="<?= i18n_lang() ?>" data-user-theme="<?= htmlspecialchars($themeMode) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
    <!-- i18n + user data: must load before modules that call _t() at load time -->
<script>
// Initialize global user settings for JavaScript
window.currentUserSettings = <?= json_encode($userSettings) ?>;
// Team mailboxes the user sees (id => label); filter + tag only with 2 or more
window.ciMailboxes = <?= json_encode((object) $mailboxLabels) ?>;
window.ciReminderDays = <?= (int) $reminderDays ?>;

// i18n translations for JavaScript
window.i18n = <?= json_encode([
    // Inbox page
    'inbox.loading_thread' => __('inbox.loading_thread'),
    'common.loading' => __('common.loading'),
    'inbox.load_error' => __('inbox.load_error'),
    'inbox.load_error_desc' => __('inbox.load_error_desc'),
    'common.error' => __('common.error'),
    'inbox.note_add_error' => __('inbox.note_add_error'),
    'inbox.search_no_results' => __('inbox.search_no_results'),
    'inbox.search_no_threads' => __('inbox.search_no_threads'),
    'inbox.search_error' => __('inbox.search_error'),
    'inbox.no_labels' => __('inbox.no_labels'),
    'inbox.load_error_short' => __('inbox.load_error_short'),
    'inbox.no_users' => __('inbox.no_users'),
    'inbox.no_subject' => __('inbox.no_subject'),
    // Status labels
    'inbox.status.open' => __('inbox.status.open'),
    'inbox.status.assigned' => __('inbox.status.assigned'),
    'inbox.status.pending' => __('inbox.status.pending'),
    'inbox.status.closed' => __('inbox.status.closed'),
    'inbox.status.archived' => __('inbox.status.archived'),
    // Thread detail (for thread-renderer.js)
    'thread.note_insert' => __('thread.note_insert'),
    'thread.no_personal_imap' => __('thread.no_personal_imap'),
    'thread.reply' => __('thread.reply'),
    'thread.reply_options' => __('thread.reply_options'),
    'thread.forward' => __('thread.forward'),
    'thread.reply_private' => __('thread.reply_private'),
    'thread.note' => __('thread.note'),
    'thread.more' => __('thread.more'),
    'thread.assign_user' => __('thread.assign_user'),
    'thread.edit_labels' => __('thread.edit_labels'),
    'thread.archive' => __('thread.archive'),
    'thread.mark_unread' => __('thread.mark_unread'),
    'thread.move' => __('thread.move'),
    'thread.delete' => __('thread.delete'),
    'thread.unread' => __('thread.unread'),
    'thread.to_prefix' => __('thread.to_prefix'),
    'thread.show_details' => __('thread.show_details'),
    'thread.hide_details' => __('thread.hide_details'),
    'thread.show_full_message' => __('thread.show_full_message'),
    'thread.remote_images_blocked' => __('thread.remote_images_blocked'),
    'thread.load_remote_images' => __('thread.load_remote_images'),
    'thread.attachments' => __('thread.attachments'),
    'thread.download' => __('thread.download'),
    'thread.unknown' => __('thread.unknown'),
    'thread.edited' => __('thread.edited'),
    'thread.edited_by' => __('thread.edited_by'),
    'thread.edit_note' => __('thread.edit_note'),
    'thread.delete_note' => __('thread.delete_note'),
    'thread.change_assignment' => __('thread.change_assignment'),
    'thread.change_status' => __('thread.change_status'),
    'thread.assigned_label' => __('thread.assigned_label'),
    'thread.not_assigned' => __('thread.not_assigned'),
    'thread.no_subject' => __('thread.no_subject'),
    // Common
    'common.save' => __('common.save'),
    'common.cancel' => __('common.cancel'),
    'common.delete' => __('common.delete'),
    'common.close' => __('common.close'),
    'common.confirm' => __('common.confirm'),
    'common.saving' => __('common.saving'),
    'common.are_you_sure' => __('common.are_you_sure'),
    'common.add' => __('common.add'),
    // Actions
    'action.move_not_implemented' => __('action.move_not_implemented'),
    'action.thread_marked_read' => __('action.thread_marked_read'),
    'action.thread_marked_unread' => __('action.thread_marked_unread'),
    'action.thread_archived' => __('action.thread_archived'),
    'action.thread_deleted' => __('action.thread_deleted'),
    'action.error_prefix' => __('action.error_prefix'),
    'action.select_thread' => __('action.select_thread'),
    'action.composer_not_loaded' => __('action.composer_not_loaded'),
    'action.confirm_delete_title' => __('action.confirm_delete_title'),
    'action.confirm_delete_message' => __('action.confirm_delete_message'),
    'action.this_thread' => __('action.this_thread'),
    'action.bulk_delete_title' => __('action.bulk_delete_title'),
    'action.confirm_delete_single' => __('action.confirm_delete_single'),
    'action.confirm_delete_count' => __('action.confirm_delete_count'),
    'action.action_irreversible' => __('action.action_irreversible'),
    'action.delete_all_count' => __('action.delete_all_count'),
    'action.threads_marked_read' => __('action.threads_marked_read'),
    'action.threads_marked_unread' => __('action.threads_marked_unread'),
    'action.threads_archived' => __('action.threads_archived'),
    'action.threads_deleted' => __('action.threads_deleted'),
    'action.show_trimmed' => __('action.show_trimmed'),
    'action.thread_select_list' => __('action.thread_select_list'),
    'action.archive_undo' => __('action.archive_undo'),
    'action.archive_undone' => __('action.archive_undone'),
    'action.archive_error' => __('action.archive_error'),
    'action.delete_error' => __('action.delete_error'),
    'action.status_error' => __('action.status_error'),
    'action.no_thread_selected' => __('action.no_thread_selected'),
    'action.label_picker_unavailable' => __('action.label_picker_unavailable'),
    'action.assignment_unavailable' => __('action.assignment_unavailable'),
    'action.list_refreshing' => __('action.list_refreshing'),
    // Context menu
    'context.assign_label' => __('context.assign_label'),
    'context.assign_user' => __('context.assign_user'),
    'context.change_status' => __('context.change_status'),
    'context.mark_read' => __('context.mark_read'),
    'context.mark_unread' => __('context.mark_unread'),
    'context.archive' => __('context.archive'),
    'context.delete' => __('context.delete'),
    // Notes
    'note.enter_text' => __('note.enter_text'),
    'note.thread_id_not_found' => __('note.thread_id_not_found'),
    'note.save_error' => __('note.save_error'),
    'note.confirm_delete' => __('note.confirm_delete'),
    'note.empty_error' => __('note.empty_error'),
    'note.add_placeholder' => __('note.add_placeholder'),
    // Email
    'email.show_details' => __('email.show_details'),
    'email.hide_details' => __('email.hide_details'),
    // Labels
    'label.no_labels' => __('label.no_labels'),
    'label.search_placeholder' => __('label.search_placeholder'),
    'label.updated' => __('label.updated'),
    'label.load_error' => __('label.load_error'),
    'label.updated_count' => __('label.updated_count'),
    'label.select_at_least_one' => __('label.select_at_least_one'),
    'label.update_error' => __('label.update_error'),
    'label.manage_title' => __('label.manage_title'),
    'label.title_bulk' => __('label.title_bulk'),
    // Assignment
    'assign.title' => __('assign.title'),
    'assign.no_users' => __('assign.no_users'),
    'assign.updated' => __('assign.updated'),
    'assign.load_error' => __('assign.load_error'),
    'assign.error' => __('assign.error'),
    // Status
    'status.open_desc' => __('status.open_desc'),
    'status.assigned_desc' => __('status.assigned_desc'),
    'status.closed_desc' => __('status.closed_desc'),
    'status.archived_desc' => __('status.archived_desc'),
    'status.click_to_set' => __('status.click_to_set'),
    'status.assigned_requires_users' => __('status.assigned_requires_users'),
    'status.changed_to' => __('status.changed_to'),
    'status.load_error' => __('status.load_error'),
    'status.remove_assignments_title' => __('status.remove_assignments_title'),
    'status.currently_assigned_to' => __('status.currently_assigned_to'),
    'status.should_remove_assignments' => __('status.should_remove_assignments'),
    'status.yes_remove' => __('status.yes_remove'),
    'status.assignments_removed' => __('status.assignments_removed'),
    'status.click_to_set_all' => __('status.click_to_set_all'),
    'status.changed_count' => __('status.changed_count'),
    'status.current_badge' => __('status.current_badge'),
    'status.change_title_bulk' => __('status.change_title_bulk'),
    // Composer
    'composer.send' => __('composer.send'),
    'composer.reply_title' => __('composer.reply_title'),
    'composer.forward_title' => __('composer.forward_title'),
    'composer.new_email_title' => __('composer.new_email_title'),
    'composer.private_reply_title' => __('composer.private_reply_title'),
    'composer.from_select' => __('composer.from_select'),
    'composer.from_prefix' => __('composer.from_prefix'),
    'composer.subject' => __('composer.subject'),
    'composer.message' => __('composer.message'),
    'composer.message_placeholder' => __('composer.message_placeholder'),
    'composer.attach_signature' => __('composer.attach_signature'),
    'composer.attachments' => __('composer.attachments'),
    'composer.template_insert' => __('composer.template_insert'),
    'inbox.overdue_days' => __('inbox.overdue_days'),
    'presence.composing' => __('presence.composing'),
    'thread.block_sender' => __('thread.block_sender'),
    'block.title' => __('block.title'),
    'block.message' => __('block.message'),
    'block.scope_address' => __('block.scope_address'),
    'block.scope_domain' => __('block.scope_domain'),
    'block.hint' => __('block.hint'),
    'block.confirm' => __('block.confirm'),
    'block.done' => __('block.done'),
    'block.no_sender' => __('block.no_sender'),
    'presence.viewing' => __('presence.viewing'),
    'presence.composer_also_writing' => __('presence.composer_also_writing'),
    'presence.composer_answered' => __('presence.composer_answered'),
    'presence.composer_new_mail' => __('presence.composer_new_mail'),
    'inbox.overdue_title' => __('inbox.overdue_title'),
    'composer.template_personal' => __('composer.template_personal'),
    'composer.from_mailbox' => __('composer.from_mailbox'),
    'composer.note_optional' => __('composer.note_optional'),
    'composer.note_placeholder' => __('composer.note_placeholder'),
    'composer.subject_placeholder' => __('composer.subject_placeholder'),
    'composer.load_error' => __('composer.load_error'),
    'composer.fill_required' => __('composer.fill_required'),
    'composer.compose_default' => __('composer.compose_default'),
    'composer.from_account' => __('composer.from_account'),
    'composer.loading_accounts' => __('composer.loading_accounts'),
    'composer.to' => __('composer.to'),
    'composer.to_comma_separated' => __('composer.to_comma_separated'),
    'composer.select_account' => __('composer.select_account'),
    'composer.full_thread_forwarded' => __('composer.full_thread_forwarded'),
    // Keyboard shortcuts
    'keyboard.nav' => __('keyboard.nav'),
    'keyboard.next_thread' => __('keyboard.next_thread'),
    'keyboard.prev_thread' => __('keyboard.prev_thread'),
    'keyboard.open_thread' => __('keyboard.open_thread'),
    'keyboard.back_to_list' => __('keyboard.back_to_list'),
    'keyboard.go_inbox' => __('keyboard.go_inbox'),
    'keyboard.go_archive' => __('keyboard.go_archive'),
    'keyboard.actions' => __('keyboard.actions'),
    'keyboard.reply' => __('keyboard.reply'),
    'keyboard.reply_all' => __('keyboard.reply_all'),
    'keyboard.forward' => __('keyboard.forward'),
    'keyboard.archive' => __('keyboard.archive'),
    'keyboard.delete' => __('keyboard.delete'),
    'keyboard.manage_labels' => __('keyboard.manage_labels'),
    'keyboard.assign' => __('keyboard.assign'),
    'keyboard.status_section' => __('keyboard.status_section'),
    'keyboard.status_open' => __('keyboard.status_open'),
    'keyboard.status_assigned' => __('keyboard.status_assigned'),
    'keyboard.status_closed' => __('keyboard.status_closed'),
    'keyboard.favorite' => __('keyboard.favorite'),
    'keyboard.compose_section' => __('keyboard.compose_section'),
    'keyboard.new_email' => __('keyboard.new_email'),
    'keyboard.send' => __('keyboard.send'),
    'keyboard.discard' => __('keyboard.discard'),
    'keyboard.global' => __('keyboard.global'),
    'keyboard.focus_search' => __('keyboard.focus_search'),
    'keyboard.refresh' => __('keyboard.refresh'),
    'keyboard.this_help' => __('keyboard.this_help'),
    'keyboard.no_email_selected' => __('keyboard.no_email_selected'),
    'keyboard.select_from_list' => __('keyboard.select_from_list'),
    'keyboard.help_hint' => __('keyboard.help_hint'),
    'keyboard.keyboard_shortcuts' => __('keyboard.keyboard_shortcuts'),
    'keyboard.navigate_hint' => __('keyboard.navigate_hint'),
    'keyboard.favorites_future' => __('keyboard.favorites_future'),
    // Error handler
    'error.network' => __('error.network'),
    'error.api' => __('error.api'),
    'error.validation' => __('error.validation'),
    'error.authentication' => __('error.authentication'),
    'error.permission' => __('error.permission'),
    'error.not_found' => __('error.not_found'),
    'error.server' => __('error.server'),
    'error.unknown' => __('error.unknown'),
    'error.fallback_prefix' => __('error.fallback_prefix'),
    'error.network_check' => __('error.network_check'),
    'error.unknown_short' => __('error.unknown_short'),
    // Onboarding
    'onboarding.welcome_name' => __('onboarding.welcome_name'),
    'onboarding.welcome_title' => __('onboarding.welcome_title'),
    'onboarding.welcome_content' => __('onboarding.welcome_content'),
    'onboarding.inbox_title' => __('onboarding.inbox_title'),
    'onboarding.inbox_content' => __('onboarding.inbox_content'),
    'onboarding.thread_title' => __('onboarding.thread_title'),
    'onboarding.thread_content' => __('onboarding.thread_content'),
    'onboarding.new_email_title' => __('onboarding.new_email_title'),
    'onboarding.new_email_content' => __('onboarding.new_email_content'),
    'onboarding.search_title' => __('onboarding.search_title'),
    'onboarding.search_content' => __('onboarding.search_content'),
    'onboarding.filter_title' => __('onboarding.filter_title'),
    'onboarding.filter_content' => __('onboarding.filter_content'),
    'onboarding.shortcuts_title' => __('onboarding.shortcuts_title'),
    'onboarding.shortcuts_content' => __('onboarding.shortcuts_content'),
    'onboarding.ready_title' => __('onboarding.ready_title'),
    'onboarding.ready_content' => __('onboarding.ready_content'),
    'onboarding.compose_name' => __('onboarding.compose_name'),
    'onboarding.compose_title' => __('onboarding.compose_title'),
    'onboarding.compose_content' => __('onboarding.compose_content'),
    'onboarding.recipient_title' => __('onboarding.recipient_title'),
    'onboarding.recipient_content' => __('onboarding.recipient_content'),
    'onboarding.subject_title' => __('onboarding.subject_title'),
    'onboarding.subject_content' => __('onboarding.subject_content'),
    'onboarding.send_title' => __('onboarding.send_title'),
    'onboarding.send_content' => __('onboarding.send_content'),
    'onboarding.labels_name' => __('onboarding.labels_name'),
    'onboarding.labels_title' => __('onboarding.labels_title'),
    'onboarding.labels_content' => __('onboarding.labels_content'),
    'onboarding.add_label_title' => __('onboarding.add_label_title'),
    'onboarding.add_label_content' => __('onboarding.add_label_content'),
    'onboarding.filter_labels_title' => __('onboarding.filter_labels_title'),
    'onboarding.filter_labels_content' => __('onboarding.filter_labels_content'),
    'onboarding.close_tour' => __('onboarding.close_tour'),
    'onboarding.skip' => __('onboarding.skip'),
    'onboarding.back' => __('onboarding.back'),
    'onboarding.next' => __('onboarding.next'),
    'onboarding.done' => __('onboarding.done'),
    'onboarding.tour_complete' => __('onboarding.tour_complete'),
    // Accessibility
    'a11y.skip_main' => __('a11y.skip_main'),
    'a11y.skip_nav' => __('a11y.skip_nav'),
    'a11y.loading' => __('a11y.loading'),
    'a11y.loading_default' => __('a11y.loading_default'),
    'a11y.button_loading' => __('a11y.button_loading'),
    // Push notifications
    'push.enable' => __('push.enable'),
    'push.disable' => __('push.disable'),
    'push.enabled' => __('push.enabled'),
    'push.disabled' => __('push.disabled'),
    'push.denied' => __('push.denied'),
    'push.ios_hint' => __('push.ios_hint'),
    'push.error' => __('push.error'),
]) ?>;

// Helper: Get i18n translation in JavaScript (supports {placeholder} replacement)
function _t(key, params) {
    var str = (window.i18n && window.i18n[key]) ? window.i18n[key] : key;
    if (params) {
        Object.keys(params).forEach(function(k) {
            str = str.replace(new RegExp('\\{' + k + '\\}', 'g'), params[k]);
        });
    }
    return str;
}

// Current user data (for note authorship, etc.)
window.currentUser = {
    id: <?= $currentUser->id ?>,
    name: <?= json_encode($currentUser->name ?? $currentUser->username ?? $currentUser->email) ?>,
    email: <?= json_encode($currentUser->email) ?>
};
</script>
    <script src="/assets/js/csrf-protection.js<?= asset_version() ?>"></script>
    <script src="/assets/js/utils.js<?= asset_version() ?>"></script>
    <title><?= __('inbox.title') ?></title>
    <!-- Main CSS with all components (ITCSS architecture) -->
    <link rel="stylesheet" href="/assets/css/main.css<?= asset_version() ?>">
    
    <!-- Theme Module -->
    <script src="/assets/js/theme-switcher.js<?= asset_version() ?>"></script>
    
    <!-- User session data for JavaScript -->
    <script>
        window.currentUserId = <?= json_encode($_SESSION['user_id'] ?? null) ?>;
        window.currentUserEmail = <?= json_encode($_SESSION['user_email'] ?? null) ?>;
        window.userHasPersonalImap = <?= json_encode($hasPersonalImap ?? false) ?>;
    </script>
    
    <!-- Modular JavaScript Architecture -->
    <!-- Load order: ErrorHandler → Accessibility → ApiClient → UiComponents → ThreadRenderer → InboxManager → Keyboard → Onboarding -->
    <script src="/assets/js/modules/error-handler.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/accessibility.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/api-client.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/ui-components.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/thread-renderer.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/inbox-manager.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/skeleton-loader.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/keyboard-shortcuts.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/user-onboarding.js<?= asset_version() ?>"></script>
    
    <script src="/assets/js/email-composer.js<?= asset_version() ?>"></script>
    <script src="/assets/js/modules/presence.js<?= asset_version() ?>"></script>
<?php include __DIR__ . '/../views/partials/pwa-head.php'; ?>
</head>
<body class="l-app">
    <!-- Header -->
    <header class="c-header l-app__header">
        <div class="c-header__left">
            <!-- Mobile: open navigation drawer -->
            <button type="button" class="c-header__menu-btn" id="mobile-menu-btn"
                    aria-label="<?= __('mobile.open_menu') ?>" aria-controls="app-sidebar" aria-expanded="false">
                <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                </svg>
            </button>
            <a href="/inbox.php" class="c-header__logo-link">
                <svg class="c-header__logo" width="32" height="32" viewBox="0 0 48 48" fill="none">
                    <path d="M12 18L24 26L36 18M12 18V30C12 30.5304 12.2107 31.0391 12.5858 31.4142C12.9609 31.7893 13.4696 32 14 32H34C34.5304 32 35.0391 31.7893 35.4142 31.4142C35.7893 31.0391 36 30.5304 36 30V18M12 18C12 17.4696 12.2107 16.9609 12.5858 16.5858C12.9609 16.2107 13.4696 16 14 16H34C34.5304 16 35.0391 16.2107 35.4142 16.5858C35.7893 16.9609 36 17.4696 36 18Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <h1 class="c-header__title">CI-Inbox</h1>
            </a>
        </div>
        
        <div class="c-header__center">
            <input type="search" class="c-header__search" id="global-search" placeholder="<?= __('inbox.search_placeholder') ?>">
        </div>
        
        <div class="c-header__right">
            <!-- New Email Button -->
            <button class="c-button c-button--primary c-button--sm" id="new-email-btn" title="<?= __('inbox.new_email') ?>">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                </svg>
                <span><?= __('inbox.new_email') ?></span>
            </button>
            
            <!-- User Dropdown -->
            <div class="c-user-dropdown">
                <button class="c-user-dropdown__trigger" id="user-dropdown-trigger" aria-expanded="false">
                    <div class="c-avatar c-avatar--sm">
                        <span class="c-avatar__initials"><?= htmlspecialchars($currentUserInitials) ?></span>
                    </div>
                    <svg class="c-user-dropdown__chevron" width="16" height="16" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd"/>
                    </svg>
                </button>
                
                <div class="c-user-dropdown__menu" id="user-dropdown-menu">
                    <!-- User Section -->
                    <div class="c-user-dropdown__header">
                        <div class="c-avatar c-avatar--md">
                            <span class="c-avatar__initials"><?= htmlspecialchars($currentUserInitials) ?></span>
                        </div>
                        <div class="c-user-dropdown__info">
                            <div class="c-user-dropdown__name"><?= htmlspecialchars($_SESSION['user_name'] ?? 'User') ?></div>
                            <div class="c-user-dropdown__email-small"><?= htmlspecialchars($_SESSION['user_email']) ?></div>
                        </div>
                    </div>
                    
                    <div class="c-user-dropdown__divider"></div>
                    
                    <!-- Menu Items -->
                    
                    <div class="c-user-dropdown__divider"></div>
                    
                    <a href="/inbox.php" class="c-user-dropdown__item c-user-dropdown__item--active">
                        <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor">
                            <path d="M2.003 5.884L10 9.882l7.997-3.998A2 2 0 0016 4H4a2 2 0 00-1.997 1.884z"/>
                            <path d="M18 8.118l-8 4-8-4V14a2 2 0 002 2h12a2 2 0 002-2V8.118z"/>
                        </svg>
                        <span><?= __('nav.inbox') ?></span>
                    </a>
                    
                    <a href="/settings.php" class="c-user-dropdown__item">
                        <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M10 9a3 3 0 100-6 3 3 0 000 6zm-7 9a7 7 0 1114 0H3z" clip-rule="evenodd"/>
                        </svg>
                        <span><?= __('nav.profile') ?></span>
                    </a>

                    <!-- Push notifications for this device (hidden if unsupported) -->
                    <button type="button" class="c-user-dropdown__item" id="push-toggle-btn" hidden>
                        <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/>
                        </svg>
                        <span id="push-toggle-label"><?= __('push.enable') ?></span>
                    </button>
                    
                    <?php if (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin'): ?>
                    <a href="/admin-settings.php" class="c-user-dropdown__item">
                        <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M11.49 3.17c-.38-1.56-2.6-1.56-2.98 0a1.532 1.532 0 01-2.286.948c-1.372-.836-2.942.734-2.106 2.106.54.886.061 2.042-.947 2.287-1.561.379-1.561 2.6 0 2.978a1.532 1.532 0 01.947 2.287c-.836 1.372.734 2.942 2.106 2.106a1.532 1.532 0 012.287.947c.379 1.561 2.6 1.561 2.978 0a1.533 1.533 0 012.287-.947c1.372.836 2.942-.734 2.106-2.106a1.533 1.533 0 01.947-2.287c1.561-.379 1.561-2.6 0-2.978a1.532 1.532 0 01-.947-2.287c.836-1.372-.734-2.942-2.106-2.106a1.532 1.532 0 01-2.287-.947zM10 13a3 3 0 100-6 3 3 0 000 6z" clip-rule="evenodd"/>
                        </svg>
                        <span><?= __('nav.admin_settings') ?></span>
                    </a>
                    <?php endif; ?>                    <div class="c-user-dropdown__divider"></div>
                    
                    <form method="POST" action="/logout.php" style="margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(ci_csrf_token()) ?>">
                        <button type="submit" class="c-user-dropdown__item c-user-dropdown__item--danger">
                            <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M3 3a1 1 0 00-1 1v12a1 1 0 001 1h12a1 1 0 001-1V4a1 1 0 00-1-1H3zm11 4.414l-4.293 4.293a1 1 0 01-1.414 0L4 7.414 5.414 6l3.293 3.293L13.586 6 15 7.414z" clip-rule="evenodd"/>
                            </svg>
                            <span><?= __('nav.logout') ?></span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    <!-- Sidebar -->
    <aside class="c-sidebar l-app__sidebar" id="app-sidebar">
            <button class="c-button c-button--primary c-button--block" id="sidebar-new-email-btn">
                <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                </svg>
                <?= __('inbox.new_email') ?>
            </button>
            
            <nav class="c-sidebar__nav">
                <!-- Ordner Section -->
                <a href="#" class="c-sidebar__link is-active" id="filter-inbox">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"/>
                    </svg>
                    <span><?= __('nav.inbox') ?></span>
                    <span class="c-badge"><?= count($threads) ?></span>
                </a>
                
                <a href="#" class="c-sidebar__link" id="show-archived-filter">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"/>
                    </svg>
                    <span><?= __('inbox.sidebar_archive') ?></span>
                </a>

                <?php $overdueCount = $reminderDays > 0 ? $threads->filter(fn ($t) => $overdueDays($t) > 0)->count() : 0; ?>
                <?php if ($reminderDays > 0): ?>
                <a href="#" class="c-sidebar__link" id="show-overdue-filter">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <span><?= __('inbox.sidebar_overdue') ?></span>
                    <span class="c-badge c-badge--warning" id="overdue-count"<?= $overdueCount ? '' : ' hidden' ?>><?= $overdueCount ?></span>
                </a>
                <?php endif; ?>

                <?php if (count($mailboxLabels) > 1): ?>
                <!-- Team mailboxes -->
                <div class="c-sidebar__divider"></div>
                <div class="c-sidebar__heading"><?= __('inbox.sidebar_mailboxes') ?></div>
                <?php foreach ($mailboxLabels as $mailboxId => $mailboxLabel): ?>
                <a href="#" class="c-sidebar__link js-mailbox-filter" data-mailbox-id="<?= (int) $mailboxId ?>">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                    </svg>
                    <span><?= htmlspecialchars($mailboxLabel) ?></span>
                </a>
                <?php endforeach; ?>
                <?php endif; ?>
                
                <!-- Divider -->
                <div class="c-sidebar__divider"></div>
                
                <!-- Filter Section -->
                <a href="#" class="c-sidebar__link" id="status-filter-toggle">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                    </svg>
                    <span><?= __('inbox.sidebar_status') ?></span>
                    <svg class="c-sidebar__dropdown-icon" width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="margin-left: auto;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                    </svg>
                </a>
                
                <div class="c-status-filter" id="status-filter-dropdown" style="display: none;">
                    <div class="c-status-filter__item" data-status="open">
                        <span class="c-badge c-badge--primary"><?= __('inbox.status.open') ?></span>
                    </div>
                    <div class="c-status-filter__item" data-status="assigned">
                        <span class="c-badge c-badge--warning"><?= __('inbox.status.assigned') ?></span>
                    </div>
                    <div class="c-status-filter__item" data-status="closed">
                        <span class="c-badge c-badge--success"><?= __('inbox.status.closed') ?></span>
                    </div>
                </div>
                
                <a href="#" class="c-sidebar__link" id="labels-filter-toggle">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/>
                    </svg>
                    <span><?= __('inbox.sidebar_labels') ?></span>
                    <svg class="c-sidebar__dropdown-icon" width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="margin-left: auto;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                    </svg>
                </a>
                
                <div class="c-label-filter" id="label-filter-dropdown" style="display: none;">
                    <div class="c-label-filter__loading"><?= __('inbox.loading_labels') ?></div>
                </div>
                
                <a href="#" class="c-sidebar__link" id="users-filter-toggle">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/>
                    </svg>
                    <span><?= __('inbox.sidebar_assigned') ?></span>
                    <svg class="c-sidebar__dropdown-icon" width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="margin-left: auto;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                    </svg>
                </a>
                
                <div class="c-label-filter" id="user-filter-dropdown" style="display: none;">
                    <div class="c-label-filter__loading"><?= __('inbox.loading_users') ?></div>
                </div>
            </nav>
        </aside>

        <!-- Main Content -->
        <main class="l-app__main">
            <div class="c-inbox">
                <!-- Toolbar: Split into List and Detail sections -->
                <div class="c-inbox__toolbar-list">
                    <h2 class="c-inbox__title"><?= __('nav.inbox') ?></h2>
                    <div class="c-inbox__actions">
                        <button class="c-button c-button--secondary c-button--sm c-button--icon" id="toggle-sort" title="<?= __('inbox.sort_reverse') ?>">
                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" class="sort-icon-desc">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4h13M3 8h9m-9 4h9m5-4v12m0 0l-4-4m4 4l4-4"/>
                            </svg>
                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" class="sort-icon-asc" style="display: none;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4h13M3 8h9m-9 4h6m4 0l4-4m0 0l4 4m-4-4v12"/>
                            </svg>
                        </button>
                        <button class="c-button c-button--secondary c-button--sm c-button--icon" id="toggle-multiselect" title="<?= __('inbox.multiselect') ?>">
                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
                            </svg>
                        </button>
                        <button class="c-button c-button--secondary c-button--sm c-button--icon" id="refresh-threads-btn" title="<?= __('inbox.refresh') ?>">
                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                            </svg>
                        </button>
                    </div>
                </div>
                
                <div class="c-inbox__toolbar-detail">
                    <!-- Mobile: back to thread list -->
                    <button type="button" class="c-inbox__back-btn" id="mobile-back-btn" aria-label="<?= __('mobile.back_to_list') ?>">
                        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                        </svg>
                    </button>
                    <h2 class="c-inbox__title" id="detail-title"><?= __('inbox.select_thread') ?></h2>
                    <div class="c-inbox__actions" id="detail-actions" style="display: none;">
                        <!-- Will be populated when thread is selected -->
                    </div>
                </div>

                <!-- Thread List (Left Panel) -->
                <div class="c-inbox__thread-list">
                    <div class="c-thread-list">
                    <?php if ($threads->isEmpty()): ?>
                        <div class="c-empty-state">
                            <svg width="64" height="64" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"/>
                            </svg>
                            <h3><?= __('inbox.no_emails') ?></h3>
                            <p><?= __('inbox.inbox_empty') ?></p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($threads as $thread): ?>
                            <div class="c-thread-item <?= $thread->is_read ? '' : 'is-unread' ?>" data-thread-id="<?= $thread->id ?>" data-mailbox-id="<?= (int) $thread->imap_account_id ?>"<?= $overdueDays($thread) ? ' data-overdue="1"' : '' ?>>
                                <!-- Sender Avatars Stack -->
                                <div class="c-thread-item__avatars">
                                    <?php 
                                    $maxAvatars = 3;
                                    $senderCount = count($thread->senders);
                                    $displaySenders = array_slice($thread->senders->toArray(), 0, $maxAvatars);
                                    $colors = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6'];
                                    ?>
                                    <?php foreach ($displaySenders as $index => $sender): ?>
                                        <div class="c-avatar c-avatar--sm" 
                                             style="--avatar-color: <?= $colors[$index % count($colors)] ?>; z-index: <?= $maxAvatars - $index ?>;"
                                             title="<?= htmlspecialchars($sender['name']) ?>">
                                            <?= htmlspecialchars($sender['initials']) ?>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if ($senderCount > $maxAvatars): ?>
                                        <div class="c-avatar c-avatar--sm c-avatar--more" title="<?= __('inbox.more_senders', ['count' => $senderCount - $maxAvatars]) ?>">
                                            +<?= $senderCount - $maxAvatars ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="c-thread-item__content">
                                    <div class="c-thread-item__header">
                                        <span class="c-thread-item__sender"><?= htmlspecialchars($thread->sender_name ?: $thread->sender_email) ?></span>
                                        <span class="c-thread-item__time"><?= $thread->last_message_at?->diffForHumans() ?? 'N/A' ?></span>
                                    </div>
                                    
                                    <div class="c-thread-item__subject">
                                        <?php if ($thread->message_count > 1): ?>
                                            <span class="c-badge c-badge--primary"><?= $thread->message_count ?></span>
                                        <?php endif; ?>
                                        <?= htmlspecialchars($thread->subject ?: __('inbox.no_subject')) ?>
                                    </div>
                                    
                                    <div class="c-thread-item__preview">
                                        <?= htmlspecialchars(mb_substr(strip_tags($thread->preview ?? ''), 0, 100)) ?>...
                                    </div>
                                    
                                    <!-- Meta: Status, Labels, Assigned Users -->
                                    <div class="c-thread-item__meta">
                                        <!-- Status Badge -->
                                        <?php 
                                        $statusColors = [
                                            'open' => 'primary',
                                            'assigned' => 'warning',
                                            'pending' => 'warning',
                                            'closed' => 'success',
                                            'archived' => 'neutral'
                                        ];
                                        $statusLabels = [
                                            'open' => __('inbox.status.open'),
                                            'assigned' => __('inbox.status.assigned'),
                                            'pending' => __('inbox.status.pending'),
                                            'closed' => __('inbox.status.closed'),
                                            'archived' => __('inbox.status.archived')
                                        ];
                                        $statusColor = $statusColors[$thread->status] ?? 'neutral';
                                        $statusLabel = $statusLabels[$thread->status] ?? ucfirst($thread->status);
                                        ?>
                                        <span class="c-badge c-badge--<?= $statusColor ?>"><?= $statusLabel ?></span>
                                        <?php if (count($mailboxLabels) > 1 && isset($mailboxLabels[$thread->imap_account_id])): ?>
                                            <span class="c-mailbox-tag"><?= htmlspecialchars($mailboxLabels[$thread->imap_account_id]) ?></span>
                                        <?php endif; ?>
                                        <?php if ($waiting = $overdueDays($thread)): ?>
                                            <span class="c-overdue-tag" title="<?= htmlspecialchars(__('inbox.overdue_title')) ?>"><?= htmlspecialchars(sprintf(__('inbox.overdue_days'), $waiting)) ?></span>
                                        <?php endif; ?>
                                        
                                        <!-- Labels -->
                                        <?php if ($thread->labels && count($thread->labels) > 0): ?>
                                            <?php foreach ($thread->labels as $label): ?>
                                                <span class="c-label-tag" style="--label-color: <?= htmlspecialchars($label->color) ?>">
                                                    <?= htmlspecialchars($label->name) ?>
                                                </span>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                        
                                        <!-- Assigned Users -->
                                        <?php if ($thread->assignedUsers && count($thread->assignedUsers) > 0): ?>
                                            <div class="c-thread-item__assigned">
                                                <?php foreach ($thread->assignedUsers as $user): ?>
                                                    <?php
                                                    $name = $user->name ?? $user->email;
                                                    $initials = ci_initials($name);
                                                    // Use avatar_color from database (with fallback)
                                                    $colorNum = $user->avatar_color ?? (($user->id % 8) + 1);
                                                    $colorClass = "c-avatar--color-{$colorNum}";
                                                    ?>
                                                    <div class="c-avatar c-avatar--xs <?= $colorClass ?>" title="<?= htmlspecialchars($name) ?>">
                                                        <?= htmlspecialchars($initials) ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </div>
                </div>

                <!-- Thread Detail (Right Panel) -->
                <div class="c-inbox__thread-detail">
                    <div class="c-inbox__thread-detail-empty">
                        <svg width="80" height="80" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                        </svg>
                        <h3><?= __('inbox.no_email_selected') ?></h3>
                        <p><?= __('inbox.no_email_selected_desc') ?></p>
                    </div>
                </div>
                </div>
            </div>
        </main>

    <!-- Mobile: drawer backdrop + floating "new email" button -->
    <div class="c-sidebar-backdrop" id="sidebar-backdrop" hidden></div>
    <button type="button" class="c-fab c-inbox__fab" id="mobile-new-email-btn" aria-label="<?= __('inbox.new_email') ?>">
        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
        </svg>
    </button>
</body>

<!-- Inbox Application Logic -->
<script src="/assets/js/inbox-app.js<?= asset_version() ?>"></script>
<script src="/assets/js/modules/mobile-nav.js<?= asset_version() ?>"></script>
<script src="/assets/js/modules/push-client.js<?= asset_version() ?>"></script>
</html>
