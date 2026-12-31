// js/opening/frames.js — the opening's camera move, as pictures.
//
// The owner's opening is a filmed-looking camera move rendered once per sport
// and stored as 81 pictures; the scroll moves through them, so it looks the
// same on every phone and costs little battery. Each court also has 48
// pictures from all round, turned by finger in the court viewer.
//
//   img/opening/frames/<sport>/phone/000.webp ... 080.webp   tall screens
//   img/opening/frames/<sport>/wide/000.webp  ... 080.webp   wide screens
//   img/opening/frames/<sport>/turn/000.webp  ... 047.webp   the viewer
//
// The server counts them (includes/opening_frames.php) and puts the counts and
// a version on the page; the version is on every address, so the pictures are
// cached for a year (img/opening/frames/.htaccess) and still change the day new
// ones land. Every picture is a plain same-site image: nothing else is fetched,
// so the Content-Security-Policy stays as it is.
//
// Only the sport on screen is downloaded: its first picture at once, then a
// rough pass over the whole move (every 4th), then the ones between. Changing
// sport cross-fades to the new court and drops what the old one still had on
// its way, so one sport is in memory at a time.
//
// startFrames(stage, { data, onFrame, onReady, onLost }) returns
// { canvas, setSport, setProgress, wake, view, unview, ... }.
function startFrames(stage, opt) {
  "use strict";
  opt = opt || {};
  const D = opt.data, HOLD = [0.055, 0.93], KEY = 2;   // the film runs between these two points of the scroll
  const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x));
  const canvas = document.createElement("canvas"), g = canvas.getContext("2d", { alpha: false });
  canvas.setAttribute("aria-hidden", "true");
  stage.prepend(canvas);

  // ---- pictures ----
  const ORDER = [(i) => i === 0, (i) => i % 4 === 0, (i) => i % 4 === 2, (i) => i % 2 === 1];
  const reels = {};
  const formOf = () => (stage.clientWidth > stage.clientHeight ? "wide" : "phone");
  const url = (sport, form, i) => `img/opening/frames/${sport.toLowerCase()}/${form}/${String(i).padStart(3, "0")}.webp?v=${D.v}`;
  function reel(sport, form) {
    const id = `${sport}/${form}`;
    if (!reels[id]) {
      const n = D.sports[sport]?.[form] || 0;
      reels[id] = { id, sport, form, n, pics: Array.from({ length: n }, () => new Image()), started: false, live: true, first: null };
    }
    return reels[id];
  }
  function fetchReel(r, onFirst) {
    if (r.started) return;
    r.started = true;
    const queue = [], seen = new Set();
    for (const inPass of (r.form === "turn" ? [(i) => i % 2 === 0, (i) => i % 2 === 1] : ORDER))
      for (let i = 0; i < r.n; i++) if (inPass(i) && !seen.has(i)) { seen.add(i); queue.push(i); }
    let busy = 0;
    const next = () => {
      while (r.live && busy < 6 && queue.length) {
        const i = queue.shift(), m = r.pics[i];
        busy++; m.decoding = "async";
        m.onload = () => { busy--; if (!r.live) return; m.ready = true; if (i === queue0) onFirst?.(true); dirty = true; wakeUp(); next(); };
        m.onerror = () => { busy--; if (!r.live) return; if (i === queue0) onFirst?.(false); next(); };
        m.src = url(r.sport, r.form, i);
      }
    };
    const queue0 = queue[0];
    next();
    r.stop = () => { r.live = false; queue.length = 0; for (const m of r.pics) if (!m.ready) m.removeAttribute("src"); };
  }
  function drop(r) { r.stop?.(); delete reels[r.id]; }
  function near(r, f) {                                   // the closest picture that has arrived
    const i = Math.round(f);
    for (let d = 0; d < r.n; d++) { if (r.pics[i - d]?.ready) return i - d; if (r.pics[i + d]?.ready) return i + d; }
    return -1;
  }

  // ---- drawing ----
  let sport = null, old = null, fade = 1, target = 0, shown = 0, idle = 0, viewing = null, awake = true, dirty = true, raf = 0, last = 0, told = false;
  const box = () => (viewing ? viewing.el : stage);
  const filmFrame = (p, n) => clamp((p - HOLD[0]) / (HOLD[1] - HOLD[0])) * (n - 1);
  function size() {
    const b = box(), dpr = Math.min(devicePixelRatio || 1, 2);
    canvas.width = Math.max(1, Math.round(b.clientWidth * dpr)); canvas.height = Math.max(1, Math.round(b.clientHeight * dpr)); dirty = true;
  }
  function paint(r, f, alpha) {
    if (!r) return false;
    const i = near(r, f); if (i < 0) return false;
    const m = r.pics[i], W = canvas.width, H = canvas.height, s = Math.max(W / m.naturalWidth, H / m.naturalHeight), w = m.naturalWidth * s, h = m.naturalHeight * s;
    g.globalAlpha = alpha; g.drawImage(m, (W - w) / 2, (H - h) / 2, w, h); g.globalAlpha = 1;
    return true;
  }
  function frame(now) {
    raf = 0;
    const dt = Math.min(80, now - last || 16); last = now;
    let more = false;
    if (viewing) {
      const r = viewing.reel;
      if (!viewing.held) { viewing.a += dt * 0.0045; more = true; }
      if (r.n) { const a = ((viewing.a % r.n) + r.n) % r.n; paint(r, Math.floor(a) % r.n, 1); }
    } else if (sport) {
      const cur = reel(sport, formOf());
      // Ease after the finger; once it rests, settle on the nearest fully rendered view.
      let goal = filmFrame(target, cur.n || 81);
      idle = Math.abs(goal - shown) < 1.2 ? idle + dt : 0;
      if (idle > 140) goal = Math.round(goal / KEY) * KEY;
      const step = (goal - shown) * (1 - Math.exp(-dt / (idle > 140 ? 170 : 75)));
      if (Math.abs(goal - shown) > 0.02) { shown += step; more = true; } else shown = goal;
      if (idle <= 140) more = true;
      if (fade < 1) { if (near(cur, shown) >= 0) fade = Math.min(1, fade + dt / 520); more = true; }   // wait for the new court's first picture
      const ok = fade < 1 && old ? (paint(old, shown, 1), paint(cur, shown, fade * fade * (3 - 2 * fade))) : paint(cur, shown, 1);
      if (!ok && old) paint(old, shown, 1);
      if (ok && fade >= 1 && old) { drop(old); old = null; }
    }
    dirty = false;
    opt.onFrame?.(target);
    if (awake && more) wakeUp();
  }
  function wakeUp() { if (awake && !raf) raf = requestAnimationFrame(frame); }

  function setSport(name, instant) {
    if (!D.sports[name]) return;
    const form = formOf();
    if (name === sport && reels[`${name}/${form}`]) return;
    if (old) drop(old);
    old = sport ? reel(sport, form) : null;
    sport = name;
    fetchReel(reel(name, form), (ok) => {
      if (told) return;
      told = true;
      if (ok) opt.onReady?.(); else opt.onLost?.();      // no first picture: the stills instead
    });
    fade = instant || !old ? 1 : 0;
    if (fade === 1 && old) { drop(old); old = null; }
    dirty = true; wakeUp();
  }

  let was = formOf();
  new ResizeObserver(() => {
    size();
    if (!viewing && sport && formOf() !== was) { const before = reels[`${sport}/${was}`]; was = formOf(); fetchReel(reel(sport, was)); if (before) drop(before); }
    wakeUp();
  }).observe(stage);
  size();

  return {
    canvas, setSport, get sport() { return sport; },
    wake(on) { awake = on; if (on) { last = 0; wakeUp(); } },
    setProgress(p, jump) { target = clamp(p); idle = 0; if (jump && sport) shown = filmFrame(target, reel(sport, formOf()).n || 81); wakeUp(); },
    // One court, turned by finger, inside another element.
    view(el, name) {
      const r = reel(name, "turn");
      viewing = { el, reel: r, a: 3, held: false }; el.appendChild(canvas); size(); fetchReel(r); awake = true; wakeUp();
      const v = viewing; let s = null;
      canvas.onpointerdown = (e) => { s = [e.clientX, v.a]; v.held = true; canvas.setPointerCapture(e.pointerId); };
      canvas.onpointermove = (e) => { if (s) { v.a = s[1] + (e.clientX - s[0]) * 0.11; wakeUp(); } };
      canvas.onpointerup = canvas.onpointercancel = () => { s = null; };
      return { nudge(d) { v.held = true; v.a += d * 8; wakeUp(); } };
    },
    unview() {
      if (viewing) drop(viewing.reel);                  // the ring is only kept while it is open
      viewing = null; canvas.onpointerdown = canvas.onpointermove = canvas.onpointerup = canvas.onpointercancel = null;
      stage.prepend(canvas); size(); wakeUp();
    },
    stop() { awake = false; if (raf) cancelAnimationFrame(raf); raf = 0; for (const k in reels) drop(reels[k]); old = null; canvas.remove(); },
  };
}
