const e = (s) =>
    $("<i>")
        .text(s ?? "")
        .html();
const TH = window.TH || { cpu: { n: 75, w: 85 }, mem: { n: 75, w: 85 }, disk: { n: 75, w: 85 } };
if (!TH.ms) TH.ms = { n: 200, w: 500 };
const msVal = (c) => {
    if (!c || c.last_status !== "up" || c.enabled === 0 || c.hidden) return null;
    const m = /^(?:HTTP \d+, )?(\d+(?:\.\d+)?)\s*ms/.exec(c.last_detail || "");
    return m ? parseFloat(m[1]) : null;
};
const msOf = (c) => (c && c.mon_ms === 1 ? msVal(c) : null); // only checks where response time is selected affect color and status
const stOf = (c) => (c.last_status === "down" && c.mon_up === 0 ? "" : c.last_status || "");
const certDays = (c) => {
    if (!c || c.src !== "url" || c.enabled === 0 || c.hidden) return null;
    const m = /(?:giltigt|valid for)\s+(-?\d+)/i.exec(c.last_detail || "");
    return m ? parseInt(m[1], 10) : null;
};
const msCls = (v) => (v > TH.ms.w ? "bad" : v > TH.ms.n ? "warn" : "ok");
const sz = (b) => (b >= 1099511627776 ? (b / 1099511627776).toFixed(2) + " TB" : (b / 1073741824).toFixed(1) + " GB");
const cls = (p, k) => {
    const t = TH[k];
    if (!t) return p >= 90 ? "bad" : p >= 75 ? "warn" : "ok";
    const r = Math.round(p);
    return r > t.w ? "bad" : r > t.n ? "warn" : "ok";
};
const blk = (sub, p, name = "", at = "", k = "") => {
    p = Math.min(100, Math.max(0, p));
    return `<div class="blk${at ? " hv" : ""}" ${at}>${name ? `<div class="nr"><span class="nm">${e(name)}</span><span class="sub">${sub}</span></div>` : sub ? `<div class="sub">${sub}</div>` : ""}<div class="brow"><div class="bar"><i class="${cls(p, k)}" style="width:${p}%"></i></div><b>${p.toFixed(0)}%</b></div></div>`;
};
const used = (d) => (d.t > 0 ? 100 - (d.f / d.t) * 100 : 0);
function state(s) {
    if (s.enabled === 0) return "dis";
    const dn = (c) => c.last_status === "down" && c.mon_up !== 0 && !c.hidden && c.enabled !== 0 && !c.dk;
    const msl = () => {
        let x = 0;
        s.checks.forEach((c) => {
            const v = msOf(c);
            if (v !== null) x = Math.max(x, v > TH.ms.w ? 2 : v > TH.ms.n ? 1 : 0);
        });
        return x;
    };
    if (s.svc) {
        if (s.checks.some(dn)) return "bad";
        const q = msl();
        return q === 2 ? "bad" : q === 1 ? "warn" : "ok";
    }
    if (s.offline || s.checks.some(dn)) return "bad";
    const lv = (k, p) => {
        const t = TH[k],
            r = Math.round(p);
        return r > t.w ? 2 : r > t.n ? 1 : 0;
    };
    let m = msl();
    if (s.cpu !== null) m = Math.max(m, lv("cpu", s.cpu));
    if (s.mem !== null) m = Math.max(m, lv("mem", s.mem));
    s.disks.forEach((d) => {
        m = Math.max(m, lv("disk", used(d)));
    });
    if (s.nw) m = Math.max(m, s.nw.sev);
    if (s.smart) m = Math.max(m, s.smart.fail ? 2 : s.smart.warn ? 1 : 0);
    if (s.health) m = Math.max(m, s.health.fail ? 2 : s.health.warn ? 1 : 0);
    return m === 2 ? "bad" : m === 1 ? "warn" : "ok";
}
const label = {
    igd: T("Pausad", "Paused"),
    ok: T("Frisk", "Healthy"),
    warn: T("Varning", "Warning"),
    bad: T("Kritisk", "Critical"),
    off: "Offline",
    dis: T("Inaktiv", "Disabled"),
};
let dragging = false,
    drag = null;
const IC = (() => {
    const w = (b) =>
        `<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${b}</svg>`;
    return {
        move: w('<path d="M12 3v18M3 12h18M12 3l-3 3M12 3l3 3M12 21l-3-3M12 21l3-3M3 12l3-3M3 12l3 3M21 12l-3-3M21 12l-3 3"/>'),
        warn: w('<path d="M12 3 2.5 20h19L12 3z"/><path d="M12 10v4M12 17v.01"/>'),
        big: w(
            '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="8" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/><rect x="13" y="13" width="8" height="8" rx="1.5"/>',
        ),
        small: w(
            '<rect x="3" y="3" width="4.5" height="4.5" rx="1"/><rect x="9.75" y="3" width="4.5" height="4.5" rx="1"/><rect x="16.5" y="3" width="4.5" height="4.5" rx="1"/><rect x="3" y="9.75" width="4.5" height="4.5" rx="1"/><rect x="9.75" y="9.75" width="4.5" height="4.5" rx="1"/><rect x="16.5" y="9.75" width="4.5" height="4.5" rx="1"/><rect x="3" y="16.5" width="4.5" height="4.5" rx="1"/><rect x="9.75" y="16.5" width="4.5" height="4.5" rx="1"/><rect x="16.5" y="16.5" width="4.5" height="4.5" rx="1"/>',
        ),
    };
})();
let LAY = Math.max(1, Math.min(3, parseInt(window.PREF && PREF.lay) || 1)),
    LAYSW = false,
    EDIT = false,
    EDIT_ORDER = [],
    APIORDER = [],
    PENDDEL = [];
const LS = (k) => {
    try {
        return localStorage.getItem("vm_" + k);
    } catch (x) {
        return null;
    }
};
const dbp = !!(window.PREF && PREF.db);
let SORT = (dbp ? PREF.sort : LS("sort")) === "crit" ? "crit" : "layout",
    VIEW = (dbp ? PREF.view : LS("view")) === "compact" ? "compact" : "normal";
const savePref = (k, v) => {
    try {
        localStorage.setItem("vm_" + k, v);
    } catch (x) {}
    $.post("api/pref.php", { t: $("#grid").data("t"), k: k, v: v }).fail((r) =>
        console.warn("VM Monitor: kunde inte spara " + k + " i databasen (kör sql/migrate_v22.sql?)", r.responseText),
    );
};
const RANK = { bad: 0, warn: 1, ok: 2, igd: 3, dis: 4 };
let prev = null,
    AC = null;
const sndUp = () => {
    const el = $("#snd");
    if (!window.SOUND) {
        el.text("");
        return;
    }
    el.html(AC && AC.state === "running" ? "🔔 " + T("Ljud på", "Sound on") : "🔇 " + T("Klicka på sidan", "Click page"));
};
const unlock = () => {
    try {
        AC = AC || new (window.AudioContext || window.webkitAudioContext)();
        if (AC.state === "suspended") AC.resume().then(sndUp);
    } catch (x) {}
    sndUp();
};
$(document).on("click keydown mousedown pointerdown touchstart touchend", unlock);
unlock();
const beep = () => {
    if (!window.SOUND || !AC || AC.state !== "running") {
        sndUp();
        return;
    }
    if (window.VMSND) {
        VMSND.play(AC, window.SNDTYPE || "classic");
        return;
    }
    const t = AC.currentTime;
    [
        [880, 0],
        [660, 0.3],
        [880, 0.6],
    ].forEach(([f, d]) => {
        const o = AC.createOscillator(),
            g = AC.createGain();
        o.type = "sine";
        o.frequency.value = f;
        g.gain.setValueAtTime(0.0001, t + d);
        g.gain.exponentialRampToValueAtTime(0.25, t + d + 0.03);
        g.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.26);
        o.connect(g);
        g.connect(AC.destination);
        o.start(t + d);
        o.stop(t + d + 0.27);
    });
};
const ADMIN = !!window.ADMIN;
// Lists what makes a unit warn or fail, in the same order and with the same limits as state().
const why = (s) => {
    const r = [];
    const add = (sev, text) => {
        r.push({ sev: sev, text: text });
    };
    const lvl2 = (k, p) => {
        const t = TH[k],
            n = Math.round(p);
        return n > t.w ? 2 : n > t.n ? 1 : 0;
    };
    (s.checks || []).forEach((c) => {
        if (c.last_status === "down" && c.mon_up !== 0 && !c.hidden && c.enabled !== 0 && !c.dk) {
            add(2, `${c.label}: ${T("nere", "down")}`);
        }
        const v = msOf(c);
        if (v !== null) {
            const q = v > TH.ms.w ? 2 : v > TH.ms.n ? 1 : 0;
            if (q) add(q, `${c.label}: ${T("svarstid", "response time")} ${Math.round(v)} ms`);
        }
    });
    if (s.offline) add(2, T("Enheten är offline", "Device is offline"));
    if (!s.svc) {
        [
            ["cpu", s.cpu, T("CPU-användning", "CPU usage")],
            ["mem", s.mem, T("Minnesanvändning", "Memory usage")],
        ].forEach((x) => {
            if (x[1] !== null && x[1] !== undefined) {
                const q = lvl2(x[0], x[1]);
                if (q) add(q, `${x[2]} ${Math.round(x[1])} %`);
            }
        });
        (s.disks || []).forEach((d) => {
            const u = used(d),
                q = lvl2("disk", u);
            if (q) add(q, `${T("Disk", "Disk")} ${d.n} ${Math.round(u)} %`);
        });
        if (s.nw && s.nw.sev) {
            const n = s.nw;
            if (n.fan && n.fan[0] < n.fan[1]) add(2, `${T("Fläktar", "Fans")} ${n.fan[0]}/${n.fan[1]} OK`);
            if (n.psu && n.psu[0] < n.psu[1]) add(2, `${T("Nätdelar", "Power supplies")} ${n.psu[0]}/${n.psu[1]} OK`);
            if (n.temp !== null && n.temp !== undefined && n.temp >= 65) add(n.temp >= 75 ? 2 : 1, `${T("Temperatur", "Temperature")} ${Math.round(n.temp)}°`);
        }
        if (s.smart) {
            (s.smart.bad || []).forEach((d) => {
                const det = [];
                if (d.r > 0) det.push(`${d.r} ${T("omallokerade sektorer", "reallocated sectors")}`);
                if (d.p > 0) det.push(`${d.p} ${T("väntande sektorer", "pending sectors")}`);
                if (!det.length) det.push(d.s === "fail" ? T("SMART-fel", "SMART failing") : T("SMART-varning", "SMART warning"));
                add(d.s === "fail" ? 2 : 1, `${T("Disk", "Disk")} ${d.n} ${det.join(", ")}`);
            });
        }
        if (s.health) {
            (s.health.rows || []).forEach((x) => {
                if (x.s === "fail" || x.s === "warn") add(x.s === "fail" ? 2 : 1, `${x.n}: ${x.t}`);
            });
        }
    }
    return r;
};
const ign = (s) => {
    if (s.real === "dis" || (s.real === "ok" && !s.maint)) return "";
    const tt = s.maint
        ? T("Larm pausade – klicka för att återuppta", "Alerts paused – click to resume")
        : T("Pausa larm för den här enheten", "Pause alerts for this unit");
    if (!ADMIN) return s.maint ? `<span class="ign on dis" title="${tt}">${T("Pausad", "Paused")}</span>` : "";
    return `<button type="button" class="ign${s.maint ? " on" : ""}" data-id="${s.sid || s.id}" data-p="${s.maint ? 1 : 0}" data-ptip="${e(tt)}">${s.maint ? T("Pausad", "Paused") : T("Pausa", "Pause")}</button>`;
};
const HT = { proxmox: "Proxmox VE", vmware: "VMware ESXi", hyperv: "Hyper-V" };
const hvOs = (h) => {
    const n = HT[h.type] || h.type || "",
        v = String(h.ver || "");
    return v.toLowerCase().indexOf(n.toLowerCase().split(" ")[0]) === 0 ? v : (n + " " + v).trim();
};
const infoH = (s) =>
    `<small><span class="lb">IP</span>${e(s.host)}</small><small class="os" title="${e(hvOs(s.hvh))}"><span class="lb">OS</span>${e(hvOs(s.hvh))}</small>`;
