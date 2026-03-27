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
        if (!text) return '';
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    // Expose globally for all modules
    window.escapeHtml = escapeHtml;
})();
