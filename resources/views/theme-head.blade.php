<script>
(function () {
    'use strict';
    var key = 'aidrama.theme';
    var root = document.documentElement;
    var media = typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    function normalize(value) {
        return value === 'light' || value === 'dark' ? value : 'system';
    }
    function read() {
        try { return normalize(window.localStorage.getItem(key)); }
        catch (_) { return 'system'; }
    }
    var mode = read();
    function apply() {
        var resolved = mode === 'system' ? (media && !media.matches ? 'light' : 'dark') : mode;
        root.setAttribute('data-theme', resolved);
        root.setAttribute('data-theme-mode', mode);
        document.querySelectorAll('[data-theme-select]').forEach(function (select) {
            select.value = mode;
        });
    }
    function set(value) {
        mode = normalize(value);
        try { window.localStorage.setItem(key, mode); } catch (_) {}
        apply();
    }
    // Apply before CSS/first paint, including when a manual preference exists.
    apply();
    function systemChanged() { if (mode === 'system') apply(); }
    if (media) {
        if (typeof media.addEventListener === 'function') media.addEventListener('change', systemChanged);
        else if (typeof media.addListener === 'function') media.addListener(systemChanged);
    }
    window.addEventListener('storage', function (event) {
        if (event.key === key || event.key === null) {
            mode = read();
            apply();
        }
    });
    document.addEventListener('DOMContentLoaded', function () {
        apply();
        document.querySelectorAll('[data-theme-select]').forEach(function (select) {
            select.addEventListener('change', function () { set(select.value); });
        });
    });
})();
</script>
