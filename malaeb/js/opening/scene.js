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
// Pictures 0-52 go down to the ball. There the court opens around it and the ball
// drops straight into the clock (72-76 are the walls of that opening, see-through).
// 77-111 go down to your court. 53-71 are not used.
// The clock's hands, the ball and the light rings are drawn live between them, and
// setHour(21) says which hour the hands stop at: that hour's court is the one we land on.
//
// Only the sport on screen is downloaded: its first picture at once, then a
// rough pass over the whole move (every 4th), the clock, and the ones between.
// Changing sport cross-fades to the new court and drops what the old one still
// had on its way, so one sport is in memory at a time.
//
// startScene(stage, { onFrame(progress, hour), onReady, onLost, still }) returns
// { canvas, setSport, setHour, setProgress, wake, view, unview, stop, ... }.
// With still (a point of the move, 0 to 1) it draws only that moment, from the
// clock's pictures: the still clock shown when motion is reduced.
function startScene(stage, opt) {
  "use strict";
  opt = opt || {};
  const FRAMES = 112, TURNS = 48, PI = Math.PI, TAN = Math.tan(21 * PI / 180);
  // where in the scroll (0 to 1) each part runs
  const FILM = [0.035, 0.27], DIVE = [0.27, 0.4], SWEEP = [0.37, 0.53], ZOOM = [0.54, 0.67], LAND = [0.67, 0.95];
  const REAL = [...Array(FRAMES).keys()].filter((i) => i <= 36 ? i % 4 === 0 : i < 43 ? i % 2 === 0 : i <= 52 ? true : i < 77 ? false : i < 91 ? (i - 77) % 3 === 0 : i < 98 ? i % 2 === 1 : i === 111 || i % 2 === 0);
  const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x)), lerp = (a, b, t) => a + (b - a) * t;
  const ss = (x, a, b) => { const t = clamp((x - a) / (b - a)); return t * t * (3 - 2 * t); };
  const line = (keys, x, i = 0, o = 1) => { let k = 1; while (k < keys.length - 1 && x > keys[k][i]) k++; const A = keys[k - 1], B = keys[k]; return lerp(A[o], B[o], clamp((x - A[i]) / (B[i] - A[i]))); };
  const canvas = document.createElement("canvas"), g = canvas.getContext("2d", { alpha: false });
  canvas.setAttribute("aria-hidden", "true"); stage.prepend(canvas);

  // ---- pictures ----
  // One file each, at most six on their way at a time, in this order: the first
  // picture by itself (the page opens at once), a rough pass over the whole move,
  // the clock, then the pictures between. The ring of the court viewer: even, then odd.
  const PACKS = { film: [(i) => i % 4 === 0, (i) => i % 4 === 2, (i) => i % 2 === 1], t: [(i) => i % 2 === 0, (i) => i % 2 === 1] };
  const unused = (r, i) => r.kind !== "t" && i > 52 && i < 72;
  const wanted = () => ["base", "ring", "mine", "ball", ...[3, 2, 1, 0].map((k) => "h" + (((Math.floor(hourTo) - k + 11) % 12) + 1))], reels = {};
  let hourTo = 22;                                          // where the hands stop, 0 to 24
  const pad = (i) => String(i).padStart(3, "0");
  function reel(name, kind) {
    const id = `${name}/${kind}`; if (reels[id]) return reels[id];
    const n = kind === "t" ? TURNS : FRAMES;
    return reels[id] = { id, name, n, kind, clock: {}, pics: Array.from({ length: n }, () => new Image()), started: false, live: true, queue: [], busy: 0, first: null, told: null };
  }
  const arrive = (m) => { m.ready = true; dirty = true; wakeUp(); };
  function pump(r) {
    while (r.live && r.busy < 6 && r.queue.length) {
      const [m, path] = r.queue.shift(), first = m === r.first;
      r.busy++; m.decoding = "async";
      m.onload = () => { r.busy--; if (!r.live) return; arrive(m); if (first) r.told?.(true); pump(r); };
      m.onerror = () => { r.busy--; if (!r.live) return; if (first) r.told?.(false); pump(r); };
      m.src = Courts.url(path);
    }
  }
  // the clock's pictures for the hour the hands stop at (asked for again when it changes, first in line)
  function fetchClock(r, soon) {
    const add = [];
    for (const n of wanted()) if (!r.clock[n]) { const m = r.clock[n] = new Image(); add.push([m, `${r.name}/c/${n === "base" ? r.kind : n}.webp`]); }
    if (soon) r.queue.unshift(...add); else r.queue.push(...add);
    return add;
  }
  function fetchReel(r, onFirst) {
    if (r.started) return; r.started = true; r.told = onFirst || null;
    if (opt.still) { const add = fetchClock(r); r.first = r.clock.base; pump(r); return add; }
    const each = (inPack) => { for (let i = 0; i < r.n; i++) if (inPack(i) && !unused(r, i) && !(r.kind !== "t" && i === 0)) r.queue.push([r.pics[i], `${r.id}/${pad(i)}.webp`]); };
    if (r.kind === "t") { PACKS.t.forEach(each); r.first = r.pics[0]; }
    else { r.first = r.pics[0]; r.queue.push([r.pics[0], `${r.id}/000.webp`]); PACKS.film.forEach((inPack, k) => { if (k === 1) fetchClock(r); each(inPack); }); }
    pump(r);
  }
  function stopReel(r) { r.live = false; r.queue.length = 0; for (const m of [...r.pics, ...Object.values(r.clock)]) if (!m.ready) m.removeAttribute("src"); }
  function near(r, f) {                                     // the closest picture that has arrived
    const i = Math.round(f), wall = (k) => r.kind !== "t" && k > 52 && k < 77, ok = (k) => r.pics[k]?.ready && wall(k) === wall(i);
    for (let d = 0; d < r.n; d++) { if (ok(i - d)) return i - d; if (ok(i + d)) return i + d; } return -1;
  }
  function drop(r) { stopReel(r); for (const k in reels) if (reels[k] === r) delete reels[k]; }

  let sport = null, old = null, oldName = null, fade = 1, target = 0, shown = 0, idle = 0, viewing = null, awake = true, dirty = true, raf = 0, last = 0;
  const kind = () => (stage.clientWidth > stage.clientHeight ? "w" : "p");
  const box = () => (viewing ? viewing.el : stage);
  const part = (p, [a, b]) => clamp((p - a) / (b - a));
  const filmFrame = (p) => (p <= DIVE[0] ? part(p, FILM) * 52 : p < LAND[0] ? 72 + part(p, DIVE) * 4 : 77 + part(p, LAND) * 34);
  const scrollAt = (f) => (f < 53 ? lerp(FILM[0], FILM[1], f / 52) : lerp(LAND[0], LAND[1], (f - 77) / 34));
  const hourAt = (p) => hourTo - 3 * (1 - ss(p, ...SWEEP));

  function size() {
    const b = box(), dpr = Math.min(devicePixelRatio || 1, 2); canvas.width = Math.round(b.clientWidth * dpr); canvas.height = Math.round(b.clientHeight * dpr); dirty = true;
  }
  function paint(r, f, alpha, zoom = 1) {
    const i = near(r, f); if (i < 0) return false;
    const m = r.pics[i], W = canvas.width, H = canvas.height, s = Math.max(W / m.naturalWidth, H / m.naturalHeight) * zoom, w = m.naturalWidth * s, h = m.naturalHeight * s;
    g.globalAlpha = alpha; g.drawImage(m, (W - w) / 2, (H - h) / 2, w, h); g.globalAlpha = 1;
    r.pics[i + 1]?.ready && r.pics[i + 1].decode?.().catch(() => {}); return true;
  }
  // ---- the clock ----
  // Everything is measured in metres on the ground, seen from straight above:
  // the courts stand on a ring of 57 m, and the one the hour hand stops at is yours.
  const RING = 57, still = { px: 5.6 };
  function mine() {     // its angle on the dial, and the shorter way to turn it upright
    const at = (Math.floor(hourTo) % 12) / 12 * 2 * PI, flip = Math.cos(at) < -0.01, up = flip ? at - PI : at > PI ? at - 2 * PI : at; return { at, flip, up };
  }
  function clockView(name, p) {
    const c = Courts.list[name], W = canvas.width, H = canvas.height, tall = H >= W, asp = W / H, side = tall ? W : H;
    const pic = tall ? 1560 / 720 : 720 / 1280, filmH = Math.max(H, W * pic);                 // the film covers the canvas
    const landing = c.fall[tall ? "p" : "w"], f = clamp(filmFrame(Math.max(p, LAND[0])) - 77, 0, landing.length - 1), i = Math.min(landing.length - 2, Math.floor(f));
    const end = filmH / Math.exp(lerp(Math.log(landing[i]), Math.log(landing[i + 1]), f - i));  // the scale the film lands at
    const rest = side / 162, t = part(p, ZOOM), e = Math.sin(t * PI / 2) * 0.35 + t * 0.65, me = mine();
    const far = rest / line([[DIVE[0], 1.34], [0.34, 1.16], [0.42, 1], [ZOOM[0], 0.94]], p);
    const S = t > 0 ? Math.exp(lerp(Math.log(rest / 0.94), Math.log(end), e)) : far, k = t > 0 ? (1 / (rest / 0.94) - 1 / S) / (1 / (rest / 0.94) - 1 / end) : 0;
    const alt = H / S / 2 / TAN, lean = me.up > 0 ? -0.1 : 0.1, turn = t > 0 ? lerp(lean, -me.up, ss(t, 0, 1)) : lean * ss(p, DIVE[1], ZOOM[0]);
    return { S, alt, turn, me, x: Math.sin(me.at) * RING * clamp(k), y: Math.cos(me.at) * RING * clamp(k), t, tall, side, asp };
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
    const zoom = S * 162 / v.side, sharp = pics.ring; if (sharp?.ready && zoom > 1.12) { g.globalAlpha = alpha * ss(zoom, 1.12, 1.7); const w = sharp.naturalWidth / 11.2; g.drawImage(sharp, -w / 2, -w / 2, w, w); g.globalAlpha = alpha; }
    const lit = (h) => { const d = Math.abs(((hour - h) % 12 + 18) % 12 - 6), on = clamp(1 - d * 1.15); return on * on * (3 - 2 * on); };
    for (let h = 1; h < 13; h++) { const a = h / 12 * 2 * PI; put(pics["h" + h], Math.sin(a) * 49, Math.cos(a) * 49, 62, lit(h) * (1 - ss(zoom, 1.5, 2.6))); }
    // your court takes the place of whatever stands at its hour, at rest until the hand comes
    if (pics.mine?.ready) { const on = Math.max(lit(Math.floor(hourTo) % 12 + (hourTo % 1)), v.t > 0 ? 1 : 0); g.save(); g.rotate(v.me.at); g.translate(0, -RING); g.globalAlpha = alpha; g.drawImage(pics.mine, -20.5, -20.5, 41, 41); g.restore(); if (on < 0.99) shade(v.me.at, 0.66 * (1 - on) * alpha); }
    const show = ss(p, DIVE[0] + 0.03, DIVE[1] - 0.03) * (1 - ss(p, ZOOM[0] + 0.005, ZOOM[0] + 0.035));
    if (show > 0.004) { const { hour: a, min: b } = hands || handSprites(); for (const [q, turn] of [[a, hour / 12], [b, hour % 1]]) { g.save(); g.rotate(turn * 2 * PI); g.globalAlpha = show * alpha; g.drawImage(q.c, -q.w / 2, -q.len - q.pad, q.w, q.h); g.restore(); } }
    g.restore();
    drawRings(v, p, c.light, alpha); if (p >= DIVE[1]) drawBall(pics.ball, v, p, name, film, alpha); g.globalAlpha = 1; return true;
  }
  function shade(at, a) { g.fillStyle = `rgba(4,5,6,${a})`; g.globalAlpha = 1; const u = 14.8 / 180 * PI; g.beginPath(); g.arc(0, 0, 75.4, at - PI / 2 - u, at - PI / 2 + u); g.arc(0, 0, 39.2, at - PI / 2 + u, at - PI / 2 - u, true); g.closePath(); g.fill(); }
  // Rings of light the camera falls through, each at its own height.
  function drawRings(v, p, colour, alpha) {
    const a = ss(p, 0.29, 0.32) * (1 - ss(p, 0.385, 0.43)); if (a < 0.004) return;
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
  function closeUp(name) { const W = canvas.width, H = canvas.height, tall = H >= W, [y, r] = Courts.list[name].close[tall ? "p" : "w"], iw = tall ? 720 : 1280, ih = tall ? 1560 : 720, s = Math.max(W / iw, H / ih); return { x: W / 2, y: H / 2 + (y - 0.5) * ih * s, r: r * ih * s }; }
  function drawBall(m, v, p, name, film, alpha) {
    if (!m?.ready || p < DIVE[0]) return;
    const W = canvas.width, H = canvas.height, [bx, by, br] = Courts.list[name].ball, go = ss(p, ZOOM[0], ZOOM[0] + 0.09), at = v.me.up, tx = Math.sin(v.me.at) * RING + bx * Math.cos(at) + by * Math.sin(at), ty = Math.cos(v.me.at) * RING - bx * Math.sin(at) + by * Math.cos(at);
    const x = lerp(0, tx, go) - v.x, y = lerp(0, ty, go) - v.y, cs = Math.cos(v.turn), sn = Math.sin(v.turn), t = part(p, DIVE), from = closeUp(name), glide = 1 - ss(t, 0, 0.5);
    const sx = W / 2 + (x * cs + y * sn) * v.S + (from.x - W / 2) * glide, sy = H / 2 - (y * cs - x * sn) * v.S + (from.y - H / 2) * glide;
    const settled = Math.exp(lerp(Math.log(5.5), Math.log(br), ss(p, ZOOM[0] + 0.01, ZOOM[1] - 0.005))) * v.S, fall = Math.sin(t * PI / 2) ** 1.25;
    const rad = t < 1 ? Math.exp(lerp(Math.log(from.r), Math.log(settled), fall)) : settled, low = ss(t, 0.55, 1), a = alpha * (1 - ss(film, 77.5, 80)) * (t < 1 ? ss(t, 0, 0.02) : 1);
    if (low > 0.02) { g.globalAlpha = a * 0.75 * low; const s = g.createRadialGradient(sx + rad * 0.12, sy + rad * 0.2, rad * 0.5, sx + rad * 0.12, sy + rad * 0.2, rad * 1.55); s.addColorStop(0, "rgba(0,0,0,.95)"); s.addColorStop(1, "rgba(0,0,0,0)"); g.fillStyle = s; g.beginPath(); g.arc(sx, sy, rad * 2.6, 0, 2 * PI); g.fill(); }
    const spin = t * 17 + go * 26, i = ((Math.floor(spin) % 24) + 24) % 24, box = rad * 240 / 218 * 2 * (t < 1 ? lerp(0.96, 1, ss(t, 0.2, 0.4)) : 1); g.save(); g.translate(sx, sy); g.rotate(v.turn);
    g.globalAlpha = a; g.drawImage(m, (i % 6) * 200, Math.floor(i / 6) * 200, 200, 200, -box / 2, -box / 2, box, box); g.restore(); return { x: sx, y: sy, r: rad };
  }
  // How the ball sits in picture 52, and that ball itself, cut out of the film, so the first moment of the fall is the same ball.
  function cutBall(r, name, b, a) {
    const i = near(r, 52), m = r.pics[i]; if (i !== 52 || a < 0.004) return; const from = closeUp(name), k = b.r / from.r, w = m.naturalWidth * Math.max(canvas.width / m.naturalWidth, canvas.height / m.naturalHeight), h = w * m.naturalHeight / m.naturalWidth;
    g.save(); g.beginPath(); g.arc(b.x, b.y, b.r * 0.985, 0, 2 * PI); g.clip(); g.globalAlpha = a; g.translate(b.x, b.y); g.scale(k, k); g.drawImage(m, canvas.width / 2 - from.x - w / 2, canvas.height / 2 - from.y - h / 2, w, h); g.restore();
  }
  // The court opens around the ball, and the clock lies below.
  function drawDive(r, name, p, alpha) {
    const t = part(p, DIVE), from = closeUp(name), c = Courts.list[name], W = canvas.width, H = canvas.height, all = Math.hypot(W, H) / 2 + Math.abs(from.y - H / 2) + 4;
    if (!r.clock.base?.ready || !paint(r, 52, alpha, 1 + 0.16 * t * t)) return drawClock(r, name, p, alpha) || paint(r, 52, alpha);
    const q = ss(t, 0, 0.78), R = lerp(from.r * 1.05, Math.max(all, from.r * 1.6) * 1.12, q ** 1.5), rim = Math.max(2, R * 0.022);
    g.save(); g.beginPath(); g.arc(from.x, from.y, R, 0, 2 * PI); g.clip(); drawClock(r, name, p, alpha * ss(t, 0, 0.035)); paint(r, H >= W ? 73 + t * 3 : 75 + t, alpha * ss(t, 0.02, 0.14) * (1 - ss(t, 0.6, 0.95))); g.restore();
    const b = drawBall(r.clock.ball, clockView(name, p), p, name, 72, alpha); if (b) cutBall(r, name, b, alpha * (1 - ss(t, 0.14, 0.32)));
    const a = alpha * ss(t, 0, 0.08) * (1 - ss(t, 0.7, 0.9)); g.save(); g.globalCompositeOperation = "lighter";
    for (const [k, o, col] of [[14, 0.035, c.light], [9, 0.06, c.light], [5, 0.12, c.light], [2.6, 0.25, c.light], [1, 0.95, "#fff"]]) { g.globalAlpha = a * o; g.strokeStyle = col; g.lineWidth = rim * k; g.beginPath(); g.arc(from.x, from.y, R, 0, 2 * PI); g.stroke(); }
    g.restore(); g.globalAlpha = 1; return true;
  }
  // One moment of the journey: the film, the opening, the clock, or the clock giving way to your court.
  function draw(r, name, p, alpha) {
    const f = filmFrame(p);
    if (p <= DIVE[0]) return paint(r, f, alpha);
    if (p < DIVE[1]) return drawDive(r, name, p, alpha);
    const over = p < LAND[0] ? 0 : ss(f, 77, 80.5); let ok = false;
    if (over < 1) ok = drawClock(r, name, p, alpha);
    if (over > 0 || !ok) ok = paint(r, Math.max(f, 77), alpha * (ok ? over : 1)) || ok;
    return ok;
  }
  function frame(now) {
    raf = 0; const dt = Math.min(80, now - last || 16); last = now; let more = false;
    if (viewing) {
      if (!viewing.held) { viewing.a += dt * 0.0045; more = true; }
      const r = viewing.reel, a = ((viewing.a % r.n) + r.n) % r.n; paint(r, Math.floor(a) % r.n, 1);
    } else if (sport) {                                     // (no sport yet: only the court viewer)
      // Ease after the finger; once it rests, settle on the nearest fully rendered view.
      let goal = opt.still || target; if (opt.still) shown = goal; idle = Math.abs(goal - shown) < 0.012 ? idle + dt : 0;
      if (idle > 140 && (goal < DIVE[0] || goal > LAND[0])) { const f = filmFrame(goal), n = REAL.reduce((a, b) => (Math.abs(b - f) < Math.abs(a - f) ? b : a)); goal = goal < FILM[0] || goal > LAND[1] ? goal : scrollAt(n); }
      const step = (goal - shown) * (1 - Math.exp(-dt / (idle > 140 ? 170 : 75)));
      if (Math.abs(goal - shown) > 0.0001) { shown += step; more = true; } else shown = goal;
      if (idle <= 140) more = true;
      const film = reel(sport, kind());
      if (fade < 1) { if (opt.still ? film.clock.base?.ready : near(film, filmFrame(shown)) >= 0) fade = Math.min(1, fade + dt / 520); more = true; }   // wait for the new court's first picture
      const ok = fade < 1 && old ? (draw(old, oldName, shown, 1), draw(film, sport, shown, fade * fade * (3 - 2 * fade))) : draw(film, sport, shown, 1);
      if (!ok && fade >= 1 && old) draw(old, oldName, shown, 1);
      if (ok && fade >= 1 && old) { drop(old); old = null; }   // one sport in memory at a time, so a phone doesn't fill up
    }
    dirty = false; opt.onFrame?.(shown, hourAt(shown));
    if (awake && more) wakeUp();
  }
  function wakeUp() { if (awake && !raf) raf = requestAnimationFrame(frame); }

  let told = false;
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
    // the hour the hands stop at, 0 to 24, halves allowed
    setHour(h) { if (h === hourTo || !(h >= 0 && h <= 24)) return; hourTo = h; const r = sport && reels[`${sport}/${kind()}`]; if (r?.clock.base) { fetchClock(r, true); pump(r); } dirty = true; wakeUp(); },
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
