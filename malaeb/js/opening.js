// js/opening.js — the 3D opening at the top of the home page.
//
// The journey itself is drawn by js/opening/scene.js (three.js, loaded from
// js/vendor/ only when it will run) over the court surfaces painted by
// js/opening/courts.js. This file ties it to the page: the scroll drives the
// camera, the captions come and go along the way, the sport picker changes
// the court and its light, and the courts below are Wagti's real courts, each
// a real link to its booking page (opened first in a small 3D viewer).
//
// Once pre-rendered pictures are on the server (img/opening/frames/, listed in
// the page's data-frames), they play instead of the live 3D: js/opening/frames.js,
// same handle, no three.js download.
//
// Every word comes from the page (translated on the server). With motion
// reduced, no WebGL, or no scripts, the opening stays "flat": still
// pictures, and the court links work as plain links.
(() => {
  "use strict";
  const op = document.getElementById("op");
  if (!op || typeof Courts === "undefined" || typeof startScene === "undefined") return;
  const $ = (id) => document.getElementById(id);
  const ar = document.documentElement.lang === "ar";
  const trip = $("op-trip"), stage = $("op-stage"), courts = $("op-courts"), grid = $("op-grid"), dlg = $("op-dlg");
  const header = document.querySelector(".site-header");
  const fill = op.querySelector(".op-prog i");
  const calm = window.matchMedia("(prefers-reduced-motion: reduce)");
  let sport = "Football", only = "", world = null, viewer = null, seen = "";
  let frames = null;
  try { frames = op.dataset.frames ? JSON.parse(op.dataset.frames) : null; } catch { frames = null; }
  const pictures = !!(frames && frames.sports && frames.sports[sport] && typeof startFrames === "function");
  const flat = () => op.classList.contains("flat");

  // ---- court pictures on the cards (painted, then turned on their side) ----
  const pics = {};
  const picture = (name) => {
    const s = pics[name] ||= Courts.paint(name, 22), c = document.createElement("canvas");
    c.width = s.height; c.height = s.width;
    const g = c.getContext("2d"); g.translate(0, c.height); g.rotate(-Math.PI / 2); g.drawImage(s, 0, 0);
    return c;
  };
  for (const card of grid.querySelectorAll(".op-card")) {
    if (Courts.list[card.dataset.sport]) card.querySelector(".op-pic").append(picture(card.dataset.sport));
  }
  function showOnly() {
    for (const card of grid.querySelectorAll(".op-card")) card.hidden = !!only && card.dataset.sport !== only;
    for (const b of $("op-filter").children) b.setAttribute("aria-pressed", String(b.dataset.sport === only));
  }

  // ---- scroll -> journey ----
  const caps = [[-1, 0.075], [0.41, 0.565], [0.775, 0.9], [0.925, 2]].map((r, i) => ({ r, el: $("op-cap" + i), on: null }));
  function overlay(p, hour) {
    for (const c of caps) {
      const [a, b] = c.r, o = Math.max(0, Math.min(1, (p - a) / 0.02, (b - p) / 0.02));
      if (o !== c.on) { c.on = o; c.el.style.opacity = o; c.el.style.visibility = o > 0.02 ? "visible" : "hidden"; }
    }
    fill.style.transform = `scaleY(${p.toFixed(4)})`;
    const m = Math.round(hour * 12) * 5, s = `${Math.floor(m / 60)}:${String(m % 60).padStart(2, "0")}`;
    if (s !== seen) { seen = s; $("op-time").textContent = ar ? `${op.dataset.evening} ${s}` : `${s} ${op.dataset.evening}`; }
  }
  const progress = () => {
    const top = trip.getBoundingClientRect().top;
    return Math.min(1, Math.max(0, -top / Math.max(1, trip.offsetHeight - stage.offsetHeight)));
  };
  function onScroll(jump) {
    const top = courts.getBoundingClientRect().top;
    // The site's header sits on the night scene until the courts reach it.
    if (header) header.classList.toggle("on-dark", !flat() && top > 70);
    if (world && !flat()) { world.setProgress(progress(), jump === true); if (!viewer) world.wake(top > 0 && !document.hidden); }
  }
  addEventListener("scroll", onScroll, { passive: true });
  addEventListener("resize", () => onScroll());
  document.addEventListener("visibilitychange", () => onScroll());
  const toCourts = (e) => {
    e.preventDefault();
    courts.scrollIntoView({ behavior: "auto" }); courts.focus({ preventScroll: true }); onScroll(true);
  };
  $("op-book").addEventListener("click", toCourts);
  op.querySelector(".op-skip").addEventListener("click", toCourts);

  // ---- choosing a sport: the court, its light, and the cards below ----
  $("op-sports").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-sport]"); if (!b) return;
    sport = only = b.dataset.sport;
    for (const x of $("op-sports").children) x.setAttribute("aria-pressed", String(x === b));
    op.style.setProperty("--light", Courts.list[sport].light);
    if (world) world.setSport(sport);
    showOnly();
  });
  $("op-filter").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-sport]"); if (!b) return;
    only = b.dataset.sport; showOnly();
  });

  // ---- one court, turned by hand, then its real booking page ----
  grid.addEventListener("click", (e) => {
    const card = e.target.closest("a.op-card");
    if (!card || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || !dlg.showModal) return;   // plain link otherwise
    e.preventDefault();
    $("op-dname").textContent = card.dataset.name;
    $("op-dloc").textContent = card.dataset.loc;
    $("op-dprice").textContent = card.dataset.price;
    $("op-dbook").href = card.getAttribute("href");
    dlg.showModal(); dlg.scrollTop = 0;
    if (world) { viewer = world.view($("op-view"), card.dataset.sport); $("op-hint").hidden = false; }
    else {
      $("op-hint").hidden = true;
      const d = document.createElement("div"); d.className = "op-pic op-flatpic"; d.dataset.sport = card.dataset.sport;
      d.append(picture(card.dataset.sport)); $("op-view").append(d);
    }
  });
  $("op-close").addEventListener("click", () => dlg.close());
  dlg.addEventListener("click", (e) => { if (e.target === dlg) dlg.close(); });
  dlg.addEventListener("close", () => {
    $("op-view").querySelector(".op-flatpic")?.remove();
    if (viewer) { viewer = null; world.unview(); world.setSport(sport, true); onScroll(true); }
  });
  dlg.addEventListener("keydown", (e) => {
    const d = { ArrowLeft: -0.2, ArrowRight: 0.2 }[e.key];
    if (d && viewer) viewer.nudge(d);
  });

  // ---- start ----
  const font = (px) => (ar ? `900 ${px}px Cairo, sans-serif` : `400 ${px}px Anton, Impact, sans-serif`);
  function sign() { if (world) { world.setWord(op.dataset.word, font(420)); world.setBoards(op.dataset.word, font(82)); } }
  const goFlat = () => {
    op.classList.add("flat");
    if (header) header.classList.remove("on-dark");
    if (world) { world.wake(false); world.canvas.remove(); world = null; }
    if (dlg.open) dlg.close();
  };
  const load = (src) => new Promise((ok, no) => {
    const s = document.createElement("script"); s.src = src; s.onload = ok; s.onerror = no; document.head.append(s);
  });
  if (calm.matches) return;                       // stills, as in the markup
  op.classList.remove("flat");
  caps[0].el.style.opacity = 1; caps[0].el.style.visibility = "visible";
  onScroll();
  (async () => {
    try {
      if (pictures) {
        // The poster stays until the first picture is in, then the canvas fades over it.
        world = startFrames(stage, { data: frames, onFrame: (p, h) => overlay(p, h), onReady: () => world?.canvas.classList.add("on"), onLost: goFlat });
        world.setSport(sport, true); onScroll(true);
        return;
      }
      if (typeof THREE === "undefined") await load("js/vendor/three.min.js");
      await Promise.race([
        Promise.all([document.fonts.load("900 100px Cairo", "وقتي"), document.fonts.load("400 100px Anton", "WAGTI 12")]),
        new Promise((r) => setTimeout(r, 2500)),
      ]);
      world = startScene(stage, { onFrame: (p, h) => overlay(p, h), onLost: goFlat });
      world.setSport(sport, true); sign(); world.warm(); onScroll(true);
      requestAnimationFrame(() => requestAnimationFrame(() => { if (world) world.canvas.classList.add("on"); }));
    } catch (err) {
      console.warn("3D is off:", err);
      goFlat();
    }
  })();
})();
