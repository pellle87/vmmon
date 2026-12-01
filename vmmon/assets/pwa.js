// Registers the service worker on every page (HTTPS only) so the browser treats VM Monitor as an installable app with the manifest icons.
(function () {
    if (!('serviceWorker' in navigator) || location.protocol !== 'https:') {
        return;
    }
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('sw.js').catch(function () {});
    });
})();
