// js/opening/scene.js — the opening's camera move, as pictures.
//
// The owner's opening is a filmed-looking camera move, rendered once for each
// sport and stored as 112 pictures. Scrolling moves through them; nothing is
// drawn in 3D on the phone, so it looks the same everywhere and costs little
// battery. Every picture is its own same-site file (img/opening/film/, see
// includes/opening_frames.php), so the Content-Security-Policy stays as it is.
//   <Sport>/p/  tall screens      <Sport>/w/  wide screens
//   <Sport>/t/  the same court from all round, turned by hand
//   <Sport>/c/  the clock of twelve courts, seen straight from above
// Pictures 0-52 go down to the ball, 53-64 up over the court, 65-76 through the
// opening in it (see-through, the clock lies below), 77-111 down to your court.
// The clock's hands, the ball and the light rings are drawn live between them.
//
// Only the sport on screen is downloaded: its first picture at once, then a
// rough pass over the whole move (every 4th), the clock, and the ones between.
// Changing sport cross-fades to the new court and drops what the old one still
// had on its way, so one sport is in memory at a time.
//
// startScene(stage, { onFrame(progress, hour), onReady, onLost }) returns
// { canvas, setSport, setProgress, wake, view, unview, stop, ... }.
function startScene(stage, opt) {
  "use strict";
  opt = opt || {};
  const FRAMES = 112, TURNS = 48, PI = Math.PI, TAN = Math.tan(21 * PI / 180);
  // where the scroll (0 to 1) meets the film
  const CUTS = [[0.035, 0], [0.24, 52], [0.31, 64], [0.39, 76]], LAND = [[0.72, 77], [0.97, 111]];
  const REAL = [...Array(FRAMES).keys()].filter((i) => i <= 36 ? i % 4 === 0 : i < 43 ? i % 2 === 0 : i <= 52 || (i >= 64 && i <= 77) ? true : i < 64 ? i % 2 === 0 : i < 91 ? (i - 77) % 3 === 0 : i < 98 ? i % 2 === 1 : i === 111 || i % 2 === 0);
  const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x)), lerp = (a, b, t) => a + (b - a) * t;
  const ss = (x, a, b) => { const t = clamp((x - a) / (b - a)); return t * t * (3 - 2 * t); };
  const line = (keys, x, i = 0, o = 1) => { let k = 1; while (k < keys.length - 1 && x > keys[k][i]) k++; const A = keys[k - 1], B = keys[k]; return lerp(A[o], B[o], clamp((x - A[i]) / (B[i] - A[i]))); };
  const canvas = document.createElement("canvas"), g = canvas.getContext("2d", { alpha: false });
  canvas.setAttribute("aria-hidden", "true"); stage.prepend(canvas);

  // ---- pictures ----
  // The first picture comes by itself, so the page opens at once. The rest come
  // as a rough pass over the whole move first and then the pictures between, at
  // most six at a time.
  const PACKS = { film: [(i) => i % 4 === 0, (i) => i % 4 === 2, (i) => i % 2 === 1], t: [(i) => i % 2 === 0, (i) => i % 2 === 1] };
  const CLOCK = ["base", "h7", "h8", "h9", "h10", "near", "ball"], reels = {};
  const pad = (i) => String(i).padStart(3, "0");
  function reel(name, kind) {
    const id = `${name}/${kind}`; if (reels[id]) return reels[id];
    const n = kind === "t" ? TURNS : FRAMES;
    return reels[id] = { id, name, n, kind, clock: {}, pics: Array.from({ length: n }, () => new Image()), started: false, live: true };
  }
  const arrive = (m) => { m.ready = true; dirty = true; wakeUp(); };
  function fetchReel(r, onFirst) {
    if (r.started) return; r.started = true;
    const queue = [];
    if (r.kind === "t") { for (const inPack of PACKS.t) for (let i = 0; i < r.n; i++) if (inPack(i)) queue.push(i); }
    else {
      queue.push(0);
      PACKS.film.forEach((inPack, k) => { if (k === 1) queue.push(...CLOCK); for (let i = 1; i < r.n; i++) if (inPack(i)) queue.push(i); });
    }
    const first = queue[0]; let busy = 0;
    const next = () => {
      while (r.live && busy < 6 && queue.length) {
        const q = queue.shift(), isClock = typeof q === "string", m = isClock ? (r.clock[q] = new Image()) : r.pics[q];
        busy++; m.decoding = "async";
        m.onload = () => { busy--; if (!r.live) return; arrive(m); if (q === first) onFirst?.(true); next(); };
        m.onerror = () => { busy--; if (!r.live) return; if (q === first) onFirst?.(false); next(); };
        m.src = Courts.url(isClock ? `${r.name}/c/${q === "base" ? r.kind : q}.webp` : `${r.id}/${pad(q)}.webp`);
      }
    };
    next();
    r.stop = () => { r.live = false; queue.length = 0; for (const m of [...r.pics, ...Object.values(r.clock)]) if (!m.ready) m.removeAttribute("src"); };
  }
  function near(r, f) {                                     // the closest picture that has arrived
    const i = Math.round(f); if (i > 64 && i < 77) { for (let d = 0; d < 12; d++) for (const k of [i - d, i + d]) if (k > 64 && k < 77 && r.pics[k].ready) return k; return -1; }
    for (let d = 0; d < r.n; d++) { if (r.pics[i - d]?.ready) return i - d; if (r.pics[i + d]?.ready) return i + d; } return -1;
  }
  function drop(r) { r.stop?.(); for (const k in reels) if (reels[k] === r) delete reels[k]; }

  let sport = null, old = null, oldName = null, fade = 1, target = 0, shown = 0, idle = 0, viewing = null, awake = true, dirty = true, raf = 0, last = 0, told = false;
  const kind = () => (stage.clientWidth > stage.clientHeight ? "w" : "p");
  const box = () => (viewing ? viewing.el : stage);
  const filmFrame = (p) => (p < 0.5 ? line(CUTS, p) : line(LAND, p));
  const scrollAt = (f) => (f < 76.5 ? line(CUTS, f, 1, 0) : line(LAND, f, 1, 0));
  const hourAt = (p) => lerp(7, 10, ss(p, 0.49, 0.625));

  function size() {
    const b = box(), dpr = Math.min(devicePixelRatio || 1, 2); canvas.width = Math.round(b.clientWidth * dpr); canvas.height = Math.round(b.clientHeight * dpr); dirty = true;
  }
  function paint(r, f, alpha) {
    const i = near(r, f); if (i < 0) return false;
    const m = r.pics[i], W = canvas.width, H = canvas.height, s = Math.max(W / m.naturalWidth, H / m.naturalHeight), w = m.naturalWidth * s, h = m.naturalHeight * s;
    g.globalAlpha = alpha; g.drawImage(m, (W - w) / 2, (H - h) / 2, w, h); g.globalAlpha = 1;
    r.pics[i + 1]?.ready && r.pics[i + 1].decode?.().catch(() => {}); return true;
  }
  // ---- the clock ----
  // Everything is measured in metres on the ground, seen from straight above:
  // the courts stand on a ring of 57 m, and the ten o'clock one is yours.
  const RING = 57, MINE = 10 / 12 * 2 * PI, still = { px: 5.6 };
  function clockView(name, p) {
    const c = Courts.list[name], W = canvas.width, H = canvas.height, tall = H >= W, asp = W / H, side = tall ? W : H;
    const pic = tall ? 1560 / 720 : 720 / 1280, filmH = Math.max(H, W * pic);                 // the film covers the canvas
    const landing = c.fall[tall ? "p" : "w"], f = clamp(line(LAND, p) - 77, 0, landing.length - 1), i = Math.min(landing.length - 2, Math.floor(f));
    const end = filmH / Math.exp(lerp(Math.log(landing[i]), Math.log(landing[i + 1]), f - i));  // the scale the film lands at
    const rest = side / 162, t = clamp((p - 0.625) / 0.095), e = Math.sin(t * PI / 2) * 0.35 + t * 0.65;
    const far = rest / line([[0.3, 1.32], [0.37, 1.2], [0.47, 1], [0.625, 0.94]], p);
    const S = t > 0 ? Math.exp(lerp(Math.log(rest / 0.94), Math.log(end), e)) : far, k = t > 0 ? (1 / (rest / 0.94) - 1 / S) / (1 / (rest / 0.94) - 1 / end) : 0;
    const alt = H / S / 2 / TAN, turn = t > 0 ? lerp(0.1, 2 * PI - MINE, ss(t, 0, 1)) : 0.1 * ss(p, 0.47, 0.625);
    return { S, alt, turn, x: Math.sin(MINE) * RING * clamp(k), y: Math.cos(MINE) * RING * clamp(k), t, tall, side, asp };
  }
  let hands = null;
  function handSprites() {     // lit bars with a metal edge, drawn once
    const make = (len, w) => {
      const q = 14, pad = 5, c = document.createElement("canvas"), x = c.getContext("2d"); c.width = (w + pad * 2) * q; c.height = (len + pad * 2) * q; x.scale(q, q); x.translate(pad, pad);
      const bar = (o) => { x.beginPath(); x.roundRect(-o, -o, w + o * 2, len + o * 2, Math.min(0.5, w / 3) + o); };
      x.shadowColor = "rgba(0,0,0,.85)"; x.shadowBlur = 2.2 * q; x.shadowOffsetX = 0.7 * q; x.shadowOffsetY = 0.9 * q; x.fillStyle = "#17191a"; bar(0.14); x.fill();
      x.shadowOffsetX = x.shadowOffsetY = 0; x.shadowColor = "rgba(255,246,228,.6)"; x.shadowBlur = 2 * q; const m = x.createLinearGradient(0, 0, w, 0); m.addColorStop(0, "#8d9190"); m.addColorStop(0.16, "#d9dbd6"); m.addColorStop(0.24, "#fffdf6"); m.addColorStop(0.76, "#fffaf0"); m.addColorStop(0.86, "#c9cbc6"); m.addColorStop(1, "#6d7170"); x.fillStyle = m; bar(0); x.fill();
      x.shadowBlur = 0; x.shadowColor = "transparent"; const l = x.createLinearGradient(0, 0, 0, len); l.addColorStop(0, "rgba(255,255,255,.35)"); l.addColorStop(0.5, "rgba(255,255,255,0)"); l.addColorStop(1, "rgba(60,50,35,.35)"); x.fillStyle = l; bar(0); x.fill();
      return { c, w: c.width / q, h: c.height / q, len, pad };
    };
    return (hands = { hour: make(26, 2.2), min: make(38, 0.9) });
  }
  function drawClock(r, name, p, alpha) {
    const pics = r.clock, base = pics.base; if (!base?.ready) return false;
    const v = clockView(name, p), { S } = v, W = canvas.width, H = canvas.height, c = Courts.list[name], hour = hourAt(p), film = filmFrame(p);
    const put = (m, x, y, size, a) => { if (m?.ready && a > 0.004) { g.globalAlpha = a * alpha; g.drawImage(m, x - size / 2, -y - size / 2, size, size); } };
    g.save(); g.fillStyle = "#040506"; g.globalAlpha = alpha; g.fillRect(0, 0, W, H); g.translate(W / 2, H / 2); g.rotate(v.turn); g.scale(S, S); g.translate(-v.x, v.y);
    const bw = base.naturalWidth / still.px, bh = base.naturalHeight / still.px; g.drawImage(base, -bw / 2, -bh / 2, bw, bh);
    for (const h of [7, 8, 9, 10]) { const on = clamp(1 - Math.abs(hour - h) * 1.15), a = h / 12 * 2 * PI; put(pics["h" + h], Math.sin(a) * 49, Math.cos(a) * 49, 62, on * on * (3 - 2 * on)); }
    put(pics.near, Math.sin(MINE) * RING, Math.cos(MINE) * RING, 64, ss(S * 162 / v.side, 1.25, 2.4));
    const show = ss(p, 0.3, 0.36) * (1 - ss(p, 0.632, 0.66));
    if (show > 0.004) { const { hour: a, min: b } = hands || handSprites(); for (const [q, turn] of [[a, hour / 12], [b, hour % 1]]) { g.save(); g.rotate(turn * 2 * PI); g.globalAlpha = show * alpha; g.drawImage(q.c, -q.w / 2, -q.len - q.pad, q.w, q.h); g.restore(); } }
    g.restore();
    drawRings(v, p, c.light, alpha); drawBall(pics.ball, v, p, c, film, alpha); g.globalAlpha = 1; return true;
  }
  // Rings of light the camera falls through, each at its own height.
  function drawRings(v, p, colour, alpha) {
    const a = ss(p, 0.3, 0.34) * (1 - ss(p, 0.42, 0.49)); if (a < 0.004) return;
    const high = 162 * 1.3 * canvas.height / v.side / 2 / TAN; g.save(); g.globalCompositeOperation = "lighter"; g.translate(canvas.width / 2, canvas.height / 2);
    for (let i = 0; i < 7; i++) {
      const y = high * (1 - 0.05 * (i + 1)), d = v.alt - y; if (d < 2) continue;
      const q = v.S * v.alt / d, rad = (3.6 + (i + 1) / 8 * 26) * q; if (rad > Math.hypot(canvas.width, canvas.height)) continue;
      const w = Math.max(1, Math.min(rad * 0.014, v.side * 0.02)), near = ss(d, 2, 14);
      for (const [k, o, col] of [[16, 0.022, colour], [12, 0.03, colour], [8.5, 0.045, colour], [6, 0.06, colour], [4, 0.09, colour], [2.6, 0.14, colour], [1.3, 0.6, colour], [0.55, 0.85, "#fff"]]) { g.globalAlpha = a * o * near * alpha; g.strokeStyle = col; g.lineWidth = w * k; g.beginPath(); g.arc(0, 0, rad, 0, 2 * PI); g.stroke(); }
    }
    g.restore();
  }
  // The ball drops through the opening, settles in the middle of the clock, then rolls to your court.
  function drawBall(m, v, p, c, film, alpha) {
    if (!m?.ready || p < 0.312) return;
    const W = canvas.width, H = canvas.height, [bx, by, br] = c.ball, go = ss(p, 0.62, 0.7), tx = Math.sin(MINE) * RING + bx * Math.cos(MINE) + by * Math.sin(MINE), ty = Math.cos(MINE) * RING - bx * Math.sin(MINE) + by * Math.cos(MINE);
    const x = lerp(0, tx, go) - v.x, y = lerp(0, ty, go) - v.y, cs = Math.cos(v.turn), sn = Math.sin(v.turn), sx = W / 2 + (x * cs + y * sn) * v.S, sy = H / 2 - (y * cs - x * sn) * v.S;
    const drop = clamp((p - 0.4) / 0.085), hop = p > 0.485 && p < 0.53 ? Math.abs(Math.sin((p - 0.485) / 0.045 * PI)) * 7 * (1 - (p - 0.485) / 0.045) : 0;
    const settled = Math.exp(lerp(Math.log(5.5), Math.log(br), ss(p, 0.63, 0.715))) * v.S;
    let rad = p < 0.485 ? Math.exp(line([[0.312, Math.log(c.start * v.side)], [0.34, Math.log(0.05 * v.side)], [0.385, Math.log(0.105 * v.side)], [0.485, Math.log(settled)]], p)) : settled * (1 + hop * 0.035);
    const low = p < 0.485 ? drop ** 2 : 1, a = alpha * (1 - ss(film, 77.5, 80));
    if (low > 0.02) { g.globalAlpha = a * 0.75 * low; const s = g.createRadialGradient(sx + rad * 0.12, sy + rad * 0.2, rad * 0.5, sx + rad * 0.12, sy + rad * 0.2, rad * (1.55 + hop * 0.12)); s.addColorStop(0, "rgba(0,0,0,.95)"); s.addColorStop(1, "rgba(0,0,0,0)"); g.fillStyle = s; g.beginPath(); g.arc(sx, sy, rad * 2.6, 0, 2 * PI); g.fill(); }
    const spin = (p - 0.3) * 150 + go * 26, i = ((Math.floor(spin) % 24) + 24) % 24, box = rad * 240 / 218 * 2; g.globalAlpha = a; g.save(); g.translate(sx, sy); g.rotate(v.turn);
    g.drawImage(m, (i % 6) * 200, Math.floor(i / 6) * 200, 200, 200, -box / 2, -box / 2, box, box); g.restore();
  }
  // One moment of the journey: the film, the clock, or the clock seen through the film.
  function draw(r, name, p, alpha) {
    const f = filmFrame(p); let ok = false;
    if (p > 0.312 && p < 0.5 * (LAND[0][0] + LAND[1][0])) { const over = p < 0.5 ? 1 : ss(f, 77, 80.5); if (p < 0.5 || over < 1) ok = drawClock(r, name, p, alpha); if (p < 0.5 ? f < 75.99 : over > 0) ok = paint(r, f, alpha * over) || ok; return ok; }
    return paint(r, f, alpha);
  }
  function frame(now) {
    raf = 0; const dt = Math.min(80, now - last || 16); last = now; let more = false;
    if (viewing) {
      if (!viewing.held) { viewing.a += dt * 0.0045; more = true; }
      const r = viewing.reel, a = ((viewing.a % r.n) + r.n) % r.n; paint(r, Math.floor(a) % r.n, 1);
    } else if (sport) {                                     // (no sport yet: only the court viewer)
      // Ease after the finger; once it rests, settle on the nearest fully rendered view.
      let goal = target; idle = Math.abs(goal - shown) < 0.012 ? idle + dt : 0;
      if (idle > 140 && (goal < CUTS[3][0] || goal > LAND[0][0])) { const f = filmFrame(goal), n = REAL.reduce((a, b) => (Math.abs(b - f) < Math.abs(a - f) ? b : a)); goal = goal < CUTS[0][0] || goal > LAND[1][0] ? goal : scrollAt(n); }
      const step = (goal - shown) * (1 - Math.exp(-dt / (idle > 140 ? 170 : 75)));
      if (Math.abs(goal - shown) > 0.0001) { shown += step; more = true; } else shown = goal;
      if (idle <= 140) more = true;
      const mine = reel(sport, kind());
      if (fade < 1) { if (near(mine, filmFrame(shown)) >= 0) fade = Math.min(1, fade + dt / 520); more = true; }   // wait for the new court's first picture
      const ok = fade < 1 && old ? (draw(old, oldName, shown, 1), draw(mine, sport, shown, fade * fade * (3 - 2 * fade))) : draw(mine, sport, shown, 1);
      if (!ok && fade >= 1 && old) draw(old, oldName, shown, 1);
      if (ok && fade >= 1 && old) { drop(old); old = null; }   // one sport in memory at a time, so a phone doesn't fill up
    }
    dirty = false; opt.onFrame?.(shown, hourAt(shown));
    if (awake && more) wakeUp();
  }
  function wakeUp() { if (awake && !raf) raf = requestAnimationFrame(frame); }

  function setSport(name, instant) {
    if (!Courts.list[name]) return;
    if (name === sport && reels[`${name}/${kind()}`]) return;
    if (old) drop(old); oldName = sport; old = sport ? reel(sport, kind()) : null; sport = name; const r = reel(name, kind());
    fetchReel(r, (ok) => { if (told) return; told = true; if (ok) opt.onReady?.(); else opt.onLost?.(); });   // no first picture: the stills instead
    fade = instant || !old ? 1 : 0; if (fade === 1 && old) { drop(old); old = null; } dirty = true; wakeUp();
  }
  let was = kind();
  const watch = new ResizeObserver(() => {
    size();
    if (!viewing && sport && kind() !== was) { const before = reels[`${sport}/${was}`]; was = kind(); fetchReel(reel(sport, was)); if (before && before !== old) drop(before); }
    wakeUp();
  });
  watch.observe(stage);
  size();

  return {
    canvas, setSport, get sport() { return sport; },
    ready: (name) => new Promise((ok) => { const m = reel(name, kind()).pics[0]; if (m.ready) ok(); else { m.addEventListener("load", ok, { once: true }); m.addEventListener("error", ok, { once: true }); } }),
    wake(on) { awake = on; if (on) { last = 0; wakeUp(); } },
    setProgress(p, jump) { target = clamp(p); idle = 0; if (jump) shown = target; wakeUp(); },
    // One court, turned by hand, inside another element.
    view(el, name) {
      const r = reel(name, "t"); viewing = { el, reel: r, a: 3, held: false }; el.appendChild(canvas); size(); fetchReel(r); awake = true; wakeUp();
      const v = viewing; let s = null;
      canvas.onpointerdown = (e) => { s = [e.clientX, v.a]; v.held = true; canvas.setPointerCapture(e.pointerId); };
      canvas.onpointermove = (e) => { if (s) { v.a = s[1] + (e.clientX - s[0]) * 0.11; wakeUp(); } };
      canvas.onpointerup = canvas.onpointercancel = () => { s = null; };
      return { nudge(d) { v.held = true; v.a += d * 8; wakeUp(); } };
    },
    unview() {
      if (viewing) drop(viewing.reel);                     // the ring is only kept while it is open
      viewing = null; canvas.onpointerdown = canvas.onpointermove = canvas.onpointerup = canvas.onpointercancel = null; stage.prepend(canvas); size(); wakeUp();
    },
    stop() { watch.disconnect(); awake = false; if (raf) cancelAnimationFrame(raf); raf = 0; for (const k in reels) drop(reels[k]); old = null; canvas.remove(); },
  };
}
