// Pull-to-refresh for the installed app (home-screen icon / standalone window), where the browser has no refresh gesture of its own.
// In an ordinary browser tab nothing happens: the browser's own gesture is used there.
(function () {
    var standalone = window.navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
    if (!standalone || !('ontouchstart' in window)) {
        return;
    }
    var THRESHOLD = 80;
    var bar = document.createElement('div');
    bar.id = 'ptr';
    bar.setAttribute('aria-hidden', 'true');
    bar.textContent = '↓';
    document.body.appendChild(bar);
    var startY = 0;
    var dy = 0;
    var active = false;

    function scrolledInside(el) {
        for (; el && el !== document.body; el = el.parentElement) {
            if (el.scrollTop > 0) {
                return true;
            }
        }
        return false;
    }

    function reset() {
        active = false;
        dy = 0;
        bar.style.transform = '';
        bar.classList.remove('rdy', 'busy', 'show');
    }

    document.addEventListener(
        'touchstart',
        function (e) {
            var t = e.target;
            var blocked = e.touches.length !== 1 || window.scrollY > 0 || scrolledInside(t) || (t.closest && t.closest('input,textarea,select,[draggable="true"],.gwo,#nmap,.netmap'));
            if (blocked) {
                active = false;
                return;
            }
            startY = e.touches[0].clientY;
            dy = 0;
            active = true;
        },
        { passive: true }
    );
    document.addEventListener(
        'touchmove',
        function (e) {
            if (!active) {
                return;
            }
            dy = e.touches[0].clientY - startY;
            if (dy <= 0 || window.scrollY > 0) {
                reset();
                return;
            }
            if (e.cancelable && dy > 12) {
                e.preventDefault();
            }
            var pull = Math.min(dy * 0.5, 70);
            bar.classList.add('show');
            bar.style.transform = 'translate(-50%,' + pull + 'px)';
            bar.classList.toggle('rdy', dy > THRESHOLD);
            bar.textContent = dy > THRESHOLD ? '↻' : '↓';
        },
        { passive: false }
    );
    document.addEventListener('touchend', function () {
        if (active && dy > THRESHOLD) {
            bar.classList.add('busy');
            bar.textContent = '↻';
            location.reload();
            return;
        }
        reset();
    });
    document.addEventListener('touchcancel', reset);
})();
