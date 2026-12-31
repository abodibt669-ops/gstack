// js/opening.js — the opening at the top of the home page.
//
// A floodlit court at night stands in front of the name. Scrolling flies the
// camera down to the ball; it goes in, the clock of twelve courts comes up at
// once with its hands at the nearest free time ("Your time."), then straight
// down to your own lit court ("Your court.") and on to Wagti's real courts
// below, each a real link to its booking page (opened first in a viewer you
// turn by finger). The camera move is pictures (js/opening/scene.js), one set
// per sport, chosen with the sport buttons.
//
// The bar at the bottom (#op-next) always shows the real nearest free time of
// the chosen sport: the server prints every sport's in <script id="next-slots">
// (next_free_slots(), includes/slots.php), null when nothing is free, and this
// asks next_slots.php again when the time shown has come, or every few
// minutes. Nothing here makes a time up. wagti.setNext({...}) puts in new ones.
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
  let sport = "Football", only = "", world = null, viewer = null, clockStill = null;
  const flat = () => op.classList.contains("flat");
  const wide = () => stage.clientWidth > stage.clientHeight;
  op.classList.add("op-js");

  // ---- the stills and the masts in front of the name follow the sport ----
  function dress() {
    const k = wide() ? "w" : "p";
    $("op-front").src = Courts.url(`front-${sport}-${k}.webp`);
    $("op-poster").src = Courts.url(`${sport}/${k}/000.webp`);
    const still = { ball: `${sport}/${k}/052.webp`, clock: `${sport}/c/${k}.webp`, end: `${sport}/${k}/111.webp` };
    for (const m of op.querySelectorAll("[data-still]")) m.src = Courts.url(still[m.dataset.still]);
    for (const s of op.querySelectorAll(".op-stage source, .op-stills source")) s.remove();   // the script picks the shape now
    op.style.setProperty("--light", Courts.list[sport].light);
  }
  function showOnly() {
    for (const card of grid.querySelectorAll(".op-card")) card.hidden = !!only && card.dataset.sport !== only;
    for (const b of $("op-filter").children) b.setAttribute("aria-pressed", String(b.dataset.sport === only));
  }

  // ---- scroll -> camera move ----
  // cap0 the sports, cap1 "Your time." and the clock's hour, cap2 "Your court."
  const caps = [[-1, 0.045], [0.365, 0.55], [0.8, 0.945]].map((r, i) => ({ r, el: $("op-cap" + i), on: null }));
  const word = $("op-word"), front = $("op-front");
  let seen = "", atEnd = false;
  function overlay(p, hour) {
    for (const c of caps) {
      const [a, b] = c.r, o = Math.max(0, Math.min(1, (p - a) / 0.02, (b - p) / 0.02));
      if (o !== c.on) { c.on = o; c.el.style.opacity = o; c.el.style.visibility = o > 0.02 ? "visible" : "hidden"; }
    }
    // At the end of the move the bar says "Book your court".
    const end = p > 0.94 && courts.getBoundingClientRect().top > innerHeight * 0.4;
    if (end !== atEnd) { atEnd = end; goWord(); }
    if (fill) fill.style.transform = `scaleY(${p})`;
    // The hour the clock's hands show, to five minutes: the nearest free time.
    const s = next && p > 0 ? String(Math.round(hour * 12)) : "";
    if (time && s !== seen) { seen = s; s ? stamp(time, Math.round(hour * 12) / 12) : time.replaceChildren(); }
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
    if (atEnd && top < innerHeight * 0.6) { atEnd = false; goWord(); }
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
  op.querySelector(".op-skip").addEventListener("click", toCourts);

  // ---- choosing a sport: the court, the stills and the cards below ----
  $("op-sports").addEventListener("click", (e) => {
    const b = e.target.closest("button[data-sport]"); if (!b) return;
    sport = only = b.dataset.sport;
    for (const x of $("op-sports").children) x.setAttribute("aria-pressed", String(x === b));
    if (world && !flat()) world.setSport(sport);
    clockStill?.setSport(sport, true);
    dress(); showOnly(); setNext();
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

  // ---- the nearest free time, in the bar ----
  const bar = $("op-next"), W = bar.dataset, ZONE = W.zone || "Asia/Riyadh";
  const name = (s) => op.querySelector(`#op-sports [data-sport="${s}"]`)?.textContent.trim() || s;
  let given = null, next = null, asked = 0;
  try { given = JSON.parse($("next-slots")?.textContent || "null"); } catch { given = null; }
  // A time's day and hour on Riyadh's clock, whatever the phone's own zone is.
  const local = (at) => {
    const o = {};
    for (const x of new Intl.DateTimeFormat("en-GB", { timeZone: ZONE, year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).formatToParts(at)) o[x.type] = +x.value;
    return { day: Date.UTC(o.year, o.month - 1, o.day) / 864e5, hour: o.hour + o.minute / 60 };
  };
  // "8:00 PM" into el: the digits kept left to right inside Arabic too.
  function stamp(el, h) {
    h = (h + 24) % 24;
    const m = Math.round(h * 60) % 1440, b = document.createElement("bdi");
    b.dir = "ltr"; b.textContent = `${((Math.floor(m / 60) + 11) % 12) + 1}:${String(m % 60).padStart(2, "0")}`;
    el.replaceChildren(b, " " + (m < 720 ? W.am : W.pm));
  }
  // Tonight (from 6 PM, and until 1 AM), today, tomorrow, or the weekday.
  function dayWord(at) {
    const a = local(at), n = local(Date.now()), late = a.hour < 1 ? 1 : 0, d = a.day - late - n.day;
    return d <= 0 ? (a.hour >= 18 || late ? W.tonight : W.today) : d === 1 ? W.tomorrow
      : new Intl.DateTimeFormat(ar ? "ar" : "en", { timeZone: ZONE, weekday: "long" }).format(at - late * 72e5);
  }
  const goWord = () => {
    bar.classList.toggle("is-end", atEnd && !!next);
    $("op-nextGo").textContent = !next ? W.see : atEnd ? W.book : W.go;
  };
  function setNext(all) {
    if (all !== undefined) given = all;
    let s = given && typeof given === "object" ? given[sport] : null;
    const at = s ? Date.parse(s.start) : NaN, soon = at - Date.now() < 5 * 6e4;
    if (!(at > Date.now()) || typeof s.url !== "string" || !/^booking\.php\?/.test(s.url)) s = null;   // past, or not a booking link: nothing
    next = s;
    bar.classList.toggle("is-empty", !s);
    $("op-nextLabel").textContent = s ? `${W.near}${ar ? "، " : ", "}${name(sport)}` : name(sport);
    const t = $("op-nextTime");
    if (s) { t.replaceChildren(dayWord(at) + " "); const c = document.createElement("span"); stamp(c, local(at).hour); t.append(...c.childNodes); }
    else t.textContent = W.none;
    $("op-nextCourt").textContent = s ? (ar ? s.court : s.courtEn || s.court) || "" : "";
    bar.href = s ? s.url : "#op-courts";
    seen = null; goWord();
    const h = s ? local(at).hour || 24 : 22;           // the clock's hands at that hour
    world?.setHour?.(h); clockStill?.setHour?.(h);
    if (!s && time) time.replaceChildren();
    if (soon && Date.now() - asked > 60000) refresh();   // the time shown has come (or nearly): ask again
  }
  // The server again, for every sport. Never more than once a minute.
  function refresh() {
    asked = Date.now();
    fetch("next_slots.php", { cache: "no-store", credentials: "same-origin" })
      .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
      .then((all) => setNext(all), () => {});
  }
  bar.addEventListener("click", (e) => { if (!next) toCourts(e); });
  setInterval(() => { if (!document.hidden) { Date.now() - asked > 5 * 6e4 ? refresh() : setNext(); } }, 30000);
  asked = Date.now();
  window.wagti = { setNext: (all) => setNext(all && typeof all === "object" ? all : null) };

  // ---- start ----
  const goFlat = () => {
    op.classList.add("flat");
    if (header) header.classList.remove("on-dark");
    if (world) { world.stop(); world = null; }
    if (dlg.open) dlg.close();
    overlay(0, 7);
  };
  dress(); setNext();
  let shape = wide();
  addEventListener("resize", () => { if (wide() !== shape) { shape = wide(); dress(); } });
  if (calm.matches) {                              // stills, as in the markup, and the clock at the right hour
    clockStill = startScene($("op-stillClock"), { still: 0.535 });
    clockStill.setSport(sport, true); setNext();
    return;
  }
  op.classList.remove("flat");
  caps[0].el.style.opacity = 1; caps[0].el.style.visibility = "visible";
  world = startScene(stage, {
    onFrame: (p, hour) => { if (!viewer) overlay(p, hour); },
    onReady: () => world?.canvas.classList.add("on"), onLost: goFlat,
  });
  world.setSport(sport, true);
  setNext();
  onScroll(true);
})();
