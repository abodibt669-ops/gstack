// js/opening.js — the opening at the top of the home page.
//
// A floodlit court at night stands in front of the name; scrolling flies the
// camera down to the ball and up again over the pitch, then on to Wagti's real
// courts below, each a real link to its booking page (opened first in a viewer
// you turn by finger). The camera move is pictures (js/opening/frames.js), one
// set per sport, chosen with the sport buttons.
//
// Every word comes from the page (translated on the server). With motion
// reduced, or no scripts, the opening stays "flat": still pictures, and the
// court links work as plain links.
(() => {
  "use strict";
  const op = document.getElementById("op");
  if (!op || typeof startFrames !== "function") return;
  const $ = (id) => document.getElementById(id);
  let frames = null;
  try { frames = op.dataset.frames ? JSON.parse(op.dataset.frames) : null; } catch { frames = null; }
  if (!frames || !frames.sports || !frames.sports.Football) return;   // no pictures: the stills in the markup
  const trip = $("op-trip"), stage = $("op-stage"), courts = $("op-courts"), grid = $("op-grid"), dlg = $("op-dlg");
  const header = document.querySelector(".site-header");
  const calm = window.matchMedia("(prefers-reduced-motion: reduce)");
  let sport = "Football", only = "", world = null, viewer = null;
  const flat = () => op.classList.contains("flat");
  const wide = () => stage.clientWidth > stage.clientHeight;
  op.classList.add("op-js");

  // ---- the stills and the masts in front of the name follow the sport ----
  const pic = (path) => `img/opening/frames/${sport.toLowerCase()}/${path}?v=${frames.v}`;
  function dress() {
    const f = wide() ? "wide" : "phone";
    $("op-front").src = pic(`front-${f}.webp`);
    $("op-poster").src = pic(`${f}/000.webp`);
    for (const m of op.querySelectorAll("[data-still]")) m.src = pic(`${f}/${m.dataset.still}.webp`);
    for (const s of op.querySelectorAll(".op-stage source, .op-stills source")) s.remove();   // the script picks the shape now
  }
  function showOnly() {
    for (const card of grid.querySelectorAll(".op-card")) card.hidden = !!only && card.dataset.sport !== only;
    for (const b of $("op-filter").children) b.setAttribute("aria-pressed", String(b.dataset.sport === only));
  }

  // ---- scroll -> camera move ----
  const caps = [[-1, 0.06], [0.87, 2]].map((r, i) => ({ r, el: $("op-cap" + i), on: null }));
  const word = $("op-word"), front = $("op-front");
  function overlay(p) {
    for (const c of caps) {
      const [a, b] = c.r, o = Math.max(0, Math.min(1, (p - a) / 0.03, (b - p) / 0.03));
      if (o !== c.on) { c.on = o; c.el.style.opacity = o; c.el.style.visibility = o > 0.02 ? "visible" : "hidden"; }
    }
    // The name lifts away before the camera starts to move.
    const w = Math.max(0, 1 - p / 0.045);
    word.style.opacity = w; word.style.transform = `translateY(${(1 - w) * -36}px)`;
    front.style.opacity = p > 0.05 ? 0 : 1;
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

  // ---- choosing a sport: the court, the stills and the cards below ----
  $("op-sports").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-sport]"); if (!b) return;
    sport = only = b.dataset.sport;
    for (const x of $("op-sports").children) x.setAttribute("aria-pressed", String(x === b));
    if (world && !flat()) world.setSport(sport);
    dress(); showOnly();
  });
  $("op-filter").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-sport]"); if (!b) return;
    only = b.dataset.sport; showOnly();
  });

  // ---- one court, turned by finger, then its real booking page ----
  grid.addEventListener("click", (e) => {
    const card = e.target.closest("a.op-card");
    if (!card || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || !dlg.showModal) return;   // plain link otherwise
    e.preventDefault();
    $("op-dname").textContent = card.dataset.name;
    $("op-dloc").textContent = card.dataset.loc;
    $("op-dprice").textContent = card.dataset.price;
    $("op-dbook").href = card.getAttribute("href");
    $("op-view").dataset.sport = card.dataset.sport;      // its still shows until the ring arrives
    dlg.showModal(); dlg.scrollTop = 0;
    if (!world) world = startFrames(stage, { data: frames });   // with the stills, just for the viewer
    viewer = world.view($("op-view"), card.dataset.sport); $("op-hint").hidden = false;
  });
  $("op-close").addEventListener("click", () => dlg.close());
  dlg.addEventListener("click", (e) => { if (e.target === dlg) dlg.close(); });
  dlg.addEventListener("close", () => {
    if (!viewer) return;
    viewer = null; world.unview();
    if (flat()) { world.stop(); world = null; } else onScroll(true);
  });
  dlg.addEventListener("keydown", (e) => {
    const d = { ArrowLeft: -0.2, ArrowRight: 0.2 }[e.key];
    if (d && viewer) viewer.nudge(d);
  });

  // ---- start ----
  const goFlat = () => {
    op.classList.add("flat");
    if (header) header.classList.remove("on-dark");
    if (world) { world.stop(); world = null; }
    if (dlg.open) dlg.close();
    overlay(0);
  };
  dress();
  let shape = wide();
  addEventListener("resize", () => { if (wide() !== shape) { shape = wide(); dress(); } });
  if (calm.matches) return;                       // stills, as in the markup
  op.classList.remove("flat");
  caps[0].el.style.opacity = 1; caps[0].el.style.visibility = "visible";
  world = startFrames(stage, {
    data: frames, onFrame: (p) => { if (!viewer) overlay(p); },
    onReady: () => world?.canvas.classList.add("on"), onLost: goFlat,
  });
  world.setSport(sport, true);
  onScroll(true);
})();
