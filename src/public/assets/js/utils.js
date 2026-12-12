/**
 * Shared Utility Functions
 * 
 * Provides common helper functions used across multiple JS modules.
 * Must be loaded before any module that uses these utilities.
 * 
 * @since 2025-07-15
 */
(function() {
    'use strict';

    /**
     * Escape HTML to prevent XSS
     * @param {string} text - Text to escape
     * @returns {string} Escaped text
     */
    function escapeHtml(text) {
        // Escapes quotes too: results are used inside HTML attributes
        if (text === null || text === undefined) return '';
        return String(text).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    }

    // Expose globally for all modules
    window.escapeHtml = escapeHtml;
})();
