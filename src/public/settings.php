<?php
/**
 * User Settings Page
 * 
 * Features:
 * - Profile & Avatar Management
 * - Password Change
 * - Personal IMAP Accounts
 * - Email Signatures (Future)
 * - Notification Preferences (Future)
 */

require_once __DIR__ . '/../bootstrap/page.php';

$user = ci_require_user();
$userEmail = $user->email;
$userId = $user->id;
$userName = $user->name ?? $user->email;
$userInitials = ci_initials($user->name, $user->email);
$themeMode = $user->theme_mode ?? 'auto';

?>
<!DOCTYPE html>
<html lang="<?= i18n_lang() ?>" data-user-theme="<?= htmlspecialchars($themeMode) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
    <script src="/assets/js/csrf-protection.js<?= asset_version() ?>"></script>
    <script src="/assets/js/utils.js<?= asset_version() ?>"></script>
    <script src="/assets/js/utils.js<?= asset_version() ?>"></script>
    <title><?= __('settings.title') ?></title>
    
    <!-- Main CSS with all components -->
    <link rel="stylesheet" href="/assets/css/main.css<?= asset_version() ?>">
    
    <!-- Theme Module Assets -->
    <script src="/assets/js/theme-switcher.js<?= asset_version() ?>"></script>
<?php include __DIR__ . '/../views/partials/pwa-head.php'; ?>
</head>
<body>
    <!-- Header using reusable partial -->
    <?php 
    $pageTitle = __('settings.page_title');
    $activePage = 'settings';
    include __DIR__ . '/../views/partials/header.php';
    ?>
    
    <div class="c-settings-container">
        <!-- Tabs -->
        <div class="c-tabs">
            <button class="c-tabs__tab is-active" data-tab="profile"><?= __('settings.tab.profile') ?></button>
            <button class="c-tabs__tab" data-tab="imap"><?= __('settings.tab.imap') ?></button>
            <button class="c-tabs__tab" data-tab="signatures"><?= __('settings.tab.signatures') ?></button>
            <button class="c-tabs__tab" data-tab="templates"><?= __('settings.tab.templates') ?></button>
            <button class="c-tabs__tab" data-tab="security"><?= __('settings.tab.security') ?></button>
        </div>
        
        <!-- Profile Tab -->
        <div class="c-tabs__content is-active" id="profile-tab">
            <div class="c-settings-section">
                <div class="c-settings-section__header">
                    <h2 class="c-settings-section__title"><?= __('settings.profile.title') ?></h2>
                </div>
                
                <div id="profile-alert" class="c-alert" style="display: none;"></div>
                
                <form id="profile-form">
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="profile-name"><?= __('settings.profile.name') ?></label>
                        <input class="c-input" type="text" id="profile-name" name="name" required>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="profile-email"><?= __('settings.profile.email') ?></label>
                        <input class="c-input" type="email" id="profile-email" name="email" required>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="profile-timezone"><?= __('settings.profile.timezone') ?></label>
                        <select class="c-select" id="profile-timezone" name="timezone">
                            <option value="UTC">UTC</option>
                            <option value="Europe/Berlin">Europe/Berlin</option>
                            <option value="Europe/London">Europe/London</option>
                            <option value="America/New_York">America/New_York</option>
                            <option value="America/Los_Angeles">America/Los_Angeles</option>
                        </select>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="profile-language"><?= __('settings.profile.language') ?></label>
                        <select class="c-select" id="profile-language" name="language">
                            <option value="de">Deutsch</option>
                            <option value="en">English</option>
                        </select>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="profile-theme"><?= __('settings.profile.theme') ?></label>
                        <select class="c-select" id="profile-theme" name="theme_mode">
                            <option value="auto"><?= __('settings.profile.theme.auto') ?></option>
                            <option value="light"><?= __('settings.profile.theme.light') ?></option>
                            <option value="dark"><?= __('settings.profile.theme.dark') ?></option>
                        </select>
                        <small class="c-input-group__help">
                            <?= __('settings.profile.theme.help') ?>
                        </small>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label"><?= __('settings.profile.avatar_color') ?></label>
                        <div class="c-avatar-picker">
                            <?php for ($i = 1; $i <= 8; $i++): ?>
                                <label class="c-avatar-picker__option" title="Color <?= $i ?>">
                                    <input type="radio" name="avatar_color" value="<?= $i ?>" 
                                           id="color-<?= $i ?>" class="c-avatar-picker__radio">
                                    <div class="c-avatar c-avatar--lg c-avatar--color-<?= $i ?> c-avatar-picker__preview">
                                        <?= htmlspecialchars($userInitials) ?>
                                    </div>
                                </label>
                            <?php endfor; ?>
                        </div>
                        <small class="c-input-group__help">
                            <?= __('settings.profile.avatar_help') ?>
                        </small>
                    </div>
                    
                    <!-- Avatar picker styles now in _settings.css -->
                    
                    <button type="submit" class="c-button c-button--primary"><?= __('settings.profile.save') ?></button>
                </form>
            </div>
        </div>
        
        <!-- Personal IMAP Tab -->
        <div class="c-tabs__content" id="imap-tab">
            <div class="c-settings-section">
                <div class="c-settings-section__header c-settings-section__header--with-actions">
                    <h2 class="c-settings-section__title"><?= __('settings.imap.title') ?></h2>
                    <button class="c-button c-button--primary" id="add-imap-btn">
                        <span>+ <?= __('settings.imap.add') ?></span>
                    </button>
                </div>
                
                <div id="imap-alert" class="c-alert" style="display: none;"></div>
                
                <ul class="c-settings-list" id="imap-accounts-list">
                    <!-- Accounts will be loaded here -->
                </ul>
                
                <div class="c-empty-state" id="imap-empty-state" style="display: none;">
                    <svg class="c-empty-state__icon" fill="currentColor" viewBox="0 0 20 20">
                        <path d="M2.003 5.884L10 9.882l7.997-3.998A2 2 0 0016 4H4a2 2 0 00-1.997 1.884z"></path>
                        <path d="M18 8.118l-8 4-8-4V14a2 2 0 002 2h12a2 2 0 002-2V8.118z"></path>
                    </svg>
                    <p class="c-empty-state__title"><?= __('settings.imap.empty_title') ?></p>
                    <p class="c-empty-state__description"><?= __('settings.imap.empty_description') ?></p>
                </div>
            </div>
        </div>
        
        <!-- Email Signatures Tab -->
        <div class="c-tabs__content" id="signatures-tab">
            <div class="c-settings-section">
                <div class="c-settings-section__header c-settings-section__header--with-actions">
                    <h2 class="c-settings-section__title"><?= __('settings.signatures.title') ?></h2>
                    <button class="c-button c-button--primary" id="add-signature-btn">
                        <span>+ <?= __('settings.signatures.add') ?></span>
                    </button>
                </div>
                
                <div id="signature-alert" class="c-alert is-hidden"></div>
                
                <div id="smtp-warning" class="c-alert c-alert--warning" style="display: none;">
                    <strong>Note:</strong> SMTP is not configured. Only global signatures are available. Please configure SMTP to create personal signatures.
                </div>
                
                <ul class="c-settings-list" id="signatures-list">
                    <!-- Signatures will be loaded here -->
                </ul>
                
                <div class="c-empty-state" id="signatures-empty-state" style="display: none;">
                    <svg class="c-empty-state__icon" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/>
                    </svg>
                    <p class="c-empty-state__title"><?= __('settings.signatures.empty_title') ?></p>
                    <p class="c-empty-state__description"><?= __('settings.signatures.empty_description') ?></p>
                </div>
            </div>
        </div>
        
        <!-- Text Templates Tab -->
        <div class="c-tabs__content" id="templates-tab">
            <div class="c-settings-section">
                <div class="c-settings-section__header c-settings-section__header--with-actions">
                    <h2 class="c-settings-section__title"><?= __('settings.templates.title') ?></h2>
                    <button class="c-button c-button--primary" id="add-template-btn">
                        <span>+ <?= __('settings.templates.add') ?></span>
                    </button>
                </div>
                <p class="c-settings-section__description"><?= __('settings.templates.intro') ?></p>
                <div id="template-alert" class="c-alert is-hidden"></div>
                <ul class="c-settings-list" id="templates-list"></ul>
                <div class="c-empty-state" id="templates-empty-state" style="display: none;">
                    <p class="c-empty-state__title"><?= __('settings.templates.empty_title') ?></p>
                    <p class="c-empty-state__description"><?= __('settings.templates.empty_description') ?></p>
                </div>
            </div>
        </div>

        <!-- Security Tab -->
        <div class="c-tabs__content" id="security-tab">
            <div class="c-settings-section">
                <div class="c-settings-section__header">
                    <h2 class="c-settings-section__title"><?= __('settings.password.title') ?></h2>
                </div>
                
                <div id="password-alert" class="c-alert" style="display: none;"></div>
                
                <form id="password-form">
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="current-password"><?= __('settings.password.current') ?></label>
                        <input class="c-input" type="password" id="current-password" name="current_password" required>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="new-password"><?= __('settings.password.new') ?></label>
                        <input class="c-input" type="password" id="new-password" name="new_password" required minlength="8">
                        <small class="c-input-group__help" style="color: #666;"><?= __('settings.password.min_length') ?></small>
                    </div>
                    
                    <div class="c-input-group">
                        <label class="c-input-group__label" for="confirm-password"><?= __('settings.password.confirm') ?></label>
                        <input class="c-input" type="password" id="confirm-password" name="confirm_password" required>
                    </div>
                    
                    <button type="submit" class="c-button c-button--primary"><?= __('settings.password.change') ?></button>
                </form>
            </div>

            <!-- Two-factor authentication -->
            <div class="c-settings-section" id="twofa-section">
                <div class="c-settings-section__header">
                    <h2 class="c-settings-section__title"><?= __('settings.2fa.title') ?></h2>
                </div>
                <p class="c-settings-section__intro"><?= __('settings.2fa.intro') ?></p>
                <div id="twofa-alert" class="c-alert" style="display: none;"></div>

                <!-- State: off -->
                <div id="twofa-off" hidden>
                    <p><strong><?= __('settings.2fa.status_off') ?></strong></p>
                    <button type="button" class="c-button c-button--primary" id="twofa-start"><?= __('settings.2fa.setup') ?></button>
                </div>

                <!-- State: setup in progress -->
                <div id="twofa-setup" hidden>
                    <ol class="c-twofa-steps">
                        <li><?= __('settings.2fa.step_scan') ?></li>
                    </ol>
                    <div class="c-twofa-qr">
                        <img id="twofa-qr" alt="<?= __('settings.2fa.qr_alt') ?>" width="200" height="200">
                        <div>
                            <p class="c-input-group__help"><?= __('settings.2fa.manual') ?></p>
                            <code id="twofa-secret" class="c-twofa-secret"></code>
                            <p><a id="twofa-open-app" href="#"><?= __('settings.2fa.open_app') ?></a></p>
                        </div>
                    </div>
                    <p><strong><?= __('settings.2fa.backup_title') ?></strong> <?= __('settings.2fa.backup_hint') ?></p>
                    <pre id="twofa-backup-codes" class="c-twofa-codes"></pre>
                    <form id="twofa-enable-form">
                        <div class="c-input-group">
                            <label class="c-input-group__label" for="twofa-code"><?= __('settings.2fa.step_code') ?></label>
                            <input class="c-input" type="text" id="twofa-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
                        </div>
                        <button type="submit" class="c-button c-button--primary"><?= __('settings.2fa.enable') ?></button>
                        <button type="button" class="c-button" id="twofa-cancel"><?= __('common.cancel') ?></button>
                    </form>
                </div>

                <!-- State: on -->
                <div id="twofa-on" hidden>
                    <p><strong><?= __('settings.2fa.status_on') ?></strong> <span id="twofa-backup-left"></span></p>
                    <form id="twofa-disable-form">
                        <div class="c-input-group">
                            <label class="c-input-group__label" for="twofa-disable-code"><?= __('settings.2fa.disable_code') ?></label>
                            <input class="c-input" type="text" id="twofa-disable-code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required>
                        </div>
                        <button type="submit" class="c-button c-button--danger"><?= __('settings.2fa.disable') ?></button>
                    </form>
                </div>
            </div>
            <script>
                window.TWOFA_I18N = <?= json_encode([
                    'enabled' => __('settings.2fa.enabled_ok'),
                    'disabled' => __('settings.2fa.disabled_ok'),
                    'backup_left' => __('settings.2fa.backup_left'),
                    'error' => __('settings.2fa.error'),
                ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
            </script>
        </div>
    </div>
    
    <!-- Add/Edit IMAP Account Modal -->
    <div class="c-modal c-modal--large" id="imap-modal">
        <div class="c-modal__dialog">
            <div class="c-modal__content">
                <div class="c-modal__header">
                    <h2 class="c-modal__title" id="imap-modal-title"><?= __('settings.imap.add') ?></h2>
                    <button type="button" class="c-modal__close" id="imap-modal-close">&times;</button>
                    <div id="imap-modal-alert" class="c-alert is-hidden" style="margin-top: 1rem;"></div>
                </div>
                <div class="c-modal__body">
                    <!-- Auto-discover hint -->
            <div class="c-autodiscover-hint">
                <svg class="c-autodiscover-hint__icon" width="20" height="20" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/>
                </svg>
                <div class="c-autodiscover-hint__text">
                    <strong><?= __('settings.imap.quick_setup') ?></strong> <?= __('settings.imap.autodiscover_hint') ?>
                </div>
                <button type="button" id="imap-autodiscover-button" class="c-button c-button--primary c-autodiscover-hint__button">
                    <?= __('settings.imap.autodiscover') ?>
                </button>
            </div>
            
            <form id="imap-form">
                <input type="hidden" id="imap-id" name="id">
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="imap-label"><?= __('settings.imap.account_label') ?></label>
                    <input class="c-input" type="text" id="imap-label" name="label" placeholder="My Gmail Account" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="imap-email"><?= __('settings.imap.email_address') ?></label>
                    <input class="c-input" type="email" id="imap-email" name="email" placeholder="user@example.com" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="imap-host"><?= __('settings.imap.server') ?></label>
                    <input class="c-input" type="text" id="imap-host" name="imap_host" placeholder="imap.gmail.com" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="imap-port"><?= __('settings.imap.port') ?></label>
                    <input class="c-input" type="number" id="imap-port" name="imap_port" value="993" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="imap-username"><?= __('settings.imap.username') ?></label>
                    <input class="c-input" type="text" id="imap-username" name="imap_username" placeholder="user@example.com" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="imap-password"><?= __('settings.imap.password') ?></label>
                    <input class="c-input" type="password" id="imap-password" name="imap_password" placeholder="••••••••" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label">
                        <input type="checkbox" id="imap-ssl" name="imap_ssl" checked>
                        <?= __('settings.imap.ssl') ?>
                    </label>
                </div>
                
                <div class="c-modal__footer">
                    <button type="button" class="c-button c-button--secondary" id="imap-cancel-btn"><?= __('common.cancel') ?></button>
                    <button type="button" class="c-button c-button--success" id="imap-test-btn"><?= __('settings.imap.test_connection') ?></button>
                    <button type="submit" class="c-button c-button--primary"><?= __('common.save') ?></button>
                </div>
            </form>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Add/Edit Signature Modal -->
    <div class="c-modal c-modal--large" id="signature-modal">
        <div class="c-modal__dialog">
            <div class="c-modal__content">
                <div class="c-modal__header">
                    <h2 class="c-modal__title" id="signature-modal-title"><?= __('settings.signatures.add') ?></h2>
                    <button type="button" class="c-modal__close" id="signature-modal-close">&times;</button>
                    <div id="signature-modal-alert" class="c-alert" style="display: none; margin-top: 1rem;"></div>
                </div>
                <div class="c-modal__body">
            
            <form id="signature-form">
                <input type="hidden" id="signature-id" name="id">
                <input type="hidden" id="signature-type" name="type" value="personal">
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="signature-name"><?= __('settings.signatures.name') ?></label>
                    <input class="c-input" type="text" id="signature-name" name="name" placeholder="Work Signature" required>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label" for="signature-content"><?= __('settings.signatures.content') ?></label>
                    <textarea class="c-textarea" id="signature-content" name="content" rows="10" placeholder="Best regards,&#10;John Doe&#10;john.doe@example.com" required style="font-family: monospace;"></textarea>
                    <small class="c-input-group__help" style="color: #666;"><?= __('settings.signatures.html_hint') ?></small>
                </div>
                
                <div class="c-input-group">
                    <label class="c-input-group__label">
                        <input type="checkbox" id="signature-is-default" name="is_default">
                        <?= __('settings.signatures.set_as_default') ?>
                    </label>
                </div>
                
                <div class="c-modal__footer">
                    <button type="button" class="c-button c-button--secondary" id="signature-cancel-btn"><?= __('common.cancel') ?></button>
                    <button type="submit" class="c-button c-button--primary"><?= __('common.save') ?></button>
                </div>
            </form>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Add/Edit Text Template Modal -->
    <div class="c-modal c-modal--large" id="template-modal">
        <div class="c-modal__dialog">
            <div class="c-modal__content">
                <div class="c-modal__header">
                    <h2 class="c-modal__title" id="template-modal-title"><?= __('settings.templates.add') ?></h2>
                    <button type="button" class="c-modal__close" id="template-modal-close">&times;</button>
                </div>
                <div class="c-modal__body">
                    <div id="template-modal-alert" class="c-alert is-hidden"></div>
                    <form id="template-form">
                        <input type="hidden" id="template-id">
                        <div class="c-input-group">
                            <label class="c-input-group__label" for="template-title"><?= __('settings.templates.field_title') ?></label>
                            <input class="c-input" type="text" id="template-title" maxlength="120" required>
                        </div>
                        <div class="c-input-group">
                            <label class="c-input-group__label" for="template-body"><?= __('settings.templates.field_body') ?></label>
                            <textarea class="c-textarea" id="template-body" rows="10" required></textarea>
                            <small class="c-input-group__help"><?= __('settings.templates.placeholders') ?></small>
                        </div>
                        <div class="c-input-group">
                            <label class="c-input-group__label"><input type="radio" name="template-scope" value="team" checked> <?= __('settings.templates.scope_team') ?></label>
                            <label class="c-input-group__label"><input type="radio" name="template-scope" value="personal"> <?= __('settings.templates.scope_personal') ?></label>
                        </div>
                        <div class="c-modal__footer">
                            <button type="button" class="c-button c-button--secondary" id="template-cancel-btn"><?= __('common.cancel') ?></button>
                            <button type="submit" class="c-button c-button--primary"><?= __('common.save') ?></button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
    window.ciTemplateText = <?= json_encode([
        'add' => __('settings.templates.add'),
        'edit' => __('settings.templates.edit'),
        'team' => __('settings.templates.badge_team'),
        'personal' => __('settings.templates.badge_personal'),
        'confirmDelete' => __('settings.templates.confirm_delete'),
        'saved' => __('settings.templates.saved'),
        'deleted' => __('settings.templates.deleted'),
        'editButton' => __('common.edit'),
        'deleteButton' => __('common.delete'),
    ]) ?>;
    </script>

    <!-- JavaScript - Dropdown handled by user-dropdown partial -->
    <script src="/assets/js/user-settings.js<?= asset_version() ?>"></script>
    <script src="/assets/js/reply-templates.js<?= asset_version() ?>"></script>
</body>
</html>
