(function () {
    document.addEventListener(
        "click",
        function (e) {
            var b = e.target.closest && e.target.closest(".ib"),
                o = document.querySelector(".ibp");
            if (o && !(b && o._b === b)) {
                o.remove();
                o = null;
            }
            if (!b) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            if (o) return;
            var p = document.createElement("div");
            p.className = "ibp";
            p.textContent = b.getAttribute("data-i");
            document.body.appendChild(p);
            p._b = b;
            var r = b.getBoundingClientRect();
            p.style.top = window.scrollY + r.bottom + 6 + "px";
            p.style.left = Math.max(8, Math.min(window.scrollX + r.left - 10, window.innerWidth - p.offsetWidth - 8)) + "px";
        },
        true,
    );
    document.addEventListener("keydown", function (e) {
        if (e.key === "Escape") {
            var o = document.querySelector(".ibp");
            if (o) o.remove();
        }
    });
})();
