(() => {
  /* Menu samping di HP */
  const toggle = document.getElementById("menuToggle"),
    sidebar = document.getElementById("sidebar");
  if (toggle && sidebar) {
    toggle.addEventListener("click", () => {
      const open = sidebar.classList.toggle("open");
      toggle.setAttribute("aria-expanded", String(open));
    });
    document.addEventListener("click", (e) => {
      if (
        window.innerWidth <= 900 &&
        sidebar.classList.contains("open") &&
        !sidebar.contains(e.target) &&
        !toggle.contains(e.target)
      ) {
        sidebar.classList.remove("open");
        toggle.setAttribute("aria-expanded", "false");
      }
    });
  }
  /* Pencarian tabel, konfirmasi, validasi, dan status otomatis.
    Memakai delegasi event supaya tetap berfungsi setelah isi halaman diperbarui otomatis. */
  document.addEventListener("input", (e) => {
    const input = e.target.closest && e.target.closest("[data-filter]");
    if (!input) return;
    const table = document.getElementById(input.dataset.filter);
    if (!table) return;
    const q = input.value.toLocaleLowerCase("id");
    table
      .querySelectorAll("tbody tr")
      .forEach(
        (row) =>
          (row.hidden = !row.textContent.toLocaleLowerCase("id").includes(q)),
      );
  });
  document.addEventListener("submit", (e) => {
    const form = e.target;
    if (
      form.dataset &&
      form.dataset.confirm &&
      !confirm(form.dataset.confirm)
    ) {
      e.preventDefault();
      return;
    }
    if (!form.checkValidity()) {
      e.preventDefault();
      form.reportValidity();
    }
  });
  document.addEventListener("change", (e) => {
    const s = e.target;
    if (s.matches && s.matches("select[data-autosubmit]")) s.form.submit();
  });

  /* Pembaruan otomatis: halaman bertanda data-live dimuat ulang diam-diam tiap beberapa detik,
    jadi status yang diubah petugas/admin langsung terlihat tanpa menekan F5. */
  const live = document.querySelector("main.content[data-live]");
  if (live) {
    const every = Math.max(2000, parseInt(live.dataset.live, 10) || 3000);
    const sig = (el) => {
      const c = el.cloneNode(true);
      c.querySelectorAll(".alert").forEach((a) => a.remove());
      return c.innerHTML;
    };
    let busy = false;
    async function refresh() {
      if (busy || document.hidden) return;
      const a = document.activeElement;
      if (a && live.contains(a) && /^(SELECT|INPUT|TEXTAREA)$/.test(a.tagName))
        return; /* jangan ganggu saat sedang memilih/mengetik */
      busy = true;
      try {
        const r = await fetch(location.href, {
          credentials: "same-origin",
          headers: { "X-Requested-With": "fetch" },
          cache: "no-store",
        });
        if (
          r.redirected &&
          !r.url.includes(
            "page=" +
              (new URLSearchParams(location.search).get("page") || "dashboard"),
          )
        ) {
          location.reload();
          return;
        }
        const doc = new DOMParser().parseFromString(
          await r.text(),
          "text/html",
        );
        const next = doc.querySelector("main.content");
        if (!next) {
          location.reload();
          return;
        }
        if (sig(next) !== sig(live)) {
          const alerts = [...live.querySelectorAll(":scope > .alert")];
          next.querySelectorAll(".alert").forEach((x) => x.remove());
          live.innerHTML = next.innerHTML;
          alerts.reverse().forEach((x) => live.prepend(x));
        }
      } catch (e) {}
      busy = false;
    }
    setInterval(refresh, every);
    document.addEventListener("visibilitychange", () => {
      if (!document.hidden) refresh();
    });
  }

  /* Halaman Ambil Antrian: tanggal tampil "31 MARET 2026", kuota dan jam mengikuti data server */
  const f = document.getElementById("formAmbil");
  if (!f) return;
  const BULAN = [
    "JANUARI",
    "FEBRUARI",
    "MARET",
    "APRIL",
    "MEI",
    "JUNI",
    "JULI",
    "AGUSTUS",
    "SEPTEMBER",
    "OKTOBER",
    "NOVEMBER",
    "DESEMBER",
  ];
  const svc = f.elements.service_id,
    date = f.elements.visit_date,
    slot = f.elements.slot;
  const shown = document.getElementById("tglTampil"),
    box = document.getElementById("kuota"),
    btn = document.getElementById("btnAmbil");
  let total = null,
    taken = {};
  const two = (n) => String(n).padStart(2, "0");
  const today = () => {
    const d = new Date();
    return (
      d.getFullYear() + "-" + two(d.getMonth() + 1) + "-" + two(d.getDate())
    );
  };
  const showDate = () => {
    if (!date.value) return;
    const p = date.value.split("-");
    shown.value = +p[2] + " " + BULAN[+p[1] - 1] + " " + p[0];
  };
  const endMin = (o) => {
    const m = /-\s*(\d{2}):(\d{2})\s*$/.exec(o.value);
    return m ? +m[1] * 60 + +m[2] : 0;
  };
  function paint() {
    const now = new Date(),
      nowMin = now.getHours() * 60 + now.getMinutes(),
      isToday = date.value === today();
    let first = null;
    [...slot.options].forEach((o) => {
      const full = total !== null && (taken[o.value] || 0) >= total,
        past = isToday && endMin(o) <= nowMin;
      o.disabled = full || past;
      if (!o.dataset.label) o.dataset.label = o.textContent;
      o.textContent = o.dataset.label + (full ? " (penuh)" : "");
      if (!o.disabled && first === null) first = o;
    });
    const cur = slot.selectedOptions[0];
    if (!cur || cur.disabled) {
      const next =
        [...slot.options]
          .slice(slot.selectedIndex + 1)
          .find((o) => !o.disabled) || first;
      slot.value = next ? next.value : "";
    }
    btn.disabled = !slot.value;
    box.textContent =
      total === null || !slot.value
        ? "-/" + (total === null ? "" : total)
        : Math.max(0, total - (taken[slot.value] || 0)) + "/" + total;
  }
  async function load() {
    if (!svc.value || !date.value) return;
    try {
      const r = await fetch(
        f.dataset.endpoint +
          "&service_id=" +
          encodeURIComponent(svc.value) +
          "&date=" +
          encodeURIComponent(date.value),
        { credentials: "same-origin", headers: { Accept: "application/json" } },
      );
      if (!r.ok) return;
      const j = await r.json();
      total = j.total;
      taken = j.taken || {};
      paint();
    } catch (e) {}
  }
  f.querySelector(".datebox").addEventListener("click", () => {
    try {
      date.showPicker();
    } catch (e) {}
  });
  date.addEventListener("change", () => {
    if (date.value < today()) date.value = today();
    showDate();
    paint();
    load();
  });
  svc.addEventListener("change", () => {
    total = null;
    taken = {};
    paint();
    load();
  });
  slot.addEventListener("change", paint);
  showDate();
  paint();
  load();
  setInterval(
    load,
    5000,
  ); /* kuota ikut berkurang saat ada yang mengambil antrian */
  setInterval(
    paint,
    30000,
  ); /* jam yang sudah lewat otomatis tidak bisa dipilih */
})();
