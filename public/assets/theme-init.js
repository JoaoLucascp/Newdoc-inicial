(function () {
    'use strict';
    var root = document.documentElement;
    var valid = function (value) {
        if (typeof value !== 'string') return null;
        value = value.trim().toLowerCase();
        return value === 'dark' || value === 'light' ? value : null;
    };
    var readCookie = function () {
        var match = document.cookie.match(/(?:^|;\\s*)newdoc-theme=([^;]*)/);
        try { return match ? valid(decodeURIComponent(match[1])) : null; } catch (error) { return null; }
    };
    try {
        var candidates = [valid(localStorage.getItem('newdoc-theme'))];
        ['NewDOC-theme', 'newdoc_theme', 'newdocTheme', 'theme'].forEach(function (key) {
            candidates.push(valid(localStorage.getItem(key)));
        });
        candidates.push(readCookie(), valid(root.dataset.theme));
        root.dataset.theme = candidates.indexOf('dark') !== -1 ? 'dark' : (candidates.find(Boolean) || 'light');
    } catch (error) {
        var cookieFallback = readCookie();
        var htmlFallback = valid(root.dataset.theme);
        root.dataset.theme = cookieFallback === 'dark' || htmlFallback === 'dark'
            ? 'dark'
            : (cookieFallback || htmlFallback || 'light');
    }
})();
