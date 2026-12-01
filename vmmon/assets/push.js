/* Web Push registration for this browser/phone. Used on Settings -> Notifications -> Push.
   Needs: window.PUSHCFG = { key: <VAPID public key>, t: <csrf token> } and the elements #pushbox. */
(function () {
    var cfg = window.PUSHCFG;
    var box = document.getElementById('pushbox');
    if (!cfg || !box) return;
    var sv = (document.documentElement.lang || 'sv') === 'sv';
    var L = function (a, b) {
        return sv ? a : b;
    };
    var msg = box.querySelector('.pmsg');
    var btn = box.querySelector('.pon');
    var off = box.querySelector('.poff');
    function say(t, bad) {
        msg.textContent = t;
        msg.className = 'pmsg ' + (bad ? 'badt' : 'mut');
    }
    function u8(b64) {
        var p = '='.repeat((4 - (b64.length % 4)) % 4);
        var s = atob((b64 + p).replace(/-/g, '+').replace(/_/g, '/'));
        var a = new Uint8Array(s.length);
        for (var i = 0; i < s.length; i++) a[i] = s.charCodeAt(i);
        return a;
    }
    function post(data) {
        data.t = cfg.t;
        return fetch('api/push.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: Object.keys(data)
                .map(function (k) {
                    return encodeURIComponent(k) + '=' + encodeURIComponent(data[k]);
                })
                .join('&')
        }).then(function (r) {
            return r.json();
        });
    }
    var ios = /iPhone|iPad|iPod/.test(navigator.userAgent);
    var standalone = window.navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
        btn.disabled = true;
        say(
            ios && !standalone
                ? L('På iPhone/iPad (iOS 16.4 eller senare): öppna sidan i Safari, tryck på Dela och välj "Lägg till på hemskärmen", öppna sedan appen från hemskärmen och gå hit igen.', 'On iPhone/iPad (iOS 16.4 or later): open the page in Safari, tap Share and choose "Add to Home Screen", then open it from the home screen and come back here.')
                : L('Den här webbläsaren stödjer inte Web Push (eller sidan körs inte över HTTPS).', 'This browser does not support Web Push (or the page is not served over HTTPS).'),
            true
        );
        return;
    }
    function state() {
        return navigator.serviceWorker
            .register('sw.js')
            .then(function () {
                return navigator.serviceWorker.ready;
            })
            .then(function (reg) {
                return reg.pushManager.getSubscription();
            })
            .then(function (sub) {
                if (!sub) {
                    btn.hidden = false;
                    off.hidden = true;
                    say(Notification.permission === 'denied' ? L('Notiser är blockerade för den här sidan i webbläsaren – tillåt dem i webbläsarens inställningar.', 'Notifications are blocked for this site – allow them in the browser settings.') : L('Den här enheten får inte push-notiser än.', 'This device does not receive push notifications yet.'), Notification.permission === 'denied');
                    return;
                }
                return post({ a: 'has', endpoint: sub.endpoint }).then(function (r) {
                    if (r.has) {
                        btn.hidden = true;
                        off.hidden = false;
                        say(L('✔ Den här enheten tar emot push-notiser.', '✔ This device receives push notifications.'));
                    } else {
                        btn.hidden = false;
                        off.hidden = true;
                        say(L('Enheten är inte registrerad hos VM Monitor – aktivera igen.', 'The device is not registered with VM Monitor – enable again.'), true);
                    }
                });
            })
            .catch(function (e) {
                say(L('Kunde inte starta service worker: ', 'Could not start the service worker: ') + e.message, true);
            });
    }
    btn.addEventListener('click', function () {
        btn.disabled = true;
        Notification.requestPermission()
            .then(function (p) {
                if (p !== 'granted') throw new Error(L('Du tillät inte notiser.', 'Notifications were not allowed.'));
                return navigator.serviceWorker.register('sw.js');
            })
            .then(function () {
                return navigator.serviceWorker.ready;
            })
            .then(function (reg) {
                return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: u8(cfg.key) });
            })
            .then(function (sub) {
                var label = (box.querySelector('.plabel').value || '').trim() || navigator.platform + ' – ' + (navigator.userAgent.match(/(Firefox|Edg|Chrome|Safari)\/[\d.]+/) || [''])[0];
                return post({ a: 'sub', sub: JSON.stringify(sub), label: label });
            })
            .then(function (r) {
                if (!r.ok) throw new Error(r.error || 'error');
                location.reload();
            })
            .catch(function (e) {
                btn.disabled = false;
                say(e.message, true);
            });
    });
    off.addEventListener('click', function () {
        navigator.serviceWorker.ready
            .then(function (reg) {
                return reg.pushManager.getSubscription();
            })
            .then(function (sub) {
                if (!sub) return null;
                var ep = sub.endpoint;
                return sub.unsubscribe().then(function () {
                    return post({ a: 'unsub', endpoint: ep });
                });
            })
            .then(function () {
                location.reload();
            });
    });
    state();
})();