const lvl = (k, p) => {
    const t = TH[k],
        r = Math.round(p);
    return r > t.w ? 2 : r > t.n ? 1 : 0;
};
const vmList = (s) => {
    const ro = (x) => x.s === "running" || x.s === "poweredon",
        all = s.hvh.vms,
        run = all.filter(ro).length,
        off = all.length - run,
        sev = (x) =>
            ro(x) ? Math.max(x.c != null ? lvl("cpu", x.c) : 0, x.m != null ? lvl("mem", x.m) : 0, x.d != null ? lvl("disk", x.d) : 0) : -1,
        mx = (x) => Math.max(x.c || 0, x.m || 0, x.d || 0),
        v = all.slice().sort((a, b) => sev(b) - sev(a) || mx(b) - mx(a) || a.n.localeCompare(b.n));
    return `<div class="vms"><div class="vmh"><span></span><span>VM</span><span>CPU</span><span>MEM</span><span>DISK</span></div>${
        v.length
            ? v
                  .map((x) => {
                      const on = ro(x),
                          sv = sev(x);
                      return `<div class="vmr${on ? "" : " off"}${sv > 0 ? " lv" + sv : ""}"><span class="dot ${on ? "up" : x.s === "paused" ? "warn" : ""}"></span><span class="vn" title="${e(x.n)} (${e(x.s)})">${e(x.n)}</span>${[
                          ["c", "cpu"],
                          ["m", "mem"],
                          ["d", "disk"],
                      ]
                          .map(
                              ([f, k]) =>
                                  `<span class="vc ${on && x[f] != null ? cls(x[f], k) : ""}"${f === "m" && x.mg ? ` title="${T("Minne från gästen (SNMP)", "Memory from guest (SNMP)")}"` : ""}>${on && x[f] != null ? Math.round(x[f]) + "%" : ""}</span>`,
                          )
                          .join("")}</div>`;
                  })
                  .join("")
            : `<p class="mut">${T("Inga VM:ar", "No VMs")}</p>`
    }</div>`;
};
const NV = {
        cisco: "Cisco",
        meraki: "Meraki",
        hp: "HP ProCurve",
        aosc: "Aruba AOS-CX",
        huawei: "Huawei",
        unifi: "UniFi",
        opnsense: "OPNsense",
        pfsense: "pfSense",
        synology: "Synology",
        qnap: "QNAP",
        truenas: "TrueNAS",
        netapp: "NetApp",
        dell: "Dell EMC",
        hpe: "HPE",
        generic: "SNMP",
        idrac: "iDRAC",
        ilo: "iLO",
        ipmi: "IPMI",
    },
    NR = {
        bmc: "BMC",
        nas: "NAS",
        san: "SAN",
        switch: "Switch",
        router: "Router",
        firewall: T("Brandvägg", "Firewall"),
        ap: T("Accesspunkt", "Access point"),
    };
const nwInfo = (s) =>
    `<small><span class="lb">IP</span>${e(s.host)}</small><small class="os" title="${e(s.nw.model)}"><span class="lb">${T("Modell", "Model")}</span>${e(s.nw.model || NV[s.nw.v] || s.nw.v)}</small>${s.nw.role === "nas" || s.nw.role === "san" ? "" : `<small><span class="lb">${T("Typ", "Type")}</span>${e(NR[s.nw.role] || s.nw.role)}</small>`}`;
const upt = (u) => {
    if (!u) return "";
    const d = Math.floor(u / 86400),
        h = Math.floor((u % 86400) / 3600);
    return d ? d + "d " + h + "h" : h + "h " + Math.floor((u % 3600) / 60) + "m";
};
const nwStats = (s) => {
    const n = s.nw,
        r = [];
    if (n.tot) r.push([T("Portar upp", "Ports up"), `${n.up} / ${n.tot}`, ""]);
    if (n.temp != null)
        r.push([T("Temperatur", "Temperature"), Math.round(n.temp) + " °C", n.temp >= 75 ? "bad" : n.temp >= 65 ? "warn" : "ok"]);
    if (n.watts != null) r.push([T("Effekt", "Power draw"), Math.round(n.watts) + " W", ""]);
    if (n.fan[1]) r.push([T("Fläktar", "Fans"), `${n.fan[0]} / ${n.fan[1]} OK`, n.fan[0] < n.fan[1] ? "bad" : "ok"]);
    if (n.psu[1]) r.push([T("Nätdelar", "Power supplies"), `${n.psu[0]} / ${n.psu[1]} OK`, n.psu[0] < n.psu[1] ? "bad" : "ok"]);
    if (n.busy)
        r.push([
            T("Mest belastad port", "Busiest port"),
            `${e(n.busy.n)} ${Math.round(n.busy.p)}%`,
            n.busy.p >= 90 ? "bad" : n.busy.p >= 75 ? "warn" : "",
        ]);
    if (n.poe) {
        const p = n.poe;
        r.push([
            "PoE",
            `${p.n} / ${p.tot} ${T("portar", "ports")}${p.use != null ? " · " + Math.round(p.use) + (p.bud ? " / " + Math.round(p.bud) : "") + " W" : ""}`,
            p.bud && p.use >= p.bud * 0.9 ? "bad" : p.bud && p.use >= p.bud * 0.75 ? "warn" : "",
        ]);
    }
    if (n.mk) {
        const m = n.mk;
        r.push([T("Enheter", "Devices"), m.n - m.off + " / " + m.n + " online", m.off ? "bad" : "ok"]);
        if (m.off) r.push([T("Offline", "Offline"), m.offn.join(", ") + (m.off > m.offn.length ? " …" : ""), "bad"]);
        if (m.cl) r.push([T("Klienter", "Clients"), String(m.cl), ""]);
    }
    if (n.wifi) {
        const w = n.wifi;
        if (w.cl != null) r.push([T("Klienter", "Clients"), String(w.cl), ""]);
        (w.rad || []).forEach((x) => {
            if (x.cu != null)
                r.push([
                    (x.b || x.n) + " " + T("kanalbelastning", "channel use"),
                    Math.round(x.cu) + " %",
                    x.cu >= 85 ? "bad" : x.cu >= 70 ? "warn" : "ok",
                ]);
        });
    }
    if (n.uptime) r.push(["Uptime", upt(n.uptime), ""]);
    const st = n.role === "nas" || n.role === "san" || n.role === "bmc";
    return r.length
        ? `<div class="sec">${st ? T("Hårdvara", "Hardware") : T("Nätverksenhet", "Network device")}</div><div class="nws">${r.map(([l, v, c]) => `<div class="nwr"><span>${e(l)}</span><b class="${c}">${e(v)}</b></div>`).join("")}</div>`
        : "";
};
const info = (s) =>
    s.nw
        ? nwInfo(s)
        : s.hvh
          ? infoH(s)
          : `${s.name !== s.host ? `<small><span class="lb">IP</span>${e(s.host)}</small>` : ""}${s.os_info ? `<small class="os" title="${e(s.os_info)}"><span class="lb">OS</span>${e(s.os_info)}</small>` : ""}${s.hv ? `<small><span class="lb">VMs</span>${s.hv.run}${s.hv.tot > s.hv.run ? " / " + s.hv.tot : ""} ${T("igång", "running")}</small>` : ""}`;
const HV = Object.assign({ cpu: 1, mem: 1, disk: 1, dk: 1, card: 1 }, window.HOV || {});
const ICON_MISSING = {};
const ignMini = (s) => {
    if (!ADMIN || s.real === "dis" || (s.real === "ok" && !s.maint)) return "";
    const tt = s.maint
        ? T("Larm pausade – klicka för att återuppta", "Alerts paused – click to resume")
        : T("Pausa larm för den här enheten", "Pause alerts for this unit");
    return `<button type="button" class="ign mini${s.maint ? " on" : ""}" data-id="${s.sid || s.id}" data-p="${s.maint ? 1 : 0}" data-ptip="${e(tt)}">${s.maint ? `<svg viewBox="0 0 10 10" width="9" height="9" fill="currentColor"><rect x="2" y="1.5" width="2.2" height="7" rx=".6"/><rect x="5.8" y="1.5" width="2.2" height="7" rx=".6"/></svg>` : `<svg viewBox="0 0 10 10" width="9" height="9" fill="currentColor"><rect x="4.1" y="1" width="1.8" height="5.2" rx=".9"/><circle cx="5" cy="8.2" r="1"/></svg>`}</button>`;
};
const rate = (b) => {
    b = +b || 0;
    return b >= 1e9
        ? (b / 1e9).toFixed(1) + " Gb/s"
        : b >= 1e6
          ? (b / 1e6).toFixed(b >= 1e8 ? 0 : 1) + " Mb/s"
          : b >= 1e3
            ? Math.round(b / 1e3) + " kb/s"
            : Math.round(b) + " b/s";
};
const usg = (s) => {
    if (!window.HOV || !HOV.usg || s.st === "dis" || s.st === "off") return "";
    if (s.svc) {
        const ck = (s.checks || []).filter((c) => !c.hidden && c.enabled !== 0),
            cn = { TCP: [0, 0], URL: [0, 0], PING: [0, 0], CERT: [0, 0] },
            lv = ["okt", "warnt", "badt"],
            up = (k, l) => {
                cn[k][0]++;
                if (l > cn[k][1]) cn[k][1] = l;
            };
        ck.forEach((c) => {
            const dn = c.last_status === "down" && c.mon_up !== 0 ? 2 : 0,
                mv = msVal(c),
                ml = mv !== null ? lvl("ms", mv) : 0,
                cd = certDays(c);
            if (c.kind === "ping") up("PING", dn);
            else if (c.src === "tcp") up("TCP", Math.max(dn, ml));
            else if (c.src === "url") {
                up("URL", Math.max(dn, ml));
                if (cd !== null) {
                    const t = (window.TH && TH.cert) || { c: 14, w: 30 };
                    up("CERT", cd < t.c ? 2 : cd < t.w ? 1 : 0);
                }
            }
        });
        const r = Object.keys(cn)
            .filter((k) => cn[k][0] > 0)
            .map((k) => `<span class="${lv[cn[k][1]]}">${k} ${cn[k][0]}</span>`);
        return r.length ? `<span class="cu">${r.join("")}</span>` : "";
    }
    const sp = (c, t) => `<span class="${c}">${t}</span>`,
        lv = ["okt", "warnt", "badt"],
        nn = (v) => v !== null && v !== undefined && v !== "",
        o = [];
    if (s.nw && s.nw.role === "bmc") {
        if (s.nw.cts && s.nw.cts.length) {
            const one = s.nw.cts.length === 1;
            s.nw.cts.forEach((c) => o.push(sp("", `${one ? "CPU" : c[0]} ${c[1]}${one ? " °C" : "°"}`)));
        } else if (nn(s.nw.ct)) o.push(sp("", `CPU ${Math.round(s.nw.ct)} °C`));
        if (nn(s.nw.watts)) o.push(sp("", `${Math.round(s.nw.watts)} W`));
    } else if (s.nw && !["nas", "san"].includes(s.nw.role)) {
        if (s.nw.tr) {
            o.push(sp("ti1", "↓ " + rate(s.nw.tr[0])));
            o.push(sp("ti2", "↑ " + rate(s.nw.tr[1])));
        }
        if (s.nw.role === "ap" && s.nw.wifi && nn(s.nw.wifi.cl))
            o.push(`<span class="cr" title="${T("Anslutna klienter", "Connected clients")}">${s.nw.wifi.cl}</span>`);
        else if (s.nw.role === "switch" && s.nw.tot > 0)
            o.push(`<span class="cr" title="${T("Portar med länk / totalt", "Ports with link / total")}">${s.nw.up}/${s.nw.tot}</span>`);
        if (s.nw.stack)
            o.push(`<span class="cr ${s.nw.stack.n === s.nw.stack.tot ? "" : "badt"}" title="${T("Stackmedlemmar som är redo / totalt", "Stack members ready / total")}">Stack ${s.nw.stack.n}/${s.nw.stack.tot}</span>`);
    } else {
        if (nn(s.cpu)) o.push(sp(lv[lvl("cpu", s.cpu)], `CPU ${Math.round(s.cpu)}%`));
        if (nn(s.mem)) o.push(sp(lv[lvl("mem", s.mem)], `MEM ${Math.round(s.mem)}%`));
        const dk = (s.disks || []).filter((d) => d.t > 0);
        if (dk.length) {
            const m = Math.max(...dk.map(used));
            o.push(sp(lv[lvl("disk", m)], `DISK ${Math.round(m)}%`));
        }
    }
    return o.length ? `<span class="cu">${o.join("")}</span>` : "";
};
const cmpCard = (s) => {
    const l1 = s.svc ? s.checks.filter((c) => !c.hidden).length + " " + T("kontroller", "checks") : s.host,
        l2 = s.svc
            ? ""
            : s.nw
              ? s.nw.model || NV[s.nw.v] || s.nw.v || ""
              : s.hvh
                ? (HT[s.hvh.type] || s.hvh.type) + (s.hvh.ver ? " " + s.hvh.ver : "")
                : s.os_info || "";
    return `<a class="card srv cmp ${s.st}" draggable="${EDIT ? "true" : "false"}" data-id="${s.id}" href="${s.svc ? "services.php" : (s.nw ? "netdev.php?id=" : s.hvh ? "host.php?id=" : "server.php?id=") + (s.sid || s.id)}"><div class="cn${ignMini(s) ? " hasign" : ""}">${icon(s, 1, 1)}<span>${e(s.name)}</span></div>${ignMini(s)}${dkIcon(s, "dkcorner")}<span class="cl">${e(l1)}</span><span class="cl">${e(l2) || "&nbsp;"}</span>${usg(s) || `<span class="cs">${label[s.st]}</span>`}</a>`;
};
const iconCands = (s) => {
    const o = [];
    if (s.svc) o.push("svc");
    else if (s.hvh) {
        o.push("hv-" + s.hvh.type);
    } else if (s.nw) {
        const v = s.nw.v,
            r = s.nw.role;
        o.push("nw-" + v + "-" + r, "nw-" + v, "nw-" + r);
    } else {
        if (/truenas|synology|qnap|openmediavault|unraid|freenas/i.test(s.os_info || "")) o.push("nas");
        const d = String(s.os_info || "")
            .toLowerCase()
            .match(/^[a-z]+/);
        if (d) o.push("os-" + d[0]);
        o.push("os-" + (s.os === "windows" ? "windows" : "linux"));
    }
    o.push("server");
    return o.filter((x) => !ICON_MISSING[x] && (!window.ICONS || ICONS.includes(x)));
};
const dkIcon = (s, cls) =>
    s.dkc && (!window.ICONS || ICONS.includes("docker"))
        ? `<img class="${cls || "ti vm"}" src="assets/icons/docker.svg" alt="Docker" title="Docker${s.dkc.tot !== null ? " – " + s.dkc.run + " / " + s.dkc.tot + " " + T("containrar körs", "containers running") : ""}">`
        : "";
