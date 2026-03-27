/**
 * Global CSRF Protection
 * 
 * Intercepts all fetch() calls and automatically adds X-CSRF-Token header
 * to state-changing requests (POST, PUT, DELETE, PATCH).
 * 
 * Reads the CSRF token from <meta name="csrf-token"> tag.
 * Must be loaded BEFORE any other JavaScript that makes fetch() calls.
 * 
 * @since 2025-07-15
 */
(function() {
    'use strict';

    const originalFetch = window.fetch;

    window.fetch = function(url, options) {
        options = options || {};
        const method = (options.method || 'GET').toUpperCase();

        if (['POST', 'PUT', 'DELETE', 'PATCH'].includes(method)) {
            const meta = document.querySelector('meta[name="csrf-token"]');
            if (meta) {
                const token = meta.getAttribute('content');
                if (token) {
                    // Support both plain objects and Headers instances
                    if (options.headers instanceof Headers) {
                        if (!options.headers.has('X-CSRF-Token')) {
                            options.headers.set('X-CSRF-Token', token);
                        }
                    } else {
                        options.headers = options.headers || {};
                        if (!options.headers['X-CSRF-Token']) {
                            options.headers['X-CSRF-Token'] = token;
                        }
                    }
                }
            }
        }

        return originalFetch.call(this, url, options);
    };
})();
