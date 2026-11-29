(function () {
    var D = window.NM || { nodes: [], links: [], pos: {} },
        svg = document.getElementById("nm");
    if (!svg) return;
    var NS = "http://www.w3.org/2000/svg",
        W = 150,
        ICO = window.NMO && window.NMO.nmico !== undefined ? !!window.NMO.nmico : true,
        H = ICO ? 88 : 46,
        saved = D.pos || {},
        ADM = !!window.NMADM,
        tip = document.getElementById("nmtip");
    var N = {},
        deg = {};
    D.nodes.forEach(function (n) {
        N[n.id] = n;
        n.x = null;
        n.y = null;
        deg[n.id] = 0;
    });
    D.links.forEach(function (l) {
        if (N[l.a] && N[l.b]) {
            deg[l.a]++;
            deg[l.b]++;
        }
    });
    var RANK = { firewall: 0, router: 0, switch: 1, nas: 3, san: 3, bmc: 3, ap: 2, host: 2, server: 3, unknown: 4 };
    var ISL = [];
    function LV() {
        return Math.max(110, H + 30);
    }
    function LI() {
        return Math.max(70, H + 22);
    }
    function layout() {
        var done = {},
            roots = D.nodes.filter(function (n) {
                return deg[n.id] > 0;
            });
        roots.sort(function (a, b) {
            var ra = RANK[a.k] === 0 ? 0 : 1,
                rb = RANK[b.k] === 0 ? 0 : 1;
            return ra - rb || deg[b.id] - deg[a.id];
        });
        var adj = {};
        D.links.forEach(function (l) {
            if (!N[l.a] || !N[l.b]) return;
            (adj[l.a] = adj[l.a] || []).push(l.b);
            (adj[l.b] = adj[l.b] || []).push(l.a);
        });
        var comp = [];
        roots.forEach(function (r) {
            if (done[r.id]) return;
            var q = [r.id],
                lv = {};
            lv[r.id] = 0;
            done[r.id] = 1;
            var all = [];
            while (q.length) {
                var c = q.shift();
                all.push(c);
                (adj[c] || []).forEach(function (o) {
                    if (!done[o]) {
                        done[o] = 1;
                        lv[o] = lv[c] + 1;
                        q.push(o);
                    }
                });
            }
            comp.push({ lv: lv, all: all });
        });
        comp.sort(function (a, b) {
            return b.all.length - a.all.length;
        });
        comp.forEach(function (c, i) {
            var by = {};
            c.all.forEach(function (id) {
                (by[c.lv[id]] = by[c.lv[id]] || []).push(id);
            });
            var ks = Object.keys(by)
                    .map(Number)
                    .sort(function (a, b) {
                        return a - b;
                    }),
                maxw = 0;
            ks.forEach(function (k) {
                maxw = Math.max(maxw, by[k].length);
            });
            c.w = (maxw - 1) * (W + 30) + W;
            c.h = (ks.length - 1) * LV() + H;
            c.loc = {};
            ks.forEach(function (k, j) {
                by[k].sort(function (a, b) {
                    return (RANK[N[a].k] || 5) - (RANK[N[b].k] || 5) || N[a].n.localeCompare(N[b].n);
                });
                var tw = (by[k].length - 1) * (W + 30) + W;
                by[k].forEach(function (id, m) {
                    c.loc[id] = [(c.w - tw) / 2 + m * (W + 30), j * LV()];
                });
            });
            c.label = (window.NMX.is || "Net") + " " + (i + 1) + " · " + N[c.all[0]].n + " · " + c.all.length;
        });
        var iso = D.nodes.filter(function (n) {
            return !deg[n.id];
        });
        iso.sort(function (a, b) {
            return a.n.localeCompare(b.n);
        });
        if (iso.length) {
            var per = Math.max(6, Math.ceil(Math.sqrt(iso.length * 2))),
                c = { all: [], loc: {}, label: (window.NMX.iu || "Unlinked") + " · " + iso.length };
            iso.forEach(function (n, i) {
                c.all.push(n.id);
                c.loc[n.id] = [(i % per) * (W + 20), Math.floor(i / per) * LI()];
            });
            c.w = (Math.min(per, iso.length) - 1) * (W + 20) + W;
            c.h = (Math.ceil(iso.length / per) - 1) * LI() + H;
            comp.push(c);
        }
        var x = 0,
            y = 0,
            rh = 0,
            LIM = 2600,
            GAP = 90;
        comp.forEach(function (c, i) {
            if (x > 0 && x + c.w > LIM) {
                x = 0;
                y += rh + GAP;
                rh = 0;
            }
            c.all.forEach(function (id) {
                N[id].x = x + c.loc[id][0];
                N[id].y = y + c.loc[id][1];
                N[id].isl = i;
            });
            x += c.w + GAP;
            rh = Math.max(rh, c.h);
            ISL.push({ ids: c.all, label: c.label });
        });
    }
    function applySaved() {
        D.nodes.forEach(function (n) {
            if (saved[n.id]) {
                n.x = saved[n.id][0];
                n.y = saved[n.id][1];
            }
        });
    }
    layout();
    applySaved();
    D.nodes.forEach(function (n) {
        n.iso = !deg[n.id];
    });
    function GR() {
        var c = document.getElementById("nmgrid");
        return !c || c.checked;
    }
    function snap(v) {
        return GR() ? Math.round(v / 10) * 10 : v;
    }
    function el(t, a, p) {
        var e = document.createElementNS(NS, t);
        for (var k in a) e.setAttribute(k, a[k]);
        if (p) p.appendChild(e);
        return e;
    }
    var IP = {
        firewall: "M3 4h18v16H3z M3 9.5h18 M3 15h18 M9 4v5.5 M15 9.5V15 M9 15v5",
        switch: "M3.5 8h17a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-17a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2z M6 12h.01 M10 12h.01 M14 12h.01 M18 12h.01",
        router: "M12 8.5a3.5 3.5 0 1 0 0 7a3.5 3.5 0 0 0 0-7z M12 8.5V3 M9.5 5.5L12 3l2.5 2.5 M12 15.5V21 M9.5 18.5L12 21l2.5-2.5 M8.5 12H3 M5.5 9.5L3 12l2.5 2.5 M15.5 12H21 M18.5 9.5L21 12l-2.5 2.5",
        ap: "M4.5 9.5a10 10 0 0 1 15 0 M7.5 12.5a6 6 0 0 1 9 0 M12 16h.01 M6 20h12",
        cloudkey: "M7 18a4 4 0 0 1-.6-7.9A5.5 5.5 0 0 1 17 8.6 4.7 4.7 0 0 1 17 18z",
        nas: "M4 6c0 1.7 3.6 3 8 3s8-1.3 8-3-3.6-3-8-3-8 1.3-8 3z M4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6 M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6",
        bmc: "M7 7h10v10H7z M9 3v4 M15 3v4 M9 17v4 M15 17v4 M3 9h4 M3 15h4 M17 9h4 M17 15h4 M10.5 12h3",
        host: "M4 3.5h16v7H4z M4 13.5h16v7H4z M7.5 7h.01 M7.5 17h.01 M11 7h6 M11 17h6",
        server: "M5 3h14v18H5z M8 7h8 M8 11h8 M12 17h.01",
        vm: "M12 3l8 4.5v9L12 21l-8-4.5v-9z M4 7.5l8 4.5 8-4.5 M12 12v9",
        unknown: "M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18z M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.8.4-1 .9-1 1.7 M12 17h.01",
    };
    IP.san = IP.nas;
    function icon(g, n, cx, cy) {
        var S = 30;
        if (n.ic) {
            var fo = el("foreignObject", { x: cx - S / 2, y: cy - S / 2, width: S, height: S, class: "nmcf" }, g),
                d = document.createElementNS("http://www.w3.org/1999/xhtml", "div");
            d.className = "nmci";
            d.style.webkitMaskImage = d.style.maskImage = "url(" + n.ic + ")";
            fo.appendChild(d);
            return;
        }
        var k = n.vm && n.k === "server" ? "vm" : n.k,
            p = IP[k] || IP.server,
            ig = el("g", { class: "nmic", transform: "translate(" + (cx - S / 2) + "," + (cy - S / 2) + ") scale(" + S / 24 + ")" }, g);
        el("path", { d: p }, ig);
    }
    var dic = null;
    function pick(n, e) {
        if (!dic) {
            dic = document.createElement("span");
            dic.className = "dic";
            dic.setAttribute("data-t", "server");
            dic.setAttribute("data-tok", window.NMT);
            dic.style.cssText = "position:fixed;width:1px;height:1px;opacity:0;pointer-events:none";
            var pen = document.createElement("span");
            pen.className = "pen";
            pen.style.cssText = "position:fixed;width:1px;height:1px;display:block";
            dic.appendChild(pen);
            document.body.appendChild(dic);
        }
        var pen = dic.firstChild;
        dic.setAttribute("data-id", n.id);
        pen.style.left = e.clientX + "px";
        pen.style.top = e.clientY + "px";
        pen.click();
    }
    var vb = { x: -40, y: -40, w: 1200, h: 700 },
        gL,
        gN,
        gI,
        els = {},
        gr1,
        gr2,
        pt1,
        pt2,
        pp1,
        pp2;
    function build() {
        while (svg.firstChild) svg.removeChild(svg.firstChild);
        var df = el("defs", {}, svg);
        pt1 = el("pattern", { id: "nmp1", patternUnits: "userSpaceOnUse" }, df);
        pp1 = el("path", { class: "nmg1", fill: "none" }, pt1);
        pt2 = el("pattern", { id: "nmp2", patternUnits: "userSpaceOnUse" }, df);
        pp2 = el("path", { class: "nmg2", fill: "none" }, pt2);
        gr1 = el("rect", { fill: "url(#nmp1)", "pointer-events": "none" }, svg);
        gr2 = el("rect", { fill: "url(#nmp2)", "pointer-events": "none" }, svg);
        gI = el("g", {}, svg);
        gL = el("g", {}, svg);
        gN = el("g", {}, svg);
        els = {};
        ISL.forEach(function (I) {
            var g = el("g", { class: "nmi" }, gI);
            I._r = el("rect", { rx: 16 }, g);
            I._t = el("text", { class: "nmit" }, g);
            I._t.textContent = I.label;
            I._g = g;
            var d = null;
            I._t.addEventListener("pointerdown", function (e) {
                if (e.button || !ADM) return;
                e.stopPropagation();
                d = {
                    x: e.clientX,
                    y: e.clientY,
                    o: I.ids.map(function (id) {
                        return [N[id].x, N[id].y];
                    }),
                };
                I._t.setPointerCapture(e.pointerId);
            });
            I._t.addEventListener("pointermove", function (e) {
                if (!d) return;
                var k = vb.w / svg.getBoundingClientRect().width,
                    dx = snap((e.clientX - d.x) * k),
                    dy = snap((e.clientY - d.y) * k);
                I.ids.forEach(function (id, i) {
                    N[id].x = d.o[i][0] + dx;
                    N[id].y = d.o[i][1] + dy;
                });
                pos();
            });
            I._t.addEventListener("pointerup", function () {
                if (!d) return;
                d = null;
                var o = {};
                I.ids.forEach(function (id) {
                    o[id] = [N[id].x, N[id].y];
                });
                post(o);
            });
        });
        D.links.forEach(function (l, i) {
            if (!N[l.a] || !N[l.b]) return;
            var g = el("g", { class: "nml" + (l.m ? " man" : "") + (l.p === "VM" ? " virt" : "") }, gL);
            l._g = g;
            l._l = el("line", {}, g);
            l._h = el("line", { class: "hit" }, g);
            l._a = el("text", { class: "pt" }, g);
            l._b = el("text", { class: "pt" }, g);
            l._h.addEventListener("mousemove", function (e) {
                var s =
                    (l.m ? window.NMX.m + (l.l ? ": " + l.l : "") : l.p || "") +
                    " · " +
                    N[l.a].n +
                    (l.ap ? " [" + l.ap + "]" : "") +
                    " ⇄ " +
                    N[l.b].n +
                    (l.bp ? " [" + l.bp + "]" : "");
                tip.textContent = s;
                tip.hidden = false;
                tip.style.left = e.clientX - svg.getBoundingClientRect().left + 12 + "px";
                tip.style.top = e.clientY - svg.getBoundingClientRect().top + 12 + "px";
            });
            l._h.addEventListener("mouseleave", function () {
                tip.hidden = true;
            });
        });
        D.nodes.forEach(function (n) {
            var g = el("g", { class: "nmn k-" + n.k + " s-" + n.st + (ICO ? " ico" : "") }, gN);
            g.setAttribute("data-id", n.id);
            var r = el("rect", { width: W, height: H, rx: 9, class: ICO ? "nmbg" : "" }, g);
            if (ICO) {
                el("circle", { cx: W / 2, cy: 27, r: 27, class: "nmring" }, g);
                icon(g, n, W / 2, 27);
            }
            var t = el("text", { x: W / 2, y: ICO ? 70 : 19, "text-anchor": "middle", class: "nm1" }, g);
            t.textContent = n.n.length > 20 ? n.n.slice(0, 19) + "…" : n.n;
            var s = el("text", { x: W / 2, y: ICO ? 85 : 35, "text-anchor": "middle", class: "nm2" }, g);
            s.textContent = ICO ? n.ip || "" : n.ip || n.k;
            els[n.id] = g;
            n._g = g;
            g.addEventListener("contextmenu", function (e) {
                if (!ADM || !ICO || !/^\d+$/.test(n.id)) return;
                e.preventDefault();
                pick(n, e);
            });
            var moved = false,
                sx,
                sy,
                ox,
                oy;
            g.addEventListener("pointerdown", function (e) {
                if (e.button) return;
                e.stopPropagation();
                sx = e.clientX;
                sy = e.clientY;
                ox = n.x;
                oy = n.y;
                moved = false;
                g.setPointerCapture(e.pointerId);
                g._drag = true;
            });
            g.addEventListener("pointermove", function (e) {
                if (!g._drag) return;
                var k = vb.w / svg.getBoundingClientRect().width,
                    dx = (e.clientX - sx) * k,
                    dy = (e.clientY - sy) * k;
                if (!moved && Math.abs(dx) + Math.abs(dy) < 4 * k) return;
                if (!ADM && !moved) {
                    moved = true;
                }
                moved = true;
                if (ADM) {
                    n.x = snap(ox + dx);
                    n.y = snap(oy + dy);
                    pos();
                }
            });
            g.addEventListener("pointerup", function (e) {
                if (e.button) return;
                g._drag = false;
                if (!moved) {
                    if (n.u) location.href = n.u;
                } else if (ADM) {
                    var o = {};
                    o[n.id] = [n.x, n.y];
                    post(o);
                }
            });
            g.addEventListener("mouseenter", function () {
                hl(n.id, 1);
            });
            g.addEventListener("mouseleave", function () {
                hl(n.id, 0);
            });
        });
        pos();
        view();
    }
    function hl(id, on) {
        D.links.forEach(function (l) {
            if (!l._g) return;
            var m = l.a === id || l.b === id;
            l._g.classList.toggle("hl", on && m);
        });
    }
    function pos() {
        var showU = document.getElementById("nmunk").checked,
            showI = document.getElementById("nmiso").checked,
            ports = document.getElementById("nmports").checked,
            q = (document.getElementById("nmq").value || "").toLowerCase();
        D.nodes.forEach(function (n) {
            var vis = !((n.k === "unknown" && !showU) || (n.iso && !showI && n.k !== "unknown"));
            n._v = vis;
            n._g.style.display = vis ? "" : "none";
            n._g.setAttribute("transform", "translate(" + n.x + "," + n.y + ")");
            n._g.classList.toggle("dim", !!q && n.n.toLowerCase().indexOf(q) < 0 && (n.ip || "").indexOf(q) < 0);
            n._g.classList.toggle("hit", !!q && (n.n.toLowerCase().indexOf(q) >= 0 || (n.ip || "").indexOf(q) >= 0));
        });
        ISL.forEach(function (I) {
            var x0 = 1e9,
                y0 = 1e9,
                x1 = -1e9,
                y1 = -1e9,
                any = 0;
            I.ids.forEach(function (id) {
                var n = N[id];
                if (!n._v) return;
                any = 1;
                x0 = Math.min(x0, n.x);
                y0 = Math.min(y0, n.y);
                x1 = Math.max(x1, n.x + W);
                y1 = Math.max(y1, n.y + H);
            });
            I._g.style.display = any ? "" : "none";
            if (!any) return;
            I._r.setAttribute("x", x0 - 26);
            I._r.setAttribute("y", y0 - 40);
            I._r.setAttribute("width", x1 - x0 + 52);
            I._r.setAttribute("height", y1 - y0 + 66);
            I._t.setAttribute("x", x0 - 12);
            I._t.setAttribute("y", y0 - 17);
        });
        D.links.forEach(function (l) {
            if (!l._g) return;
            var a = N[l.a],
                b = N[l.b];
            var vis = a._v && b._v;
            l._g.style.display = vis ? "" : "none";
            if (!vis) return;
            var x1 = a.x + W / 2,
                y1 = a.y + (ICO ? 27 : H / 2),
                x2 = b.x + W / 2,
                y2 = b.y + (ICO ? 27 : H / 2);
            [l._l, l._h].forEach(function (e) {
                e.setAttribute("x1", x1);
                e.setAttribute("y1", y1);
                e.setAttribute("x2", x2);
                e.setAttribute("y2", y2);
            });
            l._g.classList.toggle("bad", a.st === "bad" || b.st === "bad");
            function clip(ax, ay, bx, by, t) {
                var dx = bx - ax,
                    dy = by - ay,
                    s = Math.min(Math.abs((ICO ? 30 : W / 2) / (dx || 1e-9)), Math.abs((ICO ? 30 : H / 2) / (dy || 1e-9)));
                return [ax + dx * s, ay + dy * s, dx, dy];
            }
            var p1 = clip(x1, y1, x2, y2),
                p2 = clip(x2, y2, x1, y1);
            var f = 0.2,
                ax = p1[0] + (p2[0] - p1[0]) * f,
                ay = p1[1] + (p2[1] - p1[1]) * f,
                bx = p2[0] + (p1[0] - p2[0]) * f,
                by = p2[1] + (p1[1] - p2[1]) * f;
            l._a.setAttribute("x", ax);
            l._a.setAttribute("y", ay);
            l._a.setAttribute("text-anchor", "middle");
            l._a.textContent = ports ? l.ap : "";
            l._b.setAttribute("x", bx);
            l._b.setAttribute("y", by);
            l._b.setAttribute("text-anchor", "middle");
            l._b.textContent = ports ? l.bp : "";
        });
    }
    var vTm = null,
        ready = false;
    function view() {
        svg.setAttribute("viewBox", vb.x + " " + vb.y + " " + vb.w + " " + vb.h);
        grid();
        if (!ready) return;
        clearTimeout(vTm);
        vTm = setTimeout(function () {
            var b = new URLSearchParams();
            b.set("t", window.NMT);
            b.set("a", "view");
            b.set("v", JSON.stringify([vb.x, vb.y, vb.w, vb.h]));
            fetch("netmap.php", { method: "POST", body: b, credentials: "same-origin" });
        }, 700);
    }
    function grid() {
        if (!gr1) return;
        var on = GR();
        gr1.style.display = gr2.style.display = on ? "" : "none";
        if (!on) return;
        var R = svg.getBoundingClientRect(),
            sc = Math.min(R.width / vb.w, R.height / vb.h) || 1,
            vw = R.width / sc,
            vh = R.height / sc,
            vx = vb.x + vb.w / 2 - vw / 2,
            vy = vb.y + vb.h / 2 - vh / 2,
            st = 10;
        while (st * sc < 8) st *= 2;
        var mj = st * 5,
            sw = 1 / sc;
        pt1.setAttribute("width", st);
        pt1.setAttribute("height", st);
        pp1.setAttribute("d", "M" + st + " 0H0V" + st);
        pp1.setAttribute("stroke-width", sw);
        pt2.setAttribute("width", mj);
        pt2.setAttribute("height", mj);
        pp2.setAttribute("d", "M" + mj + " 0H0V" + mj);
        pp2.setAttribute("stroke-width", sw);
        [gr1, gr2].forEach(function (r) {
            r.setAttribute("x", vx - st);
            r.setAttribute("y", vy - st);
            r.setAttribute("width", vw + 2 * st);
            r.setAttribute("height", vh + 2 * st);
        });
    }
    function fit() {
        var xs = [],
            ys = [];
        D.nodes.forEach(function (n) {
            if (n._v) {
                xs.push(n.x, n.x + W);
                ys.push(n.y, n.y + H);
            }
        });
        if (!xs.length) return;
        var x0 = Math.min.apply(0, xs),
            x1 = Math.max.apply(0, xs),
            y0 = Math.min.apply(0, ys),
            y1 = Math.max.apply(0, ys),
            r = svg.getBoundingClientRect(),
            ar = r.width / Math.max(1, r.height),
            w = x1 - x0 + 80,
            h = y1 - y0 + 80;
        if (w / h < ar) w = h * ar;
        else h = w / ar;
        vb = { x: (x0 + x1) / 2 - w / 2, y: (y0 + y1) / 2 - h / 2, w: w, h: h };
        view();
    }
    function post(o) {
        if (!ADM) return;
        for (var k in o) saved[k] = o[k];
        var b = new URLSearchParams();
        b.set("t", window.NMT);
        b.set("a", "pos");
        b.set("pos", JSON.stringify(o));
        fetch("netmap.php", { method: "POST", body: b, credentials: "same-origin" });
    }
    svg.addEventListener(
        "wheel",
        function (e) {
            e.preventDefault();
            var r = svg.getBoundingClientRect(),
                f = e.deltaY < 0 ? 0.88 : 1.14,
                mx = vb.x + ((e.clientX - r.left) / r.width) * vb.w,
                my = vb.y + ((e.clientY - r.top) / r.height) * vb.h;
            vb.x = mx - (mx - vb.x) * f;
            vb.y = my - (my - vb.y) * f;
            vb.w *= f;
            vb.h *= f;
            view();
        },
        { passive: false },
    );
    var pan = null;
    svg.addEventListener("pointerdown", function (e) {
        if (e.target !== svg && e.target.closest && e.target.closest(".nmn")) return;
        pan = { x: e.clientX, y: e.clientY, vx: vb.x, vy: vb.y };
        svg.setPointerCapture(e.pointerId);
        svg.classList.add("pan");
    });
    svg.addEventListener("pointermove", function (e) {
        if (!pan) return;
        var k = vb.w / svg.getBoundingClientRect().width;
        vb.x = pan.vx - (e.clientX - pan.x) * k;
        vb.y = pan.vy - (e.clientY - pan.y) * k;
        view();
    });
    svg.addEventListener("pointerup", function () {
        pan = null;
        svg.classList.remove("pan");
    });
    ["nmports", "nmunk", "nmiso", "nmq"].forEach(function (id) {
        document.getElementById(id).addEventListener(id === "nmq" ? "input" : "change", pos);
    });
    var gc = document.getElementById("nmgrid"),
        O = window.NMO || {},
        OI = ["nmico", "nmports", "nmgrid", "nmunk", "nmiso"];
    OI.forEach(function (id) {
        var c = document.getElementById(id);
        if (c && O[id] !== undefined) c.checked = !!O[id];
        if (c)
            c.addEventListener("change", function () {
                var o = {};
                OI.forEach(function (k) {
                    var e = document.getElementById(k);
                    if (e) o[k] = e.checked ? 1 : 0;
                });
                var b = new URLSearchParams();
                b.set("t", window.NMT);
                b.set("a", "opt");
                b.set("o", JSON.stringify(o));
                fetch("netmap.php", { method: "POST", body: b, credentials: "same-origin" });
                if (id === "nmgrid") grid();
            });
    });
    var ci = document.getElementById("nmico");
    if (ci) {
        ICO = ci.checked;
        H = ICO ? 88 : 46;
        ISL = [];
        layout();
        applySaved();
        D.nodes.forEach(function (n) {
            n.iso = !deg[n.id];
        });
        ci.addEventListener("change", function () {
            ICO = ci.checked;
            H = ICO ? 88 : 46;
            ISL = [];
            layout();
            applySaved();
            build();
        });
    }
    window.addEventListener("resize", grid);
    document.getElementById("nmfit").addEventListener("click", fit);
    build();
    var V0 = window.NMV;
    if (V0 && V0.length === 4 && V0[2] > 0 && V0[3] > 0) {
        vb = { x: V0[0], y: V0[1], w: V0[2], h: V0[3] };
        view();
    } else fit();
    ready = true;
})();