const dkBox = (s) =>
    s.dkc && s.dkc.tot !== null
        ? `<div class="dkr" data-s="${s.id}"><span>${T("Containrar", "Containers")}</span><b class="${s.dkc.run === s.dkc.tot ? "okt" : "badt"}">${s.dkc.run} / ${s.dkc.tot} ${T("körs", "running")}</b></div>`
        : "";
const vmIcon = (s) => {
    if (!s.virt || !(!window.ICONS || ICONS.includes("vm"))) return "";
    const v = s.virt,
        tt =
            T("Virtuell maskin", "Virtual machine") +
            (v.t || v.hv ? " – " + (v.t || v.hv) : "") +
            (v.h ? " " + T("på", "on") + " " + v.h : "");
    return `<img class="ti vm" src="assets/icons/vm.svg" alt="VM" title="${e(tt)}">`;
};
const icon = (s, nd, cm) => {
    const c = iconCands(s),
        ho = cm && window.HOV && HOV.hos,
        hv = cm && window.HOV && HOV.hvm;
    return (
        (ho
            ? ""
            : s.bi
              ? `<i class="ti ico bi" style="-webkit-mask-image:url(${s.bi});mask-image:url(${s.bi})"></i>`
              : c.length
                ? `<img class="ti" src="assets/icons/${c[0]}.svg" data-c="${c.slice(1).join(",")}" data-k="${c[0]}" alt="">`
                : "") +
        (hv ? "" : vmIcon(s)) +
        (nd ? "" : dkIcon(s))
    );
};
document.addEventListener(
    "error",
    (ev) => {
        const i = ev.target;
        if (!i || i.tagName !== "IMG" || !i.classList.contains("ti")) return;
        ICON_MISSING[i.dataset.k] = 1;
        const r = (i.dataset.c || "").split(",").filter((x) => x && !ICON_MISSING[x]);
        if (!r.length) {
            i.remove();
            return;
        }
        i.dataset.k = r[0];
        i.dataset.c = r.slice(1).join(",");
        i.src = "assets/icons/" + r[0] + ".svg";
    },
    true,
);
const rk = (c) => (c.enabled === 0 ? 3 : stOf(c) === "down" ? 0 : c.last_status === "up" ? 2 : 1);
const svcList = (s) => {
    const rows = s.checks.map((c, i) => [c, i]).filter(([c]) => !c.hidden);
    if (!s.so) rows.sort((a, b) => rk(a[0]) - rk(b[0]));
    return `<div class="slist">${
        rows.length
            ? rows
                  .map(([c, i]) => {
                      const inl = (x) => x && c.label.toLowerCase().includes(String(x).toLowerCase()),
                          mv = msVal(c),
                          cd = certDays(c),
                          ms = cd !== null ? cd + " d" : mv !== null ? Math.round(mv) + " ms" : "",
                          tg = c.target && c.src !== "url" && !inl(c.target) ? c.target : "",
                          ty = (c.ts || c.type) && !inl(c.ts || c.type) ? c.ts || c.type : "";
                      return `<div class="srow ${c.enabled === 0 ? "dis" : stOf(c)}" data-s="${s.id}" data-i="${i}"${c.src === "url" && c.target ? ` title="${e(c.target)}"` : ""}><span class="dot"></span><div class="sb"><div class="sl">${e(c.label)}</div>${ty || tg ? `<div class="ss">${e(ty)}${ty && tg ? " · " : ""}${e(tg)}</div>` : ""}</div>${ms ? `<span class="ms ${cd !== null ? (cd < TH.cert.c ? "bad" : cd < TH.cert.w ? "warn" : "") : c.mon_ms === 1 ? msCls(mv) : ""}"${cd !== null ? ` title="${T("Dagar tills certifikatet löper ut", "Days until the certificate expires")}"` : ""}>${e(ms)}</span>` : ""}</div>`;
                  })
                  .join("")
            : `<p class="mut">${T("Alla checks är dolda.", "All checks are hidden.")}</p>`
    }</div>`;
};
const PBT = {
    backup: ["Backup", "Backup"],
    prune: ["Prune", "Prune"],
    prunejob: ["Prune", "Prune"],
    verificationjob: ["Verify", "Verify"],
    verify: ["Verify", "Verify"],
    garbage_collection: ["Skräpsamling", "Garbage collection"],
    syncjob: ["Sync", "Sync"],
    sync: ["Sync", "Sync"],
};
const pbAgo = (t) => {
    if (!t) return "–";
    const m = Math.max(0, Math.round((Date.now() / 1000 - t) / 60));
    return (m < 60 ? m + " min" : m < 2880 ? Math.round(m / 6) / 10 + " h" : Math.round(m / 1440) + " d") + T(" sedan", " ago");
};
const pbsBox = (p) => {
    const L = { ok: "OK", warn: T("Varning", "Warning"), fail: T("Misslyckades", "Failed"), run: T("Pågår", "Running") };
    const r = (c, n, sub, st, ts) =>
        `<div class="pbr ${c}"><span class="dot"></span><span class="pn">${e(n)}${sub ? ` <small>${e(sub)}</small>` : ""}</span><span class="ps">${e(st)}</span><span class="pt">${e(ts)}</span></div>`;
    return `<div class="pbs"><div class="pbh">${T("Backupjobb – senaste körning", "Backup jobs – latest run")}</div>${(p.jobs || []).map((j) => r(j.c === "fail" ? "bad" : j.c === "warn" ? "warn" : j.c === "run" ? "run" : "ok", T(...(PBT[j.t] || [j.t, j.t])), j.id, L[j.c] || j.c, pbAgo(j.e))).join("") || `<p class="mut">${T("Inga jobb de senaste 7 dygnen.", "No jobs in the last 7 days.")}</p>`}${(p.stores || []).map((x) => r(!x.e || (Date.now() / 1000 - x.e) / 3600 > (p.hrs || 48) ? "bad" : "ok", T("Senaste backup", "Latest backup"), x.n, x.e ? "" : T("saknas", "none"), pbAgo(x.e))).join("")}</div>`;
};
const ifBox = (l) =>
    `<div class="pbs"><div class="pbh">Interfaces</div>${l.map((x) => `<div class="pbr ${x.u === 1 ? "ok" : x.u === 2 ? "run" : "bad"}"><span class="dot"></span><span class="pn">${e(x.n)}${x.a ? ` <small>${e(x.a)}</small>` : ""}</span><span class="ps">${x.u === 1 ? "up" : x.u === 2 ? T("avstängd", "disabled") : "down"}</span><span class="pt">${x.u === 1 && x.i !== undefined && x.i !== null ? `↓${fmtBps(x.i || 0)} ↑${fmtBps(x.o || 0)}` : ""}</span></div>`).join("")}</div>`;
const smartBox = (m) =>
    `<div class="pbs"><div class="pbh">SMART</div><div class="pbr ${m.fail ? "bad" : m.warn ? "warn" : "ok"}"><span class="dot"></span><span class="pn">${m.tot} ${T("diskar", "disks")}</span><span class="ps">${m.fail ? m.fail + " " + T("felar", "failing") : m.warn ? m.warn + " " + T("varnar", "warning") : m.ok === m.tot ? T("alla OK", "all OK") : m.ok === 0 ? T("hälsa okänd", "health unknown") : m.ok + " OK"}</span></div></div>`;
const HK = { raid: "RAID", pool: "Pool", volume: T("Volym", "Volume"), disk: T("Disk", "Disk"), system: T("System", "System") };
const healthBox = (m) =>
    `<div class="pbs"><div class="pbh">${T("Lagringsstatus", "Storage health")}</div>${m.rows.map((x) => `<div class="pbr ${x.s === "fail" ? "bad" : x.s === "warn" ? "warn" : "ok"}"><span class="dot"></span><span class="pn">${e(x.n)} <small>${e(HK[x.k] || x.k)}</small></span><span class="ps">${e(x.t)}</span></div>`).join("")}</div>`;
function body(s) {
    let h = "";
    const c =
            s.cpu !== null
                ? `<div>${blk(s.cores ? `${s.cores} ${T("kärnor", "cores")}` : "", s.cpu, "CPU", HV.cpu && !s.node ? `data-m="cpu" data-s="${s.id}"` : "", "cpu")}</div>`
                : "",
        m =
            s.mem !== null
                ? `<div>${blk(s.mem_t ? `${sz(s.mem_u)} / ${sz(s.mem_t)}` : "", s.mem, "MEM", HV.mem && !s.node ? `data-m="mem" data-s="${s.id}"` : "", "mem")}</div>`
                : "";
    if (c || m) h += `<div class="two${c && m ? "" : " one"}">${c}${m}</div>`;
    if (s.hvh) h += vmList(s);
    const stg = s.nw && (s.nw.role === "nas" || s.nw.role === "san"),
        dk = s.disks.length
            ? `<div class="disks">${s.disks.map((d) => blk(`${sz(d.t - d.f)} / ${sz(d.t)}`, used(d), d.n, HV.disk && !s.node ? `data-m="disk" data-s="${s.id}" data-d="${encodeURIComponent(d.n)}"` : "", "disk")).join("")}</div>`
            : "";
    if (stg) {
        h += dk;
        if (s.health) h += healthBox(s.health);
        if (s.smart) h += smartBox(s.smart);
    }
    if (s.nw) h += nwStats(s);
    if (s.nw && s.nw.wifi && s.nw.wifi.ssid.length)
        h += `<div class="pbs"><div class="pbh">Wi-Fi</div>${s.nw.wifi.ssid.map((x) => `<div class="pbr ok"><span class="dot"></span><span class="pn">${e(x.n)}</span><span class="ps">${x.c} ${T("klienter", "clients")}</span></div>`).join("")}</div>`;
    if (s.pbs) h += pbsBox(s.pbs);
    if (!stg) {
        if (s.smart) h += smartBox(s.smart);
    }
    if (s.ifs && s.ifs.length) h += ifBox(s.ifs);
    if (!stg) h += dk;
    if (s.dkc) h += dkBox(s);
    return (
        h ||
        `<p class="mut">${T("Inga mätvärden än – lägg till en SNMP- eller Zabbix-check.", "No metrics yet – add an SNMP or Zabbix check.")}</p>`
    );
}
let hover = false,
    hk = 0,
    FORCE = false;
const cache = {},
    D = {};
const normCard = (
    s,
) => `<a class="card srv ${s.st}${s.svc ? " svc" : ""}" draggable="${EDIT ? "true" : "false"}" data-id="${s.id}" href="${s.svc ? "services.php" : (s.nw ? "netdev.php?id=" : s.hvh ? "host.php?id=" : "server.php?id=") + (s.sid || s.id)}">
  <header><div><h3>${icon(s)}${e(s.name)}</h3>${s.svc ? "" : info(s)}</div><span class="hr">${ign(s)}${s.maint ? `<span class="pill maint">🔧 ${T("Underhåll", "Maintenance")}</span> ` : ""}<span class="pill ${s.st}">${label[s.st]}</span></span></header>
  <div class="bd">${s.enabled === 0 ? `<p class="mut">${T("Inaktiverad – inga kontroller körs.", "Disabled – no checks are running.")}</p>` : s.offline ? `<p class="mut">${T("Svarar inte på ping/agent", "Not responding to ping/agent")}</p>` : s.svc ? svcList(s) : body(s)}</div>
  ${
      s.svc
          ? ""
          : `<div class="bt">${s.checks
                .filter((c) => !c.hidden && c.last_status === "down" && c.mon_up !== 0 && c.enabled !== 0 && !c.dk)
                .map((c) => `<div class="errl">${e(c.label)}: ${e(c.last_detail)}</div>`)
                .join("")}<div class="chips">${s.checks
                .map((c, i) => [c, i])
                .filter(([c]) => !c.hidden)
                .map(
                    ([c, i]) =>
                        `<span class="chip${c.ico ? " ic" : ""} ${c.enabled === 0 ? "dis" : stOf(c)}${msOf(c) !== null && msCls(msOf(c)) !== "ok" ? " slow-" + msCls(msOf(c)) : ""}" data-s="${s.id}" data-i="${i}">${c.ico ? `<i class="ico" style="-webkit-mask-image:url(${c.ico});mask-image:url(${c.ico})"></i>` : e(c.label)}</span>`,
                )
                .join("")}</div></div>`
  }</a>`;
