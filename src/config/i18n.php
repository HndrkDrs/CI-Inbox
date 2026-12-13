<?php
declare(strict_types=1);

/**
 * Internationalization (i18n) Helper
 * 
 * Loads translations from JSON language files.
 * Fallback chain: User language → System locale → English
 * 
 * Language files: src/config/lang/{code}.json
 * 
 * Usage in views:
 *   require_once __DIR__ . '/../config/i18n.php';
 *   echo __('settings.title');           // Returns translated string
 *   echo __('greeting', ['name' => 'Max']); // With placeholder: "Hallo {name}" → "Hallo Max"
 * 
 * Adding a new language:
 *   1. Copy lang/en.json to lang/{code}.json
 *   2. Translate all values (keys stay the same)
 *   3. Users select language in their profile settings
 */

// Prevent double-loading. (Not function_exists('__'): top-level functions in
// this file are declared at compile time, so that check was always true
// and the globals below were never initialised.)
if (defined('CI_I18N_LOADED')) {
    return;
}
define('CI_I18N_LOADED', true);

/**
 * Global translation store
 */
$GLOBALS['_i18n_strings'] = [];
$GLOBALS['_i18n_fallback'] = [];
$GLOBALS['_i18n_lang'] = 'en';
$GLOBALS['_i18n_initialized'] = false;

/**
 * Initialize the i18n system
 * 
 * @param string|null $forceLang Force a specific language (overrides session/config)
 */
function i18n_init(?string $forceLang = null): void
{
    if ($GLOBALS['_i18n_initialized'] && $forceLang === null) {
        return;
    }
    
    $langDir = __DIR__ . '/lang';
    
    // Determine language: forced → session → config → 'de'
    $lang = $forceLang 
        ?? ($_SESSION['user_lang'] ?? null)
        ?? 'de'; // Default matches users.language DB default
    
    // Normalize: 'de_DE' → 'de', 'en_US' → 'en'
    $lang = strtolower(substr($lang, 0, 2));
    
    $GLOBALS['_i18n_lang'] = $lang;
    
    // Load English fallback (always)
    $enFile = $langDir . '/en.json';
    if (file_exists($enFile)) {
        $content = file_get_contents($enFile);
        $GLOBALS['_i18n_fallback'] = json_decode($content, true) ?? [];
    }
    
    // Load target language (if not English)
    if ($lang !== 'en') {
        $langFile = $langDir . '/' . $lang . '.json';
        if (file_exists($langFile)) {
            $content = file_get_contents($langFile);
            $GLOBALS['_i18n_strings'] = json_decode($content, true) ?? [];
        }
    } else {
        $GLOBALS['_i18n_strings'] = $GLOBALS['_i18n_fallback'];
    }
    
    $GLOBALS['_i18n_initialized'] = true;
}

/**
 * Translate a string key
 * 
 * @param string $key    Translation key (e.g., 'settings.title')
 * @param array  $params Placeholder replacements: ['name' => 'Max'] replaces {name}
 * @return string Translated string, or key itself if no translation found
 */
function __(string $key, array $params = []): string
{
    // Auto-initialize if not done yet
    if (!$GLOBALS['_i18n_initialized']) {
        i18n_init();
    }
    
    // Look up: target language → English fallback → key as-is
    $text = $GLOBALS['_i18n_strings'][$key] 
         ?? $GLOBALS['_i18n_fallback'][$key] 
         ?? $key;
    
    // Replace placeholders: {name} → value
    if (!empty($params)) {
        foreach ($params as $placeholder => $value) {
            $text = str_replace('{' . $placeholder . '}', (string) $value, $text);
        }
    }
    
    return $text;
}

/**
 * Echo a translated string (convenience shorthand)
 * 
 * @param string $key    Translation key
 * @param array  $params Placeholder replacements
 */
function _e(string $key, array $params = []): void
{
    echo __($key, $params);
}

/**
 * Get current language code
 * 
 * @return string Two-letter language code (e.g., 'de', 'en')
 */
function i18n_lang(): string
{
    if (!$GLOBALS['_i18n_initialized']) {
        i18n_init();
    }
    return $GLOBALS['_i18n_lang'];
}

/**
 * Check if a translation key exists
 * 
 * @param string $key Translation key
 * @return bool
 */
function i18n_has(string $key): bool
{
    if (!$GLOBALS['_i18n_initialized']) {
        i18n_init();
    }
    return isset($GLOBALS['_i18n_strings'][$key]) 
        || isset($GLOBALS['_i18n_fallback'][$key]);
}
