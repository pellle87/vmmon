// Alarm bell in the main menu: ongoing alarms and proposed firewall blocks (api/bell.php).
(function () {
    var box = document.querySelector('.bh');
    if (!box) return;
    var btn = box.querySelector('.bb');
    var badge = box.querySelector('.bn');
    var panel = box.querySelector('.bp');
    var token = box.getAttribute('data-t') || '';
    var en = typeof LANG !== 'undefined' && LANG === 'en';
    var T = {
        none: en ? 'No ongoing alarms.' : 'Inga pågående larm.',
        title: en ? 'Ongoing alarms' : 'Pågående larm',
        propose: en ? 'Proposed block' : 'Föreslagen blockering',
        block: en ? 'Block' : 'Blockera',
        ignore: en ? 'Ignore' : 'Ignorera',
        on: en ? 'on' : 'på',
        since: en ? 'for' : 'sedan',
        alerts: en ? 'Alert rules' : 'Larmregler',
        blocks: en ? 'Blocks' : 'Blockeringar',
        install: en ? 'Go to Update' : 'Gå till Uppdatera',
        ttl0: en ? 'permanent' : 'permanent',
        err: en ? 'Could not block: ' : 'Kunde inte blockera: '
    };

    function dur(s) {
        if (s < 90) return s + ' s';
        if (s < 5400) return Math.round(s / 60) + ' min';
        if (s < 172800) return Math.round(s / 3600) + ' h';
        return Math.round(s / 86400) + (en ? ' d' : ' d');
    }

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }

    function post(action, id) {
        var fd = new FormData();
        fd.append('a', action);
        fd.append('id', id);
        fd.append('t', token);
        return fetch('api/bell.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    function render(d) {
        if (!d || typeof d.n !== 'number') return;
        badge.hidden = d.n === 0;
        badge.textContent = d.n > 99 ? '99+' : d.n;
        box.classList.toggle('crit', !!d.crit);
        box.classList.toggle('has', d.n > 0);
        panel.textContent = '';
        panel.appendChild(el('div', 'bt', T.title));
        if (!d.items.length) panel.appendChild(el('div', 'bnone', T.none));
        d.items.forEach(function (it) {
            var row = el('div', 'bi ' + (it.sev === 'critical' ? 'c' : 'w'));
            var head = el('div', 'bh1');
            head.appendChild(el('b', '', it.title));
            if (it.t !== 'update') head.appendChild(el('span', 'ba', T.since + ' ' + dur(it.age)));
            row.appendChild(head);
            if (it.t === 'block') {
                row.appendChild(el('div', 'bx', T.propose + (it.dev ? ' ' + T.on + ' ' + it.dev : '')));
                if (it.text) row.appendChild(el('div', 'bs', it.text));
                if (d.admin) {
                    var acts = el('div', 'bb2');
                    var yes = el('button', 'btn sm danger', T.block);
                    var no = el('button', 'btn sm', T.ignore);
                    [yes, no].forEach(function (b) { b.type = 'button'; });
                    yes.onclick = function () { act('approve', it.id, yes, no); };
                    no.onclick = function () { act('reject', it.id, yes, no); };
                    acts.appendChild(yes);
                    acts.appendChild(no);
                    row.appendChild(acts);
                }
            } else if (it.t === 'update') {
                row.appendChild(el('div', 'bs', it.text));
                var go = el('div', 'bb2');
                var link = el('a', 'btn sm', T.install);
                link.href = 'update.php';
                go.appendChild(link);
                row.appendChild(go);
            } else {
                if (it.dev) row.appendChild(el('div', 'bx', it.dev));
                if (it.text) row.appendChild(el('div', 'bs', it.text));
            }
            panel.appendChild(row);
        });
        var foot = el('div', 'bf');
        var a1 = el('a', '', T.alerts);
        a1.href = 'alerts.php';
        var a2 = el('a', '', T.blocks);
        a2.href = 'fwblocks.php';
        foot.appendChild(a1);
        foot.appendChild(a2);
        panel.appendChild(foot);
    }

    function act(action, id, yes, no) {
        yes.disabled = no.disabled = true;
        post(action, id).then(function (d) {
            render(d);
            if (d && d.error) panel.insertBefore(el('div', 'bnone', T.err + d.error), panel.children[1] || null);
        }).catch(function () { yes.disabled = no.disabled = false; });
    }

    function load() {
        fetch('api/bell.php', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(render)
            .catch(function () {});
    }

    btn.onclick = function () {
        panel.hidden = !panel.hidden;
        btn.setAttribute('aria-expanded', String(!panel.hidden));
        if (!panel.hidden) load();
    };
    document.addEventListener('click', function (e) {
        if (!panel.hidden && !e.target.closest('.bh')) panel.hidden = true;
    });
    load();
    setInterval(function () { if (!document.hidden) load(); }, 30000);
})();