let WK;
const wkAge = (a) => (a < 60 ? a + " s" : a < 3600 ? Math.floor(a / 60) + " min" : Math.floor(a / 3600) + " h");
// Status dots for the services (worker, Zabbix listener, watchdog): one dot each, in a row, tooltip on hover
const wkInfo = (n, a, tip) => {
    const up = a !== null && a < 60,
        seen = a === null ? T("Aldrig sedd", "Never seen") : T("Senast sedd", "Last seen") + " " + wkAge(a) + " " + T("sedan", "ago"),
        st = up ? T("Körs", "Running") : a === null ? T("Inte startad", "Not started") : T("Stoppad", "Stopped");
    return { up, html: `<div class="${up ? "" : "badt"}"><b>${e(n)}</b>: ${e(st)} · ${e(seen)}</div><div class="mut">${e(tip)}</div>` };
};
const wkOff = (n, t) => ({ up: false, off: true, html: `<div class="mut"><b>${e(n)}</b>: ${e(t)}</div>` });
const wkDots = () => {
    const o = [];
    if (WK !== undefined) {
        o.push({
            k: "w",
            r: wkInfo("Worker", WK.age, T("Bakgrundstjänsten (systemctl) som kör alla kontroller", "The background service (systemctl) that runs all checks")),
        });
        if (!WK.z_on) {
            o.push({ k: "z", r: wkOff("Zabbix listener", T("Inte aktiverad", "Not enabled")) });
        }
        if (!WK.r_on) {
            o.push({ k: "r", r: wkOff("Trap / syslog", T("Inte aktiverad", "Not enabled")) });
        }
        if (WK.r_on) {
            o.push({
                k: "r",
                r: wkInfo(
                    "Trap / syslog",
                    WK.r_age,
                    T("Tjänsten vmmon-recv som tar emot SNMP traps och syslog", "The vmmon-recv service that receives SNMP traps and syslog"),
                ),
            });
        }
        if (WK.z_on) {
            o.push({
                k: "z",
                r: wkInfo(
                    "Zabbix listener",
                    WK.z_age,
                    T("Tjänsten vmmon-zabbix som tar emot data från Zabbix-agenter i active-läge", "The vmmon-zabbix service that receives data from Zabbix agents in active mode"),
                ),
            });
        }
    }
    return o;
};
const wkBox = () => {
    let h = '<div class="wk">';
    const ord = { w: 0, z: 1, r: 2 };
    wkDots()
        .sort((a, b) => ord[a.k] - ord[b.k])
        .forEach((d) => {
            h += `<span class="wdd wkd ${d.r.off ? "off" : d.r.up ? "ok" : "bad"}" data-k="${d.k}"></span>`;
        });
    h += wdDot();
    return h + "</div>";
};
let wkHover = false;
const wkPoll = () =>
    $.getJSON("api/worker.php", (d) => {
        WK = d;
        if (wkHover) return;
        $("#sum .wk").replaceWith($(wkBox()));
    });
wkPoll();
setInterval(wkPoll, 5000);
// Watchdog check-in dot (top left in the toolbar box): green when the watchdog has checked in within the last 5 minutes, red otherwise
let WD = null;
function wdAge(w) {
    return w.age + Math.round((Date.now() - WD.got) / 1000);
}
function wdOk() {
    return WD.list.some((w) => wdAge(w) <= 300 && w.s !== "problem");
}
function wdTip() {
    return WD.list
        .map((w) => {
            const age = wdAge(w),
                ago = age < 90 ? age + " s" : age < 7200 ? Math.round(age / 60) + " min" : age < 172800 ? Math.round(age / 3600) + " h" : Math.round(age / 86400) + " d";
            return `<div class="${age > 300 || w.s === "problem" ? "badt" : ""}">${e(T("Watchdog kollade senast för ", "Watchdog last checked ") + ago + T(" sedan", " ago") + (w.ip ? " " + T("från ", "from ") + w.ip : "") + (w.v ? " v" + w.v : ""))}</div>`;
        })
        .join("");
}
function wdDot() {
    if (!WD || !WD.list.length) return '<span class="wdd wkd off" data-k="d"></span>';
    return `<span class="wdd wkd ${wdOk() ? "ok" : "bad"}" data-k="d"></span>`;
}
function load() {
    if (dragging || hover || (EDIT && !FORCE)) return;
    $.getJSON("api/data.php", { view: VIEW, edit: EDIT ? 1 : 0, lay: LAY }, (all) => {
        if (dragging || hover) return;
        const wm = all.find((x) => x.wdmeta);
        WD = wm ? { list: wm.list, got: Date.now() } : null;
        if (WK !== undefined && !wkHover) $("#sum .wk").replaceWith($(wkBox()));
        all = all.filter((x) => !x.wdmeta);
        const pm = all.find((x) => x.posmeta);
        if (pm || LAYSW) POSS = pm || null;
        all = all.filter((x) => !x.posmeta);
        all.forEach((s) => {
            if (!s.gc && !s.hd && Object.prototype.hasOwnProperty.call(PENDHIDE, s.id)) s.hdn = PENDHIDE[s.id] ? 1 : 0;
        });
        if (PENDDEL.length) all = all.filter((s) => !(s.gc && PENDDEL.includes(s.gid)));
        APIORDER = all.map((s) => String(s.id));
        if (LAYSW) {
            EDIT_ORDER = APIORDER.slice();
            LAYSW = false;
        }
        if (pm && VIEW === "compact" && !pm.u && pm.p) {
            const q = {};
            Object.keys(pm.p).forEach((k) => {
                q[k] = [pm.p[k][0], (pm.p[k][1] - 1) * 2 + 1];
            });
            pm.p = q;
            pm.u = 2;
            POSS = pm;
        }
        if (PENDH.length) all = all.filter((s) => !(s.hd && PENDH.includes(s.hid)));
        const list = all.filter((s) => !s.gc && !s.hd),
            visl = list.filter((s) => !s.hdn),
            gcs = all.filter((s) => s.gc || s.hd);
        Object.keys(HCARDS).forEach((k) => delete HCARDS[k]);
        gcs.forEach((g) => {
            if (g.hd) HCARDS[g.hid] = g;
        });
        Object.keys(GCARDS).forEach((k) => delete GCARDS[k]);
        gcs.forEach((g) => {
            if (g.gc) GCARDS[g.gid] = g;
        });
        const n = { ok: 0, warn: 0, bad: 0, off: 0, dis: 0, igd: 0 };
        list.forEach((s) => {
            s.real = state(s);
            s.st = s.real === "dis" ? "dis" : s.maint && s.real !== "ok" ? "igd" : s.real;
            if (!s.hdn) n[s.st]++;
            D[s.id] = s;
        });
        if (prev !== null && list.some((s) => s.st === "bad" && prev[s.id] !== "bad")) beep();
        prev = {};
        list.forEach((s) => {
            prev[s.id] = s.st;
        });
        if (SORT === "crit") list.sort((a, b) => RANK[a.st] - RANK[b.st]);
        const keepSum = !FORCE && $("#sum .seg:hover,#sum .eb:hover,#sum .editb:hover").length > 0;
        FORCE = false;
        if (!keepSum)
            $("#sum").html(
                `<div class="multi"><span><b>${visl.filter((s) => !s.svc && !s.hvh && !s.nw).length}</b>${T("Servrar", "Servers")}</span><span><b>${visl.filter((s) => s.nw && !["nas", "san", "bmc"].includes(s.nw.role)).length}</b>${T("Nätverk", "Network")}</span>${list.some((s) => s.nw && (s.nw.role === "nas" || s.nw.role === "san")) ? `<span><b>${visl.filter((s) => s.nw && (s.nw.role === "nas" || s.nw.role === "san")).length}</b>${T("Lagring", "Storage")}</span>` : ""}${list.some((s) => s.nw && s.nw.role === "bmc") ? `<span><b>${visl.filter((s) => s.nw && s.nw.role === "bmc").length}</b>BMC</span>` : ""}<span><b>${visl.filter((s) => s.hvh).length}</b>${T("Virtuella", "Virtual")}</span><span><b>${visl.filter((s) => s.svc).reduce((a, s) => a + s.checks.filter((c) => !c.hidden).length, 0)}</b>${T("Tjänster", "Services")}</span></div>${wkBox()}<div class="ok"><b>${n.ok}</b>${label.ok}</div><div class="warn"><b>${n.warn}</b>${label.warn}</div><div class="bad"><b>${n.bad}</b>${label.bad}</div><div class="off"><b>${n.dis}</b>${label.dis}</div><div class="igd"><b>${n.igd}</b>${label.igd}</div><div class="sortbox"><span class="grp"><span class="sl2">${T("Sortering", "Sorting")}</span><span class="seg"><button type="button" class="sortb${SORT === "layout" ? " on" : ""}" data-m="layout" data-tip="${T("Egen ordning", "Own order")}" aria-label="${T("Egen", "Own")}">${IC.move}</button><button type="button" class="sortb${SORT === "crit" ? " on" : ""}" data-m="crit" data-tip="${T("Kritikalitet", "Criticality")}" aria-label="${T("Kritikalitet", "Criticality")}">${IC.warn}</button></span></span><span class="grp"><span class="sl2">${T("Vy", "View")}</span><span class="seg"><button type="button" class="viewb${VIEW === "normal" ? " on" : ""}"${EDIT ? " disabled" : ""} data-m="normal" data-tip="${T("Normal vy", "Normal view")}" aria-label="Normal">${IC.big}</button><button type="button" class="viewb${VIEW === "compact" ? " on" : ""}"${EDIT ? " disabled" : ""} data-m="compact" data-tip="${T("Kompakt vy", "Compact view")}" aria-label="${T("Kompakt", "Compact")}">${IC.small}</button></span></span><span class="grp"><span id="snd" class="snd"></span>${EDIT ? `<span class="eb"><span class="ebb"><button type="button" class="btn sm addg">${T("Lägg till graf", "Add graph")}</button>${VIEW === "compact" ? `<button type="button" class="btn sm addh">${T("Lägg till headline", "Add headline")}</button>` : ""}<button type="button" class="btn sm layb">${T("Layout", "Layout")} ${LAY} ▴</button>${list.some((x) => x.hdn) ? `<button type="button" class="btn sm hmn">${T("Dolda kort", "Hidden cards")} (${list.filter((x) => x.hdn).length}) ▴</button>` : ""}<button type="button" class="btn sm go savel">${T("Spara", "Save")}</button><button type="button" class="btn sm cnl">${T("Avbryt", "Cancel")}</button></span></span>` : ""}<button type="button" class="btn sm editb${EDIT ? " inedit" : ""}"${EDIT ? " disabled" : ""}>${EDIT ? T("Redigeringsläge", "Edit mode") : T("Redigera dash", "Edit dash")}</button></span></div>`,
            );
        if (!keepSum) sndUp();
        $("#grid")
            .toggleClass("cmpg", VIEW === "compact")
            .toggleClass("nob", !!(window.HOV && HOV.nob));
        $("#pv").hide();
        let items;
        if (EDIT) {
            EDIT_ORDER = EDIT_ORDER.filter((x) => all.some((s) => String(s.id) === x));
            all.forEach((s) => {
                if (!EDIT_ORDER.includes(String(s.id))) EDIT_ORDER.push(String(s.id));
            });
            items = EDIT_ORDER.map((x) => all.find((s) => String(s.id) === x));
        } else items = SORT === "crit" ? list.concat(gcs) : all;
        items = items.filter((x) => x && !x.hdn);
        const sc = {};
        $("#grid .srv").each(function () {
            const b = $(this).children(".bd")[0];
            if (b && b.scrollTop) sc[this.dataset.id] = b.scrollTop;
        });
        // keep the page position: hold the height while the cards are rebuilt, then restore the scroll
        const pageY = window.scrollY,
            gridH = $("#grid").outerHeight();
        $("#grid").css("min-height", gridH);
        $("#grid")
            .toggleClass("editing", EDIT)
            .html(
                items.length
                    ? items.map((s) => (s.gc ? gcCard(s) : s.hd ? hdCard(s) : VIEW === "compact" ? cmpCard(s) : normCard(s))).join("")
                    : `<p class="mut">${T("Inga servrar ännu. Gå till Servrar och lägg till den första.", "No servers yet. Go to Servers and add the first one.")}</p>`,
            );
        hideBtns();
        layoutPass();
        hcColors();
        const rs = () =>
            $("#grid .srv").each(function () {
                const t = sc[this.dataset.id],
                    b = $(this).children(".bd")[0];
                if (t && b) b.scrollTop = t;
            });
        rs();
        setTimeout(rs, 0);
        drawGraphs();
        if (window.scrollY !== pageY) window.scrollTo(0, pageY);
        $("#grid").css("min-height", "");
        if (window.scrollY !== pageY) window.scrollTo(0, pageY);
    });
}
// preview of the normal card when hovering in the compact view
let pvT = null;
const pvHide = () => {
    clearTimeout(pvT);
    $("#pv").hide();
    if (!dragging) hover = false;
};
$("#grid")
    .on("mouseenter", ".srv.cmp", function () {
        const el = this,
            id = el.dataset.id;
        if (!HV.card || !window.matchMedia("(hover:hover)").matches || dragging || EDIT) return;
        clearTimeout(pvT);
        pvT = setTimeout(() => {
            const s = D[id];
            if (!s) return;
            hover = true;
            const $p = $("#pv").html(normCard(s).replace(' draggable="true"', "")).css({ visibility: "hidden", display: "block" });
            const r = el.getBoundingClientRect(),
                w = $p.outerWidth(),
                h = $p.outerHeight(),
                vw = innerWidth,
                vh = innerHeight;
            let x = r.left - 4;
            if (x + w > vw - 8) x = r.right + 4 - w;
            x = Math.max(8, Math.min(vw - w - 8, x));
            let y = r.top - 4;
            if (y + h > vh - 8) y = vh - h - 8;
            y = Math.max(8, y);
            $p.css({ left: x, top: y, visibility: "visible" });
        }, 250);
    })
    .on("mouseleave", ".srv.cmp", function (ev) {
        const rt = ev.relatedTarget;
        if (rt && $(rt).closest("#pv").length) return;
        pvHide();
    })
    .on("dragstart", ".srv.cmp", pvHide);
$(document)
    .on("mouseleave", "#pv", function (ev) {
        const rt = ev.relatedTarget;
        if (rt && $(rt).closest("#grid .srv.cmp").length) return;
        pvHide();
    })
    .on("click", "#pv .ign:not(.dis)", function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        const rc = this.getBoundingClientRect(),
            id = this.dataset.id,
            pp = this.dataset.p;
        pvHide();
        pauseAsk(rc, id, pp);
    });
