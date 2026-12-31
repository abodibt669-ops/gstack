// js/opening.js — the opening at the top of the home page.
//
// A floodlit court at night stands in front of the name. Scrolling flies the
// camera down to the ball, which drops through the court onto a clock made of
// twelve courts whose hands run from 7 to 10 PM ("Your time."), then down to
// your own lit court ("Your court.") and on to Wagti's real courts below, each
// a real link to its booking page (opened first in a viewer you turn by
// finger). The camera move is pictures (js/opening/scene.js), one set per
// sport, chosen with the sport buttons.
//
// Every word comes from the page (translated on the server). With motion
// reduced, or no scripts, the opening stays "flat": still pictures, and the
// court links work as plain links.
(() => {
  "use strict";
  const op = document.getElementById("op");
  if (!op || typeof startScene !== "function" || typeof Courts !== "object") return;
  const $ = (id) => document.getElementById(id);
  let frames = null;
  try { frames = op.dataset.frames ? JSON.parse(op.dataset.frames) : null; } catch { frames = null; }
  if (!frames || !frames.sports || !frames.sports.Football) return;   // no pictures: the stills in the markup
  Courts.v = frames.v;
  const trip = $("op-trip"), stage = $("op-stage"), courts = $("op-courts"), grid = $("op-grid"), dlg = $("op-dlg");
  const header = document.querySelector(".site-header"), fill = op.querySelector("#op-prog i"), time = $("op-time");
  const calm = window.matchMedia("(prefers-reduced-motion: reduce)");
  const ar = document.documentElement.lang === "ar";
  let sport = "Football", only = "", world = null, viewer = null;
  const flat = () => op.classList.contains("flat");
  const wide = () => stage.clientWidth > stage.clientHeight;
  op.classList.add("op-js");

  // ---- the stills and the masts in front of the name follow the sport ----
  function dress() {
    const k = wide() ? "w" : "p";
    $("op-front").src = Courts.url(`front-${sport}-${k}.webp`);
    $("op-poster").src = Courts.url(`${sport}/${k}/000.webp`);
    const still = { ball: `${sport}/c/close-${k}.webp`, clock: `${sport}/c/still-${k}.webp`, end: `${sport}/${k}/111.webp` };
    for (const m of op.querySelectorAll("[data-still]")) m.src = Courts.url(still[m.dataset.still]);
    for (const s of op.querySelectorAll(".op-stage source, .op-stills source")) s.remove();   // the script picks the shape now
    op.style.setProperty("--light", Courts.list[sport].light);
  }
  function showOnly() {
    for (const card of grid.querySelectorAll(".op-card")) card.hidden = !!only && card.dataset.sport !== only;
    for (const b of $("op-filter").children) b.setAttribute("aria-pressed", String(b.dataset.sport === only));
  }

  // ---- scroll -> camera move ----
  // cap0 the sports, cap1 "Your time." and the clock's hour, cap2 "Your court.", cap3 the button
  const caps = [[-1, 0.045], [0.485, 0.645], [0.835, 0.925], [0.945, 2]].map((r, i) => ({ r, el: $("op-cap" + i), on: null }));
  const word = $("op-word"), front = $("op-front");
  let seen = "";
  function overlay(p, hour) {
    for (const c of caps) {
      const [a, b] = c.r, o = Math.max(0, Math.min(1, (p - a) / 0.02, (b - p) / 0.02));
      if (o !== c.on) { c.on = o; c.el.style.opacity = o; c.el.style.visibility = o > 0.02 ? "visible" : "hidden"; }
    }
    if (fill) fill.style.transform = `scaleY(${p})`;
    // The hour the clock's hands show, to five minutes: 7:00 PM ... 10:00 PM.
    const m = Math.round(hour * 12) * 5, s = `${Math.floor(m / 60)}:${String(m % 60).padStart(2, "0")}`;
    if (time && s !== seen) { seen = s; time.textContent = ar ? `${time.dataset.pm} ${s}` : `${s} ${time.dataset.pm}`; }
    // The name lifts away before the camera starts to move.
    const w = Math.max(0, 1 - p / 0.032);
    word.style.opacity = w; word.style.transform = `translateY(${(1 - w) * -36}px)`;
    front.style.opacity = p > 0.034 ? 0 : 1;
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
    if (!world) world = startScene(stage);                // with the stills, just for the viewer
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
    overlay(0, 7);
  };
  dress();
  let shape = wide();
  addEventListener("resize", () => { if (wide() !== shape) { shape = wide(); dress(); } });
  if (calm.matches) return;                       // stills, as in the markup
  op.classList.remove("flat");
  caps[0].el.style.opacity = 1; caps[0].el.style.visibility = "visible";
  world = startScene(stage, {
    onFrame: (p, hour) => { if (!viewer) overlay(p, hour); },
    onReady: () => world?.canvas.classList.add("on"), onLost: goFlat,
  });
  world.setSport(sport, true);
  onScroll(true);
})();
