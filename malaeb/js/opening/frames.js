// js/opening/frames.js — the opening as pre-rendered pictures.
//
// Instead of drawing the journey live (scene.js + three.js), this plays a set
// of still pictures moved by the scroll, one set per sport, with a phone set
// (portrait) and a computer set (wide), plus a "turn" set per court that the
// visitor spins with a finger in the court viewer.
//
// The pictures live in img/opening/frames/<sport>/<phone|wide|turn>/000.webp,
// 001.webp ... The server counts them (includes/opening_frames.php) and puts
// the counts and a version on the page; the version goes on every address, so
// the pictures can be cached for a year and still change the day new ones land.
//
// Only the sport on screen is downloaded, coarse to fine (every 16th picture
// first, then the ones between), so the scroll works from the first second and
// sharpens as the rest arrive. Changing sport drops what was still on its way.
//
// startFrames(stage, { data, onFrame, onReady, onLost }) returns the same handle as
// startScene, so js/opening.js drives either one the same way.
function startFrames(stage, opt) {
  "use strict";
  const D = opt.data, base = "img/opening/frames/";
  const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x));
  const ease = (t) => t * t * (3 - 2 * t);
  const url = (s, f, i) => `${base}${s.toLowerCase()}/${f}/${String(i).padStart(3, "0")}.webp?v=${D.v}`;
  const formFor = (el) => (el.clientHeight > el.clientWidth ? "phone" : "wide");

  const canvas = document.createElement("canvas");
  canvas.setAttribute("aria-hidden", "true");
  stage.appendChild(canvas);
  const g = canvas.getContext("2d");

  // ---- one set of pictures, loading ----
  function order(n) {                             // 0, last, every 16th, every 8th ... every one
    const out = [0, n - 1], seen = new Set(out);
    for (let step = 16; step >= 1; step >>= 1) for (let i = 0; i < n; i += step) if (!seen.has(i)) { seen.add(i); out.push(i); }
    return out.filter((i) => i >= 0 && i < n);
  }
  function load(sport, form, onFirst) {
    const n = D.sports[sport]?.[form] || 0, set = { sport, form, n, img: new Array(n), ready: new Uint8Array(n), live: true };
    const queue = order(n);
    let busy = 0, first = true;
    const next = () => {
      while (set.live && busy < 4 && queue.length) {
        const i = queue.shift(), im = new Image();
        busy++; im.decoding = "async";
        im.onload = () => { busy--; if (!set.live) return; set.img[i] = im; set.ready[i] = 1; if (first) { first = false; onFirst?.(true); } paint(); next(); };
        im.onerror = () => { busy--; if (first && i === 0) { first = false; onFirst?.(false); } next(); };
        im.src = url(sport, form, i);
      }
    };
    next();
    set.stop = () => { set.live = false; queue.length = 0; };
    return set;
  }
  // The nearest picture that has arrived.
  function pick(set, x) {
    if (!set || !set.n) return null;
    const want = clamp(Math.round(x), 0, set.n - 1);
    for (let d = 0; d < set.n; d++) {
      if (set.ready[want - d]) return set.img[want - d];
      if (set.ready[want + d]) return set.img[want + d];
    }
    return null;
  }

  // ---- drawing (cover-fit, only when something changed) ----
  let sport = "Football", journey = null, turn = null, viewing = null, target = 0, shown = 0, raf = 0, awake = true, still = false, lastDrawn = null;
  function size() {
    const box = viewing ? viewing.el : stage, r = Math.min(window.devicePixelRatio || 1, 2);
    const w = Math.max(1, Math.round((box.clientWidth || stage.clientWidth) * r)), h = Math.max(1, Math.round((box.clientHeight || stage.clientHeight) * r));
    if (canvas.width !== w || canvas.height !== h) { canvas.width = w; canvas.height = h; lastDrawn = null; }
  }
  function draw(im) {
    if (!im || im === lastDrawn) return;
    lastDrawn = im;
    const cw = canvas.width, ch = canvas.height, s = Math.max(cw / im.naturalWidth, ch / im.naturalHeight);
    const w = im.naturalWidth * s, h = im.naturalHeight * s;
    g.drawImage(im, (cw - w) / 2, (ch - h) / 2, w, h);
  }
  function paint() {
    if (viewing && turn.n) draw(pick(turn, ((viewing.a % 1) + 1) % 1 * turn.n));
    else if (viewing) draw(pick(journey, 0));
    else if (journey) draw(pick(journey, shown * (journey.n - 1)));
  }
  function frame(now) {
    raf = 0;
    const dt = Math.min(100, now - (frame.last || now - 16)); frame.last = now;
    shown += (target - shown) * (1 - Math.exp(-dt / 85)); if (Math.abs(target - shown) < 0.00004) shown = target;
    if (viewing && !viewing.held && !still) viewing.a += dt * 0.00003;
    paint();
    opt.onFrame?.(shown, 7 + 3 * ease(clamp((shown - 0.42) / 0.13)));
    if (awake && (shown !== target || viewing)) raf = requestAnimationFrame(frame);
  }
  const kick = () => { if (awake && !raf) { frame.last = 0; raf = requestAnimationFrame(frame); } };

  function setSport(name, jump) {
    if (!D.sports[name]) return;
    const form = formFor(stage);
    if (journey && journey.sport === name && journey.form === form) return;
    const first = !journey;
    journey?.stop();                              // what was still on its way for the last sport
    sport = name;
    // The canvas keeps the last picture until the new sport's first one is in.
    journey = load(name, form, (ok) => { if (ok) { lastDrawn = null; paint(); if (first) opt.onReady?.(); } else if (first) opt.onLost?.(); });
    if (jump) shown = target;
    kick();
  }

  let sw = stage.clientWidth, sh = stage.clientHeight;
  new ResizeObserver(() => {
    const w = stage.clientWidth, h = stage.clientHeight;
    if (w && (w !== sw || Math.abs(h - sh) > 2)) { sw = w; sh = h; size(); if (journey && journey.form !== formFor(stage)) { journey.stop(); journey = null; setSport(sport, true); } paint(); }
  }).observe(stage);
  size();

  return {
    canvas, setSport, get sport() { return sport; },
    setWord() {}, setBoards() {}, warm() {},       // the name and boards are in the pictures
    wake(on) { awake = on; if (on) kick(); },
    setProgress(p, jump) { target = clamp(p); if (jump) shown = target; kick(); },
    still(p) { still = true; target = shown = clamp(p); paint(); },
    // The court viewer: a ring of pictures around one court, turned by finger.
    view(el, name) {
      const n = D.sports[name]?.turn || 0;
      viewing = { el, a: 0, held: false }; el.appendChild(canvas); size(); lastDrawn = null;
      turn = n ? load(name, "turn") : { n: 0 };
      if (!n && journey?.sport !== name) { journey?.stop(); journey = load(name, formFor(stage)); }   // no ring: the court's first picture
      let s = null; const v = viewing;
      canvas.onpointerdown = (e) => { s = [e.clientX, v.a]; v.held = true; canvas.setPointerCapture(e.pointerId); };
      canvas.onpointermove = (e) => { if (s) { v.a = s[1] - (e.clientX - s[0]) / Math.max(200, el.clientWidth * 1.4); kick(); } };
      canvas.onpointerup = canvas.onpointercancel = () => { s = null; };
      awake = true; kick();                       // the journey may be asleep below the fold
      return { nudge(d) { v.held = true; v.a += d / (2 * Math.PI); kick(); } };
    },
    unview() {
      viewing = null; turn?.stop?.(); turn = null;
      canvas.onpointerdown = canvas.onpointermove = canvas.onpointerup = canvas.onpointercancel = null;
      stage.appendChild(canvas); size(); lastDrawn = null; paint();
    },
  };
}