$("#grid")
    .on("dragstart", ".srv", function (ev) {
        if (!EDIT) {
            ev.preventDefault();
            return;
        }
        dragging = true;
        drag = this;
        {
            const pc = cellAt(ev.originalEvent.clientX, ev.originalEvent.clientY);
            GRAB = [pc[0] - (+this.dataset.c || 1), pc[1] - (+this.dataset.r || 1)];
        }
        ev.originalEvent.dataTransfer.effectAllowed = "move";
        ev.originalEvent.dataTransfer.setData("text/plain", this.dataset.id);
        $(this).addClass("drag");
    })
    .on("dragend", ".srv", function () {
        $(this).removeClass("drag");
        $("#grid .hot").removeClass("hot");
        dragging = false;
        drag = null;
        HOT = null;
    });
// ===== Grid layout: cards can be placed freely with gaps =====
let POSE = null,
    POSS = null,
    HOT = null;
const gridEl = () => document.getElementById("grid"),
    gcols = () => {
        const v = getComputedStyle(gridEl()).gridTemplateColumns;
        return v && v !== "none" ? v.split(" ").length : 1;
    };
const spOf = (el, cols) => {
    const cs = getComputedStyle(el),
        m = /span\s+(\d+)/,
        f = (x, y) => {
            const a = m.exec(x) || m.exec(y);
            return a ? +a[1] : 1;
        };
    return [Math.min(f(cs.gridColumnStart, cs.gridColumnEnd), cols), f(cs.gridRowStart, cs.gridRowEnd)];
};
const setPos = (el, c, r) => {
    const [sc, sr] = spOf(el, gcols());
    el.style.gridColumn = c + " / span " + sc;
    el.style.gridRow = r + " / span " + sr;
    el.dataset.c = c;
    el.dataset.r = r;
};
const fits = (c, r, sc, sr, occ, cols) => {
    if (c < 1 || r < 1 || c + sc - 1 > cols) return false;
    for (let i = 0; i < sc; i++) for (let j = 0; j < sr; j++) if (occ.has(c + i + "," + (r + j))) return false;
    return true;
};
const firstFree = (sc, sr, occ, cols) => {
    for (let r = 1; ; r++) for (let c = 1; c <= cols; c++) if (fits(c, r, sc, sr, occ, cols)) return [c, r];
};
const markOcc = (occ, c, r, sc, sr) => {
    for (let i = 0; i < sc; i++) for (let j = 0; j < sr; j++) occ.add(c + i + "," + (r + j));
};
function measure(el) {
    const cs = getComputedStyle(gridEl()),
        cw = cs.gridTemplateColumns.split(" ").map(parseFloat),
        rh = cs.gridTemplateRows.split(" ").map(parseFloat),
        gx = parseFloat(cs.columnGap) || 0,
        gy = parseFloat(cs.rowGap) || 0;
    let x = 0,
        c = 1,
        y = 0,
        r = 1;
    for (let i = 0; i < cw.length; i++) {
        if (Math.abs(x - el.offsetLeft) < 4) {
            c = i + 1;
            break;
        }
        x += cw[i] + gx;
    }
    for (let i = 0; i < rh.length; i++) {
        if (Math.abs(y - el.offsetTop) < 4) {
            r = i + 1;
            break;
        }
        y += rh[i] + gy;
    }
    return [c, r];
}
const storedOK = (cols) => SORT === "layout" && POSS && POSS.cols === cols && POSS.p;
function paintCells(cols) {
    const g = gridEl();
    $(g).children(".cell").remove();
    const occ = new Set();
    let mr = 0;
    g.querySelectorAll(":scope>.srv").forEach((el) => {
        const c = +el.dataset.c,
            r = +el.dataset.r,
            sc = +el.dataset.sc,
            sr = +el.dataset.sr;
        markOcc(occ, c, r, sc, sr);
        mr = Math.max(mr, r + sr - 1);
    });
    let h = "";
    const ex = VIEW === "compact" ? 5 : 2;
    for (let r = 1; r <= mr + ex; r++)
        for (let c = 1; c <= cols; c++)
            if (!occ.has(c + "," + r)) h += `<div class="cell" data-c="${c}" data-r="${r}" style="grid-column:${c};grid-row:${r}"></div>`;
    g.insertAdjacentHTML("beforeend", h);
    g.querySelectorAll(":scope>.gcard").forEach((c) => {
        c.scrollTop = 0;
    });
}
// Critical cards are moved visually to the top under the heading (saved positions are not changed) and return when they become healthy.
// Heading 1 column wide: the card goes to the top of the column and the others are pushed down. Heading 2+ columns wide: critical cards take the places in reading order
// (row by row, from the left) and the card that was there swaps places with the critical card.
function promoteCrit(cards, cols) {
    const pos = {},
        sp = {};
    cards.forEach((el) => {
        const p = POSS.p[el.dataset.id];
        if (p) {
            pos[el.dataset.id] = p.slice();
            sp[el.dataset.id] = spOf(el, cols);
        }
    });
    const hs = cards
            .filter((el) => el.classList.contains("hcard") && pos[el.dataset.id])
            .map((el) => ({ c: pos[el.dataset.id][0], r: pos[el.dataset.id][1], w: sp[el.dataset.id][0], h: sp[el.dataset.id][1] })),
        G = {};
    cards.forEach((el) => {
        const id = el.dataset.id;
        if (!pos[id] || el.classList.contains("hcard") || el.classList.contains("gcard")) return;
        const c = pos[id][0],
            r = pos[id][1],
            w = sp[id][0],
            h = sp[id][1];
        if (w !== 1) return;
        let top = 0,
            hi = -1;
        hs.forEach((x, n) => {
            if (c >= x.c && c < x.c + x.w && x.r + x.h <= r && x.r + x.h > top) {
                top = x.r + x.h;
                hi = n;
            }
        });
        const multi = hi >= 0 && hs[hi].w > 1;
        const k = (multi ? "m" + hi : "c" + c + "|" + top) + "|" + h;
        (G[k] = G[k] || { multi: multi, a: [] }).a.push(el);
    });
    const bad = (el) => (D[el.dataset.id] || {}).st === "bad",
        rc = (x, y) => pos[x.dataset.id][1] - pos[y.dataset.id][1] || pos[x.dataset.id][0] - pos[y.dataset.id][0];
    Object.values(G).forEach((g) => {
        const a = g.a;
        if (a.length < 2 || !a.some(bad)) return;
        const o = a.slice().sort(rc);
        if (!g.multi) {
            const slots = o.map((el) => pos[el.dataset.id][1]),
                n = o.filter(bad).concat(o.filter((el) => !bad(el)));
            n.forEach((el, i) => {
                pos[el.dataset.id][1] = slots[i];
            });
            return;
        }
        const slots = o.map((el) => pos[el.dataset.id].slice()),
            B = o.filter(bad);
        B.forEach((b, i) => {
            const t = slots[i],
                occ = o.find((el) => pos[el.dataset.id][0] === t[0] && pos[el.dataset.id][1] === t[1]);
            if (!occ || occ === b) return;
            const bp = pos[b.dataset.id].slice();
            pos[b.dataset.id] = t.slice();
            pos[occ.dataset.id] = bp;
        });
    });
    return pos;
}
function layoutPass() {
    const g = gridEl(),
        cards = [...g.querySelectorAll(":scope>.srv")],
        cols = gcols();
    if (!EDIT) {
        if (storedOK(cols)) {
            const P = promoteCrit(cards, cols);
            cards.forEach((el) => {
                const p = P[el.dataset.id];
                if (p) setPos(el, p[0], p[1]);
            });
        } else if (SORT === "layout" && POSS && POSS.p) {
            const pp = POSS.p,
                big = 1e6;
            cards
                .map((el, i) => [el, i])
                .sort((a, b) => {
                    const pa = pp[a[0].dataset.id],
                        pb = pp[b[0].dataset.id];
                    return (pa ? pa[1] : big) - (pb ? pb[1] : big) || (pa ? pa[0] : big) - (pb ? pb[0] : big) || a[1] - b[1];
                })
                .forEach((x, i) => {
                    x[0].style.order = i + 1;
                });
        }
        return;
    }
    if (POSE === null) {
        if (storedOK(cols))
            cards.forEach((el) => {
                const p = POSS.p[el.dataset.id];
                if (p) setPos(el, p[0], p[1]);
            });
        POSE = {};
        cards.forEach((el) => {
            POSE[el.dataset.id] = measure(el);
        });
    }
    const occ = new Set();
    cards.forEach((el) => {
        const [sc, sr] = spOf(el, cols);
        el.dataset.sc = sc;
        el.dataset.sr = sr;
        let p = POSE[el.dataset.id];
        if (!p || !fits(p[0], p[1], sc, sr, occ, cols)) p = firstFree(sc, sr, occ, cols);
        POSE[el.dataset.id] = p;
        markOcc(occ, p[0], p[1], sc, sr);
        setPos(el, p[0], p[1]);
    });
    Object.keys(POSE).forEach((k) => {
        if (!cards.some((el) => el.dataset.id === k)) delete POSE[k];
    });
    paintCells(cols);
}
let GRAB = [0, 0];
function cellAt(x, y) {
    const g = gridEl(),
        cs = getComputedStyle(g),
        R = g.getBoundingClientRect(),
        cw = cs.gridTemplateColumns.split(" ").map(parseFloat),
        rh = cs.gridTemplateRows.split(" ").map(parseFloat),
        gx = parseFloat(cs.columnGap) || 0,
        gy = parseFloat(cs.rowGap) || 0,
        px = x - R.left - (parseFloat(cs.paddingLeft) || 0),
        py = y - R.top - (parseFloat(cs.paddingTop) || 0);
    let c = cw.length,
        r = rh.length,
        a = 0;
    for (let i = 0; i < cw.length; i++) {
        a += cw[i] + gx;
        if (px < a) {
            c = i + 1;
            break;
        }
    }
    a = 0;
    for (let i = 0; i < rh.length; i++) {
        a += rh[i] + gy;
        if (py < a) {
            r = i + 1;
            break;
        }
    }
    return [Math.max(1, c), Math.max(1, r)];
}
function dropTarget(t, y, x) {
    const d = drag;
    if (!d) return null;
    const cols = gcols(),
        sc = +d.dataset.sc,
        sr = +d.dataset.sr;
    if (t.classList.contains("cell") || t === d) {
        const [pc, pr] = cellAt(x, y),
            c = Math.max(1, Math.min(pc - GRAB[0], cols - sc + 1)),
            r = Math.max(1, pr - GRAB[1]),
            occ = new Set();
        gridEl()
            .querySelectorAll(":scope>.srv")
            .forEach((el) => {
                if (el !== d) markOcc(occ, +el.dataset.c, +el.dataset.r, +el.dataset.sc, +el.dataset.sr);
            });
        if (!fits(c, r, sc, sr, occ, cols) || (c === +d.dataset.c && r === +d.dataset.r)) return null;
        const hl = [...gridEl().querySelectorAll(".cell")].filter(
            (q) => +q.dataset.c >= c && +q.dataset.c < c + sc && +q.dataset.r >= r && +q.dataset.r < r + sr,
        );
        return { k: "move", c, r, hl };
    }
    if (t.dataset.sc === d.dataset.sc && t.dataset.sr === d.dataset.sr) return { k: "swap", t, hl: [t] };
    const r0 = t.getBoundingClientRect(),
        tr = +t.dataset.r,
        c = Math.min(+t.dataset.c, cols - sc + 1),
        r = y !== undefined && y > r0.top + r0.height / 2 ? tr + +t.dataset.sr : tr;
    return { k: "push", c, r, hl: [t] };
}
function pushPlace(d, c, r) {
    const P = {},
        S = {};
    gridEl()
        .querySelectorAll(":scope>.srv")
        .forEach((el) => {
            P[el.dataset.id] = POSE[el.dataset.id].slice();
            S[el.dataset.id] = [+el.dataset.sc, +el.dataset.sr];
        });
    P[d.dataset.id] = [c, r];
    const q = [d.dataset.id],
        ov = (a, b) =>
            P[a][0] < P[b][0] + S[b][0] && P[b][0] < P[a][0] + S[a][0] && P[a][1] < P[b][1] + S[b][1] && P[b][1] < P[a][1] + S[a][1];
    let n = 0;
    while (q.length && n++ < 5000) {
        const a = q.shift();
        Object.keys(P).forEach((b) => {
            if (b !== a && b !== d.dataset.id && ov(a, b)) {
                P[b] = [P[b][0], P[a][1] + S[a][1]];
                q.push(b);
            }
        });
    }
    Object.keys(P).forEach((k) => {
        POSE[k] = P[k];
    });
}
$("#grid")
    .on("dragover", function (ev) {
        if (!EDIT || !drag) return;
        const t = $(ev.target).closest(".cell,.srv")[0];
        if (!t) return;
        ev.preventDefault();
        $("#grid .hot").removeClass("hot");
        HOT = dropTarget(t, ev.originalEvent.clientY, ev.originalEvent.clientX);
        if (HOT) HOT.hl.forEach((x) => x.classList.add("hot"));
    })
    .on("drop", function (ev) {
        if (!EDIT || !drag || !HOT) return;
        ev.preventDefault();
        const d = drag,
            h = HOT;
        if (h.k === "move") POSE[d.dataset.id] = [h.c, h.r];
        else if (h.k === "push") pushPlace(d, h.c, h.r);
        else {
            const a = POSE[d.dataset.id];
            POSE[d.dataset.id] = POSE[h.t.dataset.id];
            POSE[h.t.dataset.id] = a;
        }
        HOT = null;
        layoutPass();
    });
