/* Alert sounds (WebAudio, no sound files). VMSND.play(audioContext, id) plays a sound. */
window.VMSND = (function () {
    // step: [frequency, start(s), length(s), waveform, volume, end frequency (optional)]
    var S = {
        classic: [
            [880, 0, 0.26, "sine", 0.25],
            [660, 0.3, 0.26, "sine", 0.25],
            [880, 0.6, 0.26, "sine", 0.25],
        ],
        chime: [
            [1046, 0, 0.55, "sine", 0.2],
            [1318, 0.18, 0.55, "sine", 0.2],
            [1568, 0.36, 0.9, "sine", 0.2],
        ],
        bell: [
            [523, 0, 1.3, "triangle", 0.22],
            [1046, 0, 1.0, "sine", 0.12],
            [523, 0.7, 1.3, "triangle", 0.2],
            [1046, 0.7, 1.0, "sine", 0.1],
        ],
        doorbell: [
            [659, 0, 0.55, "sine", 0.25],
            [523, 0.55, 0.9, "sine", 0.25],
        ],
        soft: [
            [523, 0, 0.45, "sine", 0.18],
            [659, 0.25, 0.45, "sine", 0.18],
            [784, 0.5, 0.7, "sine", 0.18],
        ],
        pulse: [
            [440, 0, 0.16, "sine", 0.3],
            [440, 0.25, 0.16, "sine", 0.3],
            [440, 0.5, 0.16, "sine", 0.3],
        ],
        digital: [
            [1200, 0, 0.08, "square", 0.09],
            [1200, 0.14, 0.08, "square", 0.09],
            [1200, 0.28, 0.08, "square", 0.09],
            [1200, 0.42, 0.08, "square", 0.09],
        ],
        alarm: [
            [740, 0, 0.17, "square", 0.1],
            [988, 0.18, 0.17, "square", 0.1],
            [740, 0.36, 0.17, "square", 0.1],
            [988, 0.54, 0.17, "square", 0.1],
            [740, 0.72, 0.17, "square", 0.1],
            [988, 0.9, 0.17, "square", 0.1],
        ],
        siren: [
            [600, 0, 0.55, "sawtooth", 0.09, 1000],
            [1000, 0.55, 0.55, "sawtooth", 0.09, 600],
            [600, 1.1, 0.55, "sawtooth", 0.09, 1000],
            [1000, 1.65, 0.55, "sawtooth", 0.09, 600],
        ],
        sonar: [
            [1000, 0, 1.0, "sine", 0.25],
            [1000, 1.2, 1.0, "sine", 0.25],
        ],
    };
    function play(AC, id) {
        if (!AC || AC.state !== "running") return false;
        var seq = S[id] || S.classic,
            t = AC.currentTime;
        seq.forEach(function (n) {
            var o = AC.createOscillator(),
                g = AC.createGain(),
                st = t + n[1],
                en = st + n[2];
            o.type = n[3];
            o.frequency.setValueAtTime(n[0], st);
            if (n[5]) o.frequency.linearRampToValueAtTime(n[5], en);
            g.gain.setValueAtTime(0.0001, st);
            g.gain.exponentialRampToValueAtTime(n[4], st + Math.min(0.03, n[2] / 3));
            g.gain.exponentialRampToValueAtTime(0.0001, en);
            o.connect(g);
            g.connect(AC.destination);
            o.start(st);
            o.stop(en + 0.02);
        });
        return true;
    }
    var ctx = null;
    function preview(id) {
        // for Settings/Profile - called from a click
        try {
            ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
            if (ctx.state === "suspended") {
                ctx.resume().then(function () {
                    play(ctx, id);
                });
                return;
            }
            play(ctx, id);
        } catch (e) {}
    }
    return { play: play, preview: preview, ids: Object.keys(S) };
})();
