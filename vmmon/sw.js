// Service worker for Web Push notifications from VM Monitor (no caching, only push and clicks).
self.addEventListener('install', function () {
    self.skipWaiting();
});
self.addEventListener('activate', function (e) {
    e.waitUntil(self.clients.claim());
});
// A fetch handler is required for the browser to offer "Install app" / a home-screen app with the manifest icons; requests are passed on untouched
self.addEventListener('fetch', function () {});
self.addEventListener('push', function (e) {
    var d = {};
    try {
        d = e.data ? e.data.json() : {};
    } catch (x) {
        d = { title: 'VM Monitor', body: e.data ? e.data.text() : '' };
    }
    e.waitUntil(
        self.registration.showNotification(d.title || 'VM Monitor', {
            body: d.body || '',
            icon: 'assets/icon-192.png',
            badge: 'assets/icon-192.png',
            tag: d.tag || 'vmmon',
            renotify: true,
            requireInteraction: d.level === 'alarm',
            data: { url: d.url || './' }
        })
    );
});
self.addEventListener('notificationclick', function (e) {
    e.notification.close();
    var url = (e.notification.data && e.notification.data.url) || './';
    e.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            for (var i = 0; i < list.length; i++) {
                if ('focus' in list[i]) return list[i].focus();
            }
            return self.clients.openWindow(url);
        })
    );
});