$("#sum")
    .on("click", ".sortb", function () {
        SORT = this.dataset.m === "crit" ? "crit" : "layout";
        savePref("sort", SORT);
        FORCE = true;
        hover = false;
        load();
    })
    .on("click", ".viewb", function () {
        VIEW = this.dataset.m === "compact" ? "compact" : "normal";
        savePref("view", VIEW);
        FORCE = true;
        hover = false;
        load();
    });
// ===== Edit mode, graph cards and guide =====
const GCARDS = {},
    GCACHE = {},
    GFLY = {},
    HCARDS = {};
let PENDH = [],
    PENDHIDE = {};
const HPRE = ["acc", "ok", "warn", "bad", "off", "btn", "card"],
    hbg = (c) => (HPRE.includes(c) ? `var(--${c})` : c);
const hdCard = (s) =>
    `<div class="card srv hcard hw${s.w}" draggable="${EDIT ? "true" : "false"}" data-id="${s.id}" data-hid="${s.hid}" style="--hb:${hbg(s.color)}${s.tcol && s.tcol !== "auto" ? ";--ht:" + s.tcol : ""}"${s.tcol && s.tcol !== "auto" ? ' data-tc="1"' : ""}><span class="htx">${e(s.text)}</span>${EDIT ? `<span class="hed">✎ ${T("Redigera", "Edit")}</span>` : ""}</div>`;
function hideBtns() {
    if (!EDIT) return;
    $("#grid .srv")
        .not(".gcard,.hcard")
        .each(function () {
            $(this).append(
                `<button type="button" class="hb" data-id="${this.dataset.id}" title="${T("Dölj kortet i den här vyn", "Hide card in this view")}">−</button>`,
            );
        });
}
$(document)
    .on("click", ".layb", function (ev) {
        ev.stopPropagation();
        const had = $(".lmenu").length;
        $(".hmenu").remove();
        if (had) return;
        const r = this.getBoundingClientRect(),
            $m = $('<div class="hmenu lmenu"></div>')
                .html(
                    [1, 2, 3]
                        .map(
                            (n) =>
                                `<button type="button" data-lay="${n}"${n === LAY ? ' style="font-weight:700"' : ""}>${T("Layout", "Layout")} ${n}${n === LAY ? " ✓" : ""}</button>`,
                        )
                        .join(""),
                )
                .appendTo("body");
        $m.css({ left: Math.max(8, Math.min(innerWidth - $m.outerWidth() - 8, r.left)), bottom: innerHeight - r.top + 6 });
    })
    .on("click", ".lmenu button", function () {
        const n = parseInt(this.dataset.lay) || 1;
        $(".hmenu").remove();
        if (n === LAY) return;
        LAY = n;
        savePref("lay", String(n));
        PENDDEL = [];
        PENDH = [];
        PENDHIDE = {};
        POSE = null;
        LAYSW = true;
        FORCE = true;
        hover = false;
        load();
    });
$(document)
    .on("click", ".hmn", function (ev) {
        ev.stopPropagation();
        $(".hmenu").remove();
        const hs = Object.values(D).filter((x) => x.hdn);
        if (!hs.length) return;
        const r = this.getBoundingClientRect(),
            $m = $('<div class="hmenu"></div>')
                .html(
                    hs
                        .map((x) => `<button type="button" data-id="${x.id}">${e(x.name)}<small>${e(x.host || "")}</small></button>`)
                        .join(""),
                )
                .appendTo("body");
        $m.css({ left: Math.max(8, Math.min(innerWidth - $m.outerWidth() - 8, r.left)), bottom: innerHeight - r.top + 6 });
    })
    .on("click", ".hmenu:not(.lmenu) button", function () {
        const s = D[this.dataset.id];
        $(".hmenu").remove();
        if (!s) return;
        PENDHIDE[s.id] = 0;
        gReload();
    })
    .on("click", (ev) => {
        if (!$(ev.target).closest(".hmn,.layb").length) $(".hmenu").remove();
    });
function hcColors() {
    document.querySelectorAll("#grid .hcard:not([data-tc])").forEach((el) => {
        const m = /rgba?\((\d+),\s*(\d+),\s*(\d+)/.exec(getComputedStyle(el).backgroundColor);
        if (!m) return;
        const l = (0.299 * m[1] + 0.587 * m[2] + 0.114 * m[3]) / 255;
        el.style.setProperty("--ht", l > 0.6 ? "#111" : "#fff");
    });
}
function hcEdit(card) {
    const st = card
        ? { w: card.w, color: card.color, text: card.text, tc: card.tcol || "auto" }
        : { w: 2, color: "acc", text: "Headline", tc: "auto" };
    const $o = $('<div class="gwo"><div class="gwb card"></div></div>').appendTo("body"),
        $b = $o.find(".gwb"),
        close = () => {
            $o.remove();
            $(document).off("keydown.hc");
        };
    $o.on("mousedown", (ev) => {
        if (ev.target === $o[0]) close();
    });
    $(document).on("keydown.hc", (ev) => {
        if (ev.key === "Escape") close();
    });
    const isHex = /^#/.test(st.color),
        draw = () => {
            $b.html(
                `<h3>Headline</h3><label class="mut">${T("Text", "Text")}</label><input type="text" class="hct" maxlength="120" value="${e(st.text)}" style="width:100%;margin:4px 0 10px"><label class="mut">${T("Bredd (antal kort)", "Width (cards)")}</label><div class="hwr">${[1, 2, 3, 4, 5, 6, 7, 8].map((n) => `<button type="button" class="btn sm hwb${st.w === n ? " on" : ""}" data-w="${n}">${n}</button>`).join("")}</div><label class="mut">${T("Bakgrundsfärg", "Background colour")}</label><div class="hco">${HPRE.map((c) => `<button type="button" class="sw${st.color === c ? " on" : ""}" data-c="${c}" style="background:var(--${c})" title="${c}"></button>`).join("")}</div><div class="hcw"><label class="${/^#/.test(st.color) ? "on" : ""}"><span class="wheel"></span><input type="color" class="hcc" value="${/^#[0-9a-f]{6}$/i.test(st.color) ? st.color : "#3b82f6"}">${T("Egen färg…", "Custom colour…")}</label></div><label class="mut">${T("Textfärg", "Text colour")}</label><div class="hco"><button type="button" class="btn sm tcb${st.tc === "auto" ? " on" : ""}" data-v="auto">${T("Auto", "Auto")}</button><button type="button" class="btn sm tcb${st.tc === "#ffffff" ? " on" : ""}" data-v="#ffffff">${T("Vit", "White")}</button><button type="button" class="btn sm tcb${st.tc === "#111111" ? " on" : ""}" data-v="#111111">${T("Svart", "Black")}</button><span class="hcw"><label class="${/^#/.test(st.tc) && st.tc !== "#ffffff" && st.tc !== "#111111" ? "on" : ""}"><span class="wheel"></span><input type="color" class="tcc" value="${/^#[0-9a-f]{6}$/i.test(st.tc) ? st.tc : "#ffffff"}">${T("Egen…", "Custom…")}</label></span></div>` +
                    `<div class="gwf"><button type="button" class="btn sm go hcs">${T("Spara", "Save")}</button>${card ? `<button type="button" class="btn sm danger hcd">${T("Ta bort", "Remove")}</button>` : ""}<button type="button" class="btn sm hcx">${T("Avbryt", "Cancel")}</button></div>`,
            );
        };
    draw();
    $b.on("input", ".hct", function () {
        st.text = this.value;
    })
        .on("click", ".hwb", function () {
            st.w = +this.dataset.w;
            const t = $b.find(".hct").val();
            draw();
            $b.find(".hct").val(t);
        })
        .on("click", ".sw", function () {
            st.color = this.dataset.c;
            st.text = $b.find(".hct").val();
            draw();
        })
        .on("input", ".hcc", function () {
            st.color = this.value;
            $b.find(".sw").removeClass("on");
            $(this).parent().addClass("on");
        })
        .on("input", ".tcc", function () {
            st.tc = this.value;
            $b.find(".tcb").removeClass("on");
            $(this).parent().addClass("on");
        })
        .on("click", ".tcb", function () {
            st.tc = this.dataset.v;
            st.text = $b.find(".hct").val();
            draw();
        })
        .on("click", ".hcx", close)
        .on("click", ".hcd", () => {
            if (!confirm(T("Ta bort headline-kortet?", "Remove this headline card?"))) return;
            PENDH.push(card.hid);
            EDIT_ORDER = EDIT_ORDER.filter((x) => x !== "h" + card.hid);
            close();
            gReload();
        })
        .on("click", ".hcs", () => {
            $.post(
                "api/hcard.php",
                {
                    t: $("#grid").data("t"),
                    a: "save",
                    lay: LAY,
                    id: card ? card.hid : 0,
                    w: st.w,
                    color: st.color,
                    tcol: st.tc,
                    text: $b.find(".hct").val(),
                },
                (r) => {
                    if (!card && r && r.id) EDIT_ORDER.push("h" + r.id);
                    close();
                    gReload();
                },
                "json",
            ).fail(() => alert(T("Kunde inte spara (har sql/1.64.sql körts?).", "Could not save (has sql/1.64.sql been run?).")));
        });
    setTimeout(() => $b.find(".hct").select(), 0);
}
const gName = (g) => {
    const s = D[g.sid];
    return s ? s.name : g.n || "?";
};
const gTitle = (g) => {
    const s = D[g.sid];
    let w;
    if (g.k === "cpu") w = "CPU";
    else if (g.k === "mem") w = T("Minne", "Memory");
    else if (g.k === "disk") w = T("Disk ", "Disk ") + g.d;
    else if (g.k === "ms") {
        const c = s && s.checks.find((c) => c.id === g.c);
        w = T("Svarstid ", "Response ") + (c ? c.label : g.n || "");
    } else w = T("Trafik ", "Traffic ") + (g.n || "if" + g.i);
    return (s && s.svc ? "" : gName(g) + " · ") + w;
};
const gcCard = (s) =>
    `<div class="card srv gcard ${VIEW === "compact" ? "gcmp gcw" + s.cw + " gch" + s.ch : "w" + s.w}" draggable="${EDIT ? "true" : "false"}" data-id="${s.id}" data-gid="${s.gid}">${EDIT ? `<div class="gctl">${VIEW === "compact" ? `<span class="mut">${T("Bredd", "Width")}</span>${[1, 2, 3, 4].map((n) => `<button type="button" class="btn sm gcwb${s.cw === n ? " on" : ""}" data-n="${n}">${n}</button>`).join("")}<span class="mut">${T("Höjd", "Height")}</span>${[1, 2, 3].map((n) => `<button type="button" class="btn sm gchb${s.ch === n ? " on" : ""}" data-n="${n}">${n}</button>`).join("")}` : `<span class="mut">${T("Bredd", "Width")}</span><button type="button" class="btn sm gw${s.w === 1 ? " on" : ""}" data-w="1">1</button><button type="button" class="btn sm gw${s.w === 2 ? " on" : ""}" data-w="2">2</button>`}${s.graphs.length < 2 ? `<button type="button" class="btn sm gadd">+ ${T("Graf", "Graph")}</button>` : ""}<button type="button" class="btn sm danger gdel">${T("Ta bort kort", "Remove card")}</button></div>` : ""}${s.graphs.map((g, i) => `<div class="gsec"><div class="gt"><span title="${e(gTitle(g))}">${e(gTitle(g))}</span><span class="grg">${RNG.map((r) => `<button type="button" class="gr${(g.r || "24h") === r[0] ? " on" : ""}" data-r="${r[0]}" data-i="${i}">${r[1]}</button>`).join("")}</span>${EDIT && s.graphs.length > 1 ? `<button type="button" class="btn sm danger grm" data-i="${i}">×</button>` : ""}</div><div class="gch" data-gid="${s.gid}" data-i="${i}"></div><div class="gs sub"></div></div>`).join("")}</div>`;
const gReq = (g) => {
    const r = g.r || "24h";
    return g.k === "cpu" || g.k === "mem"
        ? ["api/load.php", { server: g.sid, range: r }]
        : g.k === "disk"
          ? ["api/disk.php", { server: g.sid, disk: g.d, range: r }]
          : g.k === "ms"
            ? ["api/svc_ms.php", { id: g.c, range: r }]
            : ["api/net.php", { server: g.sid, ifx: g.i, range: r }];
};
const RNG = [
    ["24h", "24h"],
    ["7d", T("7d", "7d")],
    ["30d", T("30d", "30d")],
    ["all", T("Allt", "All")],
];
const gFmtMs = (v) => (v >= 100 ? Math.round(v) : Math.round(v * 10) / 10) + " ms";
// Normal view: a card with one graph fills the whole card (otherwise it looks empty); cards with two graphs decide the row height
function gHeight(el) {
    const card = el.closest(".gcard"),
        sec = el.closest(".gsec");
    if (!card || !sec || EDIT || card.querySelectorAll(".gsec").length > 1) return 135;
    const R = parseInt(document.getElementById("grid").style.getPropertyValue("--rh")) || 360;
    return Math.max(135, Math.round(R - 34 - (sec.offsetHeight - el.offsetHeight)));
}
function cmpH(el) {
    const c = GCARDS[el.dataset.gid] || { graphs: [], ch: 2 },
        n = Math.max(1, c.graphs.length),
        H = 104 * (c.ch || 2) - 8;
    return Math.max(40, Math.floor((H - 16 - n * 26 - (n - 1) * 6) / n));
}
function gDraw(el, g, pts) {
    const cmp = VIEW === "compact",
        h = cmp ? cmpH(el) : gHeight(el);
    let ser,
        o = { fit: true, h: h, interactive: true },
        st = "";
    if (g.k === "cpu" || g.k === "mem" || g.k === "disk") {
        const k = g.k === "disk" ? "used" : g.k;
        ser = [
            {
                k: k,
                c: g.k === "cpu" ? "#60a5fa" : g.k === "mem" ? "#c084fc" : "#fbbf24",
                n: g.k === "cpu" ? "CPU" : g.k === "mem" ? T("Minne", "Memory") : g.d,
            },
        ];
        const v = pts.map((p) => p[k]).filter((x) => x != null),
            m = pts.map((p) => p[k + "_max"]).filter((x) => x != null);
        if (v.length)
            st =
                T("Snitt", "Avg") +
                " " +
                (v.reduce((a, b) => a + b, 0) / v.length).toFixed(1) +
                "% · max " +
                (m.length ? Math.max(...m).toFixed(1) : "–") +
                "%";
    } else if (g.k === "ms") {
        ser = [{ k: "ms", c: "#34d399", n: T("Svarstid", "Response") }];
        o.auto = true;
        o.fmt = gFmtMs;
        const v = pts.map((p) => p.ms),
            m = pts.map((p) => p.ms_max);
        if (v.length) st = T("Snitt", "Avg") + " " + gFmtMs(v.reduce((a, b) => a + b, 0) / v.length) + " · max " + gFmtMs(Math.max(...m));
    } else {
        ser = [
            { k: "inb", c: "#60a5fa", n: T("In", "In") },
            { k: "outb", c: "#34d399", n: T("Ut", "Out") },
        ];
        o.auto = true;
        o.fmt = fmtBps;
    }
    mountChart(el, pts, ser, o);
    $(el)
        .next(".gs")
        .text(cmp ? "" : st);
    fitRows();
}
// The card rows in the normal view are as tall as the tallest graph card (measured when the graphs are drawn; never grows outside the card)
function fitRows() {
    const g = document.getElementById("grid");
    if (!g || VIEW === "compact" || EDIT) return;
    let m = 0;
    g.querySelectorAll(".gcard").forEach((c) => {
        if (c.querySelectorAll(".gsec").length > 1) m = Math.max(m, c.scrollHeight);
    });
    const cur = parseInt(g.style.getPropertyValue("--rh")) || 360;
    if (m > cur) {
        g.style.setProperty("--rh", m + "px");
        drawGraphs();
    }
}
function gGet(g, cb) {
    const key = JSON.stringify(g),
        c = GCACHE[key];
    if (c) cb(c.p);
    if (c && Date.now() - c.t < 60000) return;
    if (GFLY[key]) return;
    GFLY[key] = 1;
    const [u, q] = gReq(g);
    $.getJSON(u, q, (d) => {
        GCACHE[key] = { t: Date.now(), p: d.points || [] };
        delete GFLY[key];
        $("#grid .gch").each(function () {
            const gc = GCARDS[this.dataset.gid],
                gg = gc && gc.graphs[this.dataset.i];
            if (gg && JSON.stringify(gg) === key) gDraw(this, gg, GCACHE[key].p);
        });
    }).fail(() => {
        delete GFLY[key];
        if (!c)
            $("#grid .gch").each(function () {
                const gc = GCARDS[this.dataset.gid],
                    gg = gc && gc.graphs[this.dataset.i];
                if (gg && JSON.stringify(gg) === key)
                    this.innerHTML = '<div class="mut" style="padding:14px 4px">' + T("Ingen data", "No data") + "</div>";
            });
    });
}
function drawGraphs() {
    $("#grid .gch").each(function () {
        const gc = GCARDS[this.dataset.gid],
            g = gc && gc.graphs[this.dataset.i],
            el = this;
        if (g)
            gGet(g, (pts) => {
                if (document.body.contains(el)) gDraw(el, g, pts);
            });
    });
}
const gSave = (card, graphs, w, done, ex) =>
    $.post(
        "api/gcard.php",
        Object.assign(
            { t: $("#grid").data("t"), a: "save", lay: LAY, id: card ? card.gid : 0, w: w, v: VIEW, graphs: JSON.stringify(graphs) },
            ex || {},
        ),
        done,
    ).fail((x) =>
        alert(
            T("Kunde inte spara grafkortet", "Could not save the graph card") +
                (x.responseJSON && x.responseJSON.error ? " – " + x.responseJSON.error : ""),
        ),
    );
const gReload = () => {
    FORCE = true;
    hover = false;
    load();
};
$("#sum")
    .on("click", ".editb", () => {
        EDIT = true;
        POSE = null;
        PENDDEL = [];
        PENDH = [];
        PENDHIDE = {};
        EDIT_ORDER = APIORDER.slice();
        gReload();
    })
    .on("click", ".cnl", () => {
        EDIT = false;
        POSE = null;
        PENDDEL = [];
        PENDH = [];
        PENDHIDE = {};
        gReload();
    })
    .on("click", ".savel", () => {
        const dels = PENDDEL.map((id) => $.post("api/gcard.php", { t: $("#grid").data("t"), a: "del", id: id })).concat(
            PENDH.map((id) => $.post("api/hcard.php", { t: $("#grid").data("t"), a: "del", id: id })),
        );
        $.when
            .apply($, dels)
            .then(() =>
                Object.keys(PENDHIDE).length
                    ? $.post("api/hide.php", {
                          t: $("#grid").data("t"),
                          view: VIEW,
                          lay: LAY,
                          ids: JSON.stringify(
                              Object.values(D)
                                  .filter((x) => x.hdn)
                                  .map((x) => String(x.id)),
                          ),
                      })
                    : 0,
            )
            .then(() => {
                let ord = EDIT_ORDER.join(","),
                    pos = "";
                if (POSE) {
                    const ids = Object.keys(POSE),
                        mr = Math.min(...ids.map((k) => POSE[k][1])) - 1,
                        p = {};
                    ids.forEach((k) => {
                        p[k] = [POSE[k][0], POSE[k][1] - (isFinite(mr) ? mr : 0)];
                    });
                    ids.sort((a, b) => p[a][1] - p[b][1] || p[a][0] - p[b][0]);
                    ord = ids.join(",");
                    const u = VIEW === "compact" ? 2 : 0;
                    pos = JSON.stringify({ cols: gcols(), p: p, u: u });
                    POSS = { cols: gcols(), p: p, u: u, posmeta: 1 };
                }
                return $.post("api/order.php", { t: $("#grid").data("t"), order: ord, pos: pos, view: VIEW, lay: LAY });
            })
            .done(() => {
                EDIT = false;
                POSE = null;
                PENDDEL = [];
                PENDH = [];
                PENDHIDE = {};
                gReload();
            })
            .fail(() =>
                alert(
                    T(
                        "Kunde inte spara layouten (har sql/migrate_v26.sql körts?).",
                        "Could not save the layout (has sql/migrate_v26.sql been run?).",
                    ),
                ),
            );
    })
    .on("click", ".addg", () => openWizard(null))
    .on("click", ".addh", () => hcEdit(null));
$("#grid")
    .on("click", ".hb", function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        const s = D[this.dataset.id];
        if (!s) return;
        PENDHIDE[s.id] = s.hdn ? 0 : 1;
        gReload();
    })
    .on("click", "a.srv", (ev) => {
        if (EDIT) ev.preventDefault();
    })
    .on("click", ".hcard", function () {
        if (EDIT && !dragging) {
            const c = HCARDS[this.dataset.hid];
            if (c) hcEdit(c);
        }
    })
    .on("click", ".gw", function () {
        const c = GCARDS[$(this).closest(".gcard").data("gid")];
        if (c && c.w !== +this.dataset.w) gSave(c, c.graphs, +this.dataset.w, gReload);
    })
    .on("click", ".gcwb,.gchb", function () {
        const c = GCARDS[$(this).closest(".gcard").data("gid")];
        if (!c) return;
        const n = +this.dataset.n,
            cw = $(this).hasClass("gcwb") ? n : c.cw,
            ch = $(this).hasClass("gchb") ? n : c.ch;
        if (cw !== c.cw || ch !== c.ch) gSave(c, c.graphs, c.w, gReload, { cw: cw, ch: ch });
    })
    .on("click", ".gr", function () {
        const c = GCARDS[$(this).closest(".gcard").data("gid")],
            i = +this.dataset.i;
        if (!c || (c.graphs[i].r || "24h") === this.dataset.r) return;
        const gs = c.graphs.map((x, j) => (j === i ? Object.assign({}, x, { r: this.dataset.r }) : x));
        gSave(c, gs, c.w, gReload);
    })
    .on("click", ".gdel", function () {
        const c = GCARDS[$(this).closest(".gcard").data("gid")];
        if (!c || !confirm(T("Ta bort grafkortet?", "Remove this graph card?"))) return;
        PENDDEL.push(c.gid);
        EDIT_ORDER = EDIT_ORDER.filter((x) => x !== "g" + c.gid);
        gReload();
    })
    .on("click", ".grm", function () {
        const c = GCARDS[$(this).closest(".gcard").data("gid")];
        if (c)
            gSave(
                c,
                c.graphs.filter((x, i) => i !== +this.dataset.i),
                c.w,
                gReload,
            );
    })
    .on("click", ".gadd", function () {
        const c = GCARDS[$(this).closest(".gcard").data("gid")];
        if (c) openWizard(c);
    });
function openWizard(card) {
    const st = { step: "type", type: null, s: null, gs: [], w: card ? card.w : 1, cw: 2, ch: 2, r: "24h", v: VIEW };
    const $o = $('<div class="gwo"><div class="gwb card"></div></div>').appendTo("body"),
        $b = $o.find(".gwb"),
        close = () => {
            $o.remove();
            $(document).off("keydown.gw");
        };
    $o.on("mousedown", (ev) => {
        if (ev.target === $o[0]) close();
    });
    $(document).on("keydown.gw", (ev) => {
        if (ev.key === "Escape") close();
    });
    const all = Object.values(D),
        TY = {
            server: [T("Server", "Server"), (s) => !s.svc && !s.hvh && !s.nw],
            net: [T("Nätverksenhet", "Network device"), (s) => !!s.nw],
            virt: [T("Virtualiseringshost", "Virtualization host"), (s) => !!s.hvh],
            svc: [T("Tjänst", "Service"), (s) => !!s.svc],
        };
    const opts = (s, ifs) => {
        const o = [];
        if (s.cpu !== null && s.cpu !== undefined) o.push(["CPU", { k: "cpu" }]);
        if (s.mem !== null && s.mem !== undefined) o.push([T("Minne", "Memory"), { k: "mem" }]);
        (s.disks || []).forEach((d) => o.push([T("Disk ", "Disk ") + d.n, { k: "disk", d: d.n }]));
        (s.checks || [])
            .filter((c) => c.id && (c.src === "tcp" || c.src === "url"))
            .forEach((c) => o.push([T("Svarstid ", "Response ") + c.label, { k: "ms", c: c.id, n: c.label }]));
        (ifs || []).forEach((f) => o.push([T("Trafik ", "Traffic ") + f.n + (f.a ? " (" + f.a + ")" : ""), { k: "net", i: f.i, n: f.n }]));
        return o;
    };
    const foot = (back) =>
        `<div class="gwf">${back ? `<button type="button" class="btn sm gwback">${T("Tillbaka", "Back")}</button>` : ""}<button type="button" class="btn sm danger gwx">${T("Avbryt", "Cancel")}</button></div>`;
    const finish = () => {
        const graphs = st.gs.map((g) => Object.assign({}, g, { r: st.r }));
        if (card)
            gSave(card, card.graphs.concat(graphs), card.w, () => {
                close();
                gReload();
            });
        else
            gSave(
                null,
                graphs,
                st.w,
                (r) => {
                    if (r && r.id) EDIT_ORDER.push("g" + r.id);
                    close();
                    gReload();
                },
                VIEW === "compact" ? { cw: st.cw, ch: st.ch } : null,
            );
    };
    function render() {
        if (st.step === "type") {
            const ks = Object.keys(TY).filter((k) => all.some(TY[k][1]));
            $b.html(
                `<h3>${T("Lägg till graf", "Add graph")}</h3><p class="mut">${T("Vad vill du visa en graf för?", "What do you want a graph of?")}</p><div class="gwl">${ks.map((k) => `<button type="button" class="btn gwt" data-k="${k}">${TY[k][0]}</button>`).join("")}</div>${foot(false)}`,
            );
        } else if (st.step === "ent") {
            const l = all.filter(TY[st.type][1]);
            $b.html(
                `<h3>${TY[st.type][0]}</h3><div class="gwl">${l.map((s) => `<button type="button" class="btn gwe" data-id="${s.id}">${e(s.name)}</button>`).join("")}</div>${foot(true)}`,
            );
        } else if (st.step === "graph") {
            const s = st.s;
            $b.html(
                `<h3>${e(s.name)}</h3><p class="mut">${T("Välj graf", "Choose graph")}</p><div class="gwl" id="gwo"><span class="mut">${T("Laddar…", "Loading…")}</span></div>${foot(true)}`,
            );
            const paint = (ifs) => {
                const o = opts(s, ifs);
                $("#gwo")
                    .html(
                        o.length
                            ? o.map((x, i) => `<button type="button" class="btn gwg" data-i="${i}">${e(x[0])}</button>`).join("")
                            : `<span class="mut">${T("Inga grafer tillgängliga för den här posten än.", "No graphs available for this item yet.")}</span>`,
                    )
                    .data("o", o);
            };
            if (st.type === "svc") paint([]);
            else $.getJSON("api/graph_opts.php", { server: s.id }, (d) => paint(d.ifs || [])).fail(() => paint([]));
        } else if (st.step === "card") {
            $b.html(
                `<h3>${T("Grafkort", "Graph card")}</h3><ul class="gwsum">${st.gs.map((g) => `<li>${e(gTitle(g))}</li>`).join("")}</ul><div class="gwl">${VIEW === "compact" ? `<div class="gww"><span class="mut">${T("Bredd", "Width")}</span> ${[1, 2, 3, 4].map((n) => `<button type="button" class="btn sm gwcb${st.cw === n ? " on" : ""}" data-n="${n}">${n}</button>`).join("")}<span class="mut">${T("Höjd", "Height")}</span> ${[1, 2, 3].map((n) => `<button type="button" class="btn sm gwhb${st.ch === n ? " on" : ""}" data-n="${n}">${n}</button>`).join("")}</div>` : `<div class="gww"><span class="mut">${T("Bredd", "Width")}</span> <button type="button" class="btn sm gwwb${st.w === 1 ? " on" : ""}" data-w="1">1 ${T("kort", "card")}</button><button type="button" class="btn sm gwwb${st.w === 2 ? " on" : ""}" data-w="2">2 ${T("kort", "cards")}</button></div>`}<div class="gww"><span class="mut">${T("Period", "Period")}</span>${RNG.map((r) => `<button type="button" class="btn sm gwrb${st.r === r[0] ? " on" : ""}" data-r="${r[0]}">${r[1]}</button>`).join("")}</div>${st.gs.length < 2 ? `<button type="button" class="btn gwmore">+ ${T("Lägg till en andra graf i samma kort", "Add a second graph to this card")}</button>` : ""}<button type="button" class="btn go gwok">${T("Skapa kort", "Create card")}</button></div>${foot(true)}`,
            );
        }
    }
    $b.on("click", ".gwx", close)
        .on("click", ".gwback", () => {
            if (st.step === "card") {
                st.gs.pop();
                st.step = "graph";
            } else if (st.step === "graph") st.step = st.type === "svc" || all.filter(TY[st.type][1]).length === 1 ? "type" : "ent";
            else st.step = "type";
            render();
        })
        .on("click", ".gwt", function () {
            st.type = this.dataset.k;
            const l = all.filter(TY[st.type][1]);
            if (l.length === 1) {
                st.s = l[0];
                st.step = "graph";
            } else st.step = "ent";
            render();
        })
        .on("click", ".gwe", function () {
            st.s = D[this.dataset.id];
            st.step = "graph";
            render();
        })
        .on("click", ".gwg", function () {
            const x = $("#gwo").data("o")[+this.dataset.i];
            st.gs.push(Object.assign({ sid: st.s.id }, x[1]));
            if (card) finish();
            else {
                st.step = "card";
                render();
            }
        })
        .on("click", ".gwwb", function () {
            st.w = +this.dataset.w;
            render();
        })
        .on("click", ".gwcb", function () {
            st.cw = +this.dataset.n;
            render();
        })
        .on("click", ".gwhb", function () {
            st.ch = +this.dataset.n;
            render();
        })
        .on("click", ".gwrb", function () {
            st.r = this.dataset.r;
            render();
        })
        .on("click", ".gwmore", () => {
            st.step = "type";
            render();
        })
        .on("click", ".gwok", finish);
    render();
}
const poll = () => $.get("api/poll.php");
poll();
setInterval(poll, 15000);
load();
setInterval(load, 10000);

$("body").append('<div id="pv"></div><div id="tip"></div>');
function posTip(ev) {
    const t = $("#tip"),
        w = t.outerWidth(),
        h = t.outerHeight();
    let x = ev.clientX + 16,
        y = ev.clientY + 16;
    if (x + w > innerWidth - 8) x = ev.clientX - w - 16;
    if (y + h > innerHeight - 8) y = innerHeight - h - 8;
    t.css({ left: Math.max(8, x), top: Math.max(8, y) });
}
function showTip(el, ev) {
    if (EDIT) return;
    const id = el.dataset.s,
        m = el.dataset.m,
        dk = el.dataset.d ? decodeURIComponent(el.dataset.d) : "",
        key = id + "|24h|" + m + "|" + dk,
        tok = ++hk,
        isd = m === "disk",
        mk = isd ? "used" : m,
        name = isd ? dk : m === "cpu" ? "CPU" : T("Minne", "Memory"),
        col = isd ? "#fbbf24" : m === "cpu" ? "#60a5fa" : "#c084fc";
    hover = true;
    $("#tip").removeClass("sm");
    const draw = (pts) => {
        if (tok !== hk) return;
        const v = pts.map((p) => p[mk]).filter((x) => x != null),
            mx = pts.map((p) => p[mk + "_max"]).filter((x) => x != null);
        $("#tip").html(
            `<div><b>${e(name)}</b> <span class="mut">${isd ? T("Diskanvändning, senaste 24 timmarna", "Disk usage, last 24 hours") : T("senaste 24 timmarna", "last 24 hours")}</span></div><div id="tipc"></div>${v.length ? `<div class="sub">${T("Snitt", "Avg")} ${(v.reduce((a, b) => a + b, 0) / v.length).toFixed(1)}% · Max ${mx.length ? Math.max(...mx).toFixed(1) : "–"}%</div>` : ""}`,
        );
        mountChart($("#tipc")[0], pts, [{ k: mk, c: col, n: name }], { w: 420, h: 170 });
        posTip(ev);
    };
    $("#tip")
        .html(`<div class="mut">${T("Laddar…", "Loading…")}</div>`)
        .show();
    posTip(ev);
    if (cache[key] && Date.now() - cache[key].t < 60000) draw(cache[key].p);
    else
        $.getJSON(
            isd ? "api/disk.php" : "api/load.php",
            isd ? { server: id, disk: dk, range: "24h" } : { server: id, range: "24h" },
            (d) => {
                cache[key] = { t: Date.now(), p: d.points };
                draw(d.points);
            },
        ).fail(() => {
            if (tok === hk)
                $("#tip").html(
                    `<div class="mut">${T("Kunde inte hämta historik (har sql/migrate_v24.sql körts?).", "Could not load history (has sql/migrate_v24.sql been run?).")}</div>`,
                );
        });
}
$("#grid")
    .on("mouseenter", ".hv", function (ev) {
        showTip(this, ev);
    })
    .on("mousemove", ".hv", function (ev) {
        posTip(ev);
    })
    .on("mouseleave", ".hv", function () {
        hover = false;
        hk++;
        $("#tip").hide();
    });
const ago = (s) => (s == null ? "–" : s < 60 ? s + " s" : s < 3600 ? Math.floor(s / 60) + " min" : Math.floor(s / 3600) + " h");
$("#grid")
    .on("mouseenter", ".chip,.srow", function (ev) {
        const c = D[this.dataset.s]?.checks[this.dataset.i];
        if (!c) return;
        hover = true;
        hk++;
        const ok = c.last_status === "up";
        const chp = $(this).hasClass("chip"),
            ttl = c.dk
                ? (c.src === "docker" ? "Docker API" : "Docker (Zabbix agent 2)") + " – " + T("Körande containrar", "Running containers")
                : c.ver || c.type;
        $("#tip")
            .addClass("sm")
            .html(
                `<div>${chp ? `<b>${e(ttl)}</b>` : `<b>${e(c.label)}</b> <span class="mut">${e(c.ver || c.type)}</span>`}</div><div class="${c.enabled === 0 ? "mut" : ok ? "okt" : "badt"}"><b>${c.enabled === 0 ? T("Inaktiverad", "Disabled") : c.last_status ? (ok ? "✔ OK" : "✖ " + T("Nere", "Down")) : T("Väntar", "Pending")}</b></div><div class="resp">${e(c.last_detail || "–")}</div><div class="sub">${T("Senast kontrollerad", "Last checked")}: ${c.age == null ? "–" : ago(c.age) + " " + T("sedan", "ago")}</div>`,
            )
            .show();
        posTip(ev);
    })
    .on("mousemove", ".chip,.srow", function (ev) {
        posTip(ev);
    })
    .on("mouseleave", ".chip,.srow", function () {
        hover = false;
        hk++;
        $("#tip").hide().removeClass("sm");
    });
$("#grid")
    .on("mouseenter", ".dkr", function (ev) {
        const l = D[this.dataset.s]?.dkc?.list;
        if (!HV.dk || !l) return;
        hover = true;
        hk++;
        const ok = l.filter((x) => x[1]),
            bad = l.filter((x) => !x[1]),
            sh = ok.slice(0, 50);
        $("#tip")
            .addClass("sm dkt")
            .html(
                `<div><b>${T("Containrar", "Containers")}</b> <span class="mut">${ok.length} / ${l.length} ${T("körs", "running")}</span></div>${bad.length ? `<div class="badt dkl">${bad.map((x) => `<div>✖ ${e(x[0])} <span class="mut">(${e(x[2])})</span></div>`).join("")}</div>` : ""}<div class="dkl">${sh.map((x) => `<div>✔ ${e(x[0])}</div>`).join("") || '<div class="mut">–</div>'}</div>${ok.length > sh.length ? `<div class="mut">+${ok.length - sh.length} ${T("till", "more")}</div>` : ""}`,
            )
            .show();
        posTip(ev);
    })
    .on("mousemove", ".dkr", function (ev) {
        posTip(ev);
    })
    .on("mouseleave", ".dkr", function () {
        hover = false;
        hk++;
        $("#tip").hide().removeClass("sm dkt");
    });
$("#grid")
    .on("mouseenter", ".ign", function (ev) {
        const sv = D[this.dataset.id] || Object.values(D).find((x) => String(x.sid || x.id) === String(this.dataset.id)),
            list = sv && this.dataset.p !== "1" ? why(sv) : [];
        hover = true;
        hk++;
        $("#tip")
            .addClass("sm pt")
            .html(
                `<div><b>${e(this.dataset.ptip || "")}</b></div>${list.map((x) => `<div class="${x.sev === 2 ? "badt" : "warnt"}">${x.sev === 2 ? T("Kritisk", "Critical") : T("Varning", "Warning")}: ${e(x.text)}</div>`).join("")}`,
            )
            .show();
        posTip(ev);
    })
    .on("mousemove", ".ign", function (ev) {
        posTip(ev);
    })
    .on("mouseleave", ".ign", function () {
        hover = false;
        hk++;
        $("#tip").hide().removeClass("sm pt");
    });
$("#sum")
    .on("mouseenter", ".wdd", function (ev) {
        const k = this.dataset.k;
        let html = "";
        if (k === "d") {
            html = !WD || !WD.list.length ? `<div class="mut">${e(T("Ingen watchdog är aktiv", "No watchdog active"))}</div>` : wdTip();
        } else {
            const d = wkDots().find((x) => x.k === k);
            if (!d) return;
            html = d.r.html;
        }
        hover = true;
        wkHover = true;
        hk++;
        $("#tip").addClass("sm pt").html(html).show();
        posTip(ev);
    })
    .on("mousemove", ".wdd", function (ev) {
        posTip(ev);
    })
    .on("mouseleave", ".wdd", function () {
        hover = false;
        wkHover = false;
        hk++;
        $("#tip").hide().removeClass("sm pt");
    });
$("#grid").on("click", ".ign:not(.dis)", function (ev) {
    ev.preventDefault();
    ev.stopPropagation();
    pauseAsk(this.getBoundingClientRect(), this.dataset.id, this.dataset.p);
});

(function () {
    function fit() {
        document.querySelectorAll(".srv.cmp .cu").forEach(function (u) {
            var r = u.querySelector(".cr");
            if (!r) return;
            r.style.display = "";
            if (u.scrollWidth > u.clientWidth + 1) r.style.display = "none";
        });
    }
    var q = 0;
    function sch() {
        if (q) return;
        q = requestAnimationFrame(function () {
            q = 0;
            fit();
        });
    }
    function init() {
        var g = document.getElementById("grid");
        if (g) new MutationObserver(sch).observe(g, { childList: true, subtree: true });
        addEventListener("resize", sch);
        sch();
    }
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
    else init();
})();

function pauseAsk(rc, id, p) {
    const post = (m) => $.post("api/pause.php", { t: $("#grid").data("t"), id: id, mins: m }, () => load());
    $("#pm").remove();
    if (String(p) === "1") {
        post(-1);
        return;
    }
    const O = [
        [30, "30 min"],
        [60, "1 h"],
        [120, "2 h"],
        [240, "4 h"],
        [480, "8 h"],
        [1440, "24 h"],
        [0, T("Tills vidare", "Indefinitely")],
    ];
    const $m = $(
        `<div id="pm" class="pm"><b>${T("Pausa larm i", "Pause alerts for")}</b>${O.map((o) => `<button type="button" data-m="${o[0]}">${o[1]}</button>`).join("")}</div>`,
    ).appendTo("body");
    const w = $m.outerWidth(),
        h = $m.outerHeight();
    $m.css({ left: Math.max(6, Math.min(innerWidth - w - 6, rc.right - w)), top: Math.min(innerHeight - h - 6, rc.bottom + 4) });
    $m.on("click", "button", function (ev) {
        ev.stopPropagation();
        $m.remove();
        post(+this.dataset.m);
    });
    setTimeout(() => {
        $(document).one("click.pm", () => $m.remove());
    }, 0);
    $(document).one("keydown.pm", (ev) => {
        if (ev.key === "Escape") $m.remove();
    });
}
