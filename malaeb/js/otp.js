// js/otp.js — the animated code screen on verify.php.
//
// A faint fingerprint made of short ridge strokes sits in the dark panel.
// Each digit typed sends a burst of accent strokes from its box into the
// panel, where they settle as white ridges, filling the print from the
// centre outwards, one sixth per digit. With six digits the code goes to the
// server (the only place it is checked); its answer plays back as a scan
// down the panel and the print re-forming as a cross (wrong) or swirling
// into a tick (right), and then the browser goes straight on to the site.
//
// Everything the screen says comes from the page (data-* attributes and the
// server's JSON), already in the page language. Without this script the page
// is a plain form that works on its own.
(() => {
  "use strict";
  const card = document.getElementById("otp");
  if (!card || !window.fetch || !card.querySelector("canvas").getContext) return;

  const form      = card.querySelector(".otp-form");
  const input     = form.querySelector("#otp-code");
  const field     = card.querySelector(".otp-field");
  const boxes     = [...card.querySelectorAll(".otp-box")];
  const status    = card.querySelector(".otp-status");
  const msgEl     = card.querySelector(".otp-msg");
  const detailEl  = card.querySelector(".otp-detail");
  const panel     = card.querySelector(".otp-panel");
  const canvas    = card.querySelector(".otp-canvas");
  const pasteBtn  = card.querySelector(".otp-paste");
  const resendForm= card.querySelector(".otp-resend");
  const resendBtn = resendForm.querySelector("button");
  const contBtn   = card.querySelector(".otp-continue");
  const tools     = card.querySelector(".otp-tools");
  const simCode   = card.querySelector(".otp-sim-code");
  const ctx       = canvas.getContext("2d");
  const N         = boxes.length;
  const reduce    = window.matchMedia("(prefers-reduced-motion: reduce)");

  card.classList.add("otp-js");
  pasteBtn.hidden = false;

  // Colours live in the stylesheet (--otp-*), as "r,g,b".
  const css = getComputedStyle(card);
  const rgb = (name) => css.getPropertyValue(name).split(",").map(Number);
  const RIDGE = rgb("--otp-ridge"), ACCENT = rgb("--otp-accent");
  const BAD = rgb("--otp-bad"), GOOD = rgb("--otp-good");
  const FAINT = 0.13, LIT = 0.94;

  // ---------------------------------------------------------------
  //  Small maths helpers
  // ---------------------------------------------------------------
  const now = () => performance.now();
  const clamp01 = (t) => (t < 0 ? 0 : t > 1 ? 1 : t);
  const lerp = (a, b, t) => a + (b - a) * t;
  const outCubic = (t) => 1 - Math.pow(1 - t, 3);
  const inOutCubic = (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2);
  // A ridge has no direction, so its angle wraps every half turn: always
  // turn the short way.
  const angleDelta = (a, b) => {
    let d = (b - a) % Math.PI;
    if (d > Math.PI / 2) d -= Math.PI;
    if (d < -Math.PI / 2) d += Math.PI;
    return d;
  };
  // Seeded, so the print is the same every visit (and on every resize).
  const seeded = (seed) => () => {
    seed |= 0; seed = (seed + 0x6d2b79f5) | 0;
    let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
  const sleep = (ms) => new Promise((r) => setTimeout(r, reduce.matches ? Math.min(ms, 40) : ms));

  // ---------------------------------------------------------------
  //  Geometry: the panel and the boxes, in canvas (card) coordinates
  // ---------------------------------------------------------------
  let W = 0, H = 0, P = null, boxCentres = [];
  let strokes = [];
  let shape = null;          // null | "x" | "check"
  let shapeColour = RIDGE;
  let scan = null;           // {t0, dur, colour} while a scan line is sweeping

  function measure() {
    const c = card.getBoundingClientRect();
    const p = panel.getBoundingClientRect();
    W = c.width; H = c.height;
    const dpr = Math.min(window.devicePixelRatio || 1, 3);
    canvas.width = Math.round(W * dpr);
    canvas.height = Math.round(H * dpr);
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    P = { x: p.left - c.left, y: p.top - c.top, w: p.width, h: p.height };
    P.cx = P.x + P.w / 2;
    P.cy = P.y + P.h / 2;
    P.r = Math.min(P.w, P.h) * 0.43;
    boxCentres = boxes.map((b) => {
      const r = b.getBoundingClientRect();
      return { x: r.left - c.left + r.width / 2, y: r.top - c.top + r.height / 2, w: r.width };
    });
  }

  // The print: nested loops around a core a little above centre, each loop
  // wobbling slightly and broken into short strokes with gaps, the way real
  // ridges break and fork. Lower loops sag, so it reads as a fingertip
  // rather than a target.
  function buildPrint() {
    const rnd = seeded(20261230);
    const R = P.r, rings = 14, gap = R / rings;
    const coreY = P.cy - P.h * 0.035;
    const point = (r, th, i) => {
      const wob = 1 + 0.045 * Math.sin(3 * th + i * 0.7) + 0.025 * Math.sin(5 * th - i * 0.35);
      let x = Math.cos(th) * r * 0.84 * wob;
      let y = Math.sin(th) * r * 1.06 * wob;
      if (y > 0) y *= 1 + 0.16 * (r / R);          // the lower ridges sag
      x += Math.sin(y / R * 2.2) * r * 0.06;        // and lean a little
      return [P.cx + x, coreY + y];
    };
    const out = [];
    // Ring 1 would be too tight to bend: its strokes drew a triangle. The
    // core starts at ring 2, with strokes no longer than the curve allows.
    for (let i = 2; i <= rings; i++) {
      const r = i * gap * (0.92 + rnd() * 0.08);
      let th = rnd() * Math.PI * 2;
      const stop = th + Math.PI * 2;
      while (th < stop) {
        const segLen = Math.min(6 + rnd() * 8 + i * 0.35, r * 0.75);
        const dt = segLen / r;
        if (rnd() > 0.09) {                          // the odd missing piece
          const [x0, y0] = point(r, th, i);
          const [x1, y1] = point(r, th + dt, i);
          const hx = (x0 + x1) / 2, hy = (y0 + y1) / 2;
          // The outer loops fade out at the sides, like a print's edge.
          const edge = i > rings - 3 && Math.abs(Math.cos(th)) > 0.75 && rnd() < 0.6;
          if (!edge) {
            out.push({
              hx, hy,
              ha: Math.atan2(y1 - y0, x1 - x0),
              hl: Math.hypot(x1 - x0, y1 - y0),
              d: Math.hypot(hx - P.cx, hy - coreY),
              lw: 2.1 + rnd() * 0.5,
              jit: rnd(),
            });
          }
        }
        th += dt + (3 + rnd() * 5) / r;
      }
    }
    // Sixths by distance from the core: digit 1 lights the centre, digit 6
    // the outer edge.
    const order = out.map((s, i) => i).sort((a, b) => out[a].d - out[b].d);
    order.forEach((idx, rank) => { out[idx].band = Math.floor((rank / out.length) * N); });
    return out;
  }

  // Put every stroke where the current state says, with no animation.
  function snap() {
    const targets = shape ? shapeTargets(shape) : null;
    strokes.forEach((s, i) => {
      const t = targets ? targets[i] : { x: s.hx, y: s.hy, a: s.ha, l: s.hl };
      s.x = t.x; s.y = t.y; s.a = t.a; s.l = t.l;
      s.c = shape ? [...shapeColour, LIT] : [...RIDGE, s.band < value.length ? LIT : FAINT];
      s.tw = null;
    });
  }

  function rebuild() {
    measure();
    strokes = buildPrint();
    snap();
    draw();
  }

  // ---------------------------------------------------------------
  //  Shapes the print can turn into
  // ---------------------------------------------------------------
  // Each stroke gets a spot on the shape; strokes keep their own length and
  // gather in a narrow band along each line, so the mark still looks drawn
  // from the same ridge strokes rather than replaced by a solid icon.
  function shapeTargets(kind) {
    const R = P.r, cx = P.cx, cy = P.cy;
    const thick = R * 0.075;
    const res = new Array(strokes.length);
    if (kind === "x") {
      const L = R * 0.62;
      const arms = [Math.PI / 4, -Math.PI / 4].map((a) => ({ a, ux: Math.cos(a), uy: Math.sin(a), list: [] }));
      strokes.forEach((s, i) => {
        const dx = s.hx - cx, dy = s.hy - cy;
        const perp = arms.map((m) => Math.abs(dx * -m.uy + dy * m.ux));
        const arm = arms[perp[0] <= perp[1] ? 0 : 1];
        arm.list.push({ i, proj: dx * arm.ux + dy * arm.uy });
      });
      arms.forEach((m) => {
        m.list.sort((p, q) => p.proj - q.proj);
        m.list.forEach((e, k) => {
          const s = strokes[e.i];
          const t = m.list.length > 1 ? k / (m.list.length - 1) : 0.5;
          const along = lerp(-L, L, t);
          const off = (s.jit - 0.5) * 2 * thick;
          res[e.i] = { x: cx + m.ux * along - m.uy * off, y: cy + m.uy * along + m.ux * off,
                       a: m.a + (s.jit - 0.5) * 0.25, l: s.hl * 0.95 };
        });
      });
      return res;
    }
    // Tick: a short stroke down to the corner, a long one up. Strokes are
    // handed out in order of their angle around the centre, which is what
    // makes the move there a swirl rather than a scatter.
    const pts = [[-0.52, 0.02], [-0.16, 0.36], [0.56, -0.34]].map(([x, y]) => [cx + x * R, cy + y * R]);
    const seg1 = Math.hypot(pts[1][0] - pts[0][0], pts[1][1] - pts[0][1]);
    const seg2 = Math.hypot(pts[2][0] - pts[1][0], pts[2][1] - pts[1][1]);
    const order = strokes.map((s, i) => i)
      .sort((a, b) => Math.atan2(strokes[a].hy - cy, strokes[a].hx - cx) - Math.atan2(strokes[b].hy - cy, strokes[b].hx - cx));
    order.forEach((idx, k) => {
      const s = strokes[idx];
      const u = (k + 0.5) / order.length * (seg1 + seg2);
      const [p, q, along] = u < seg1 ? [pts[0], pts[1], u / seg1] : [pts[1], pts[2], (u - seg1) / seg2];
      const a = Math.atan2(q[1] - p[1], q[0] - p[0]);
      const off = (s.jit - 0.5) * 2 * thick;
      res[idx] = { x: lerp(p[0], q[0], along) - Math.sin(a) * off, y: lerp(p[1], q[1], along) + Math.cos(a) * off,
                   a: a + (s.jit - 0.5) * 0.25, l: s.hl * 0.95 };
    });
    return res;
  }

  // ---------------------------------------------------------------
  //  Tweens and drawing
  // ---------------------------------------------------------------
  // Move a stroke from where it is (or from opts.from) to `to` over time.
  // arc bends the path sideways (flights curve in); swirl spins it around
  // the panel's centre on the way.
  function tween(s, to, opts = {}) {
    const from = opts.from || { x: s.x, y: s.y, a: s.a, l: s.l, c: s.c.slice() };
    s.tw = {
      from, to: Object.assign({}, from, to),
      t0: now() + (reduce.matches ? 0 : opts.delay || 0),
      dur: reduce.matches ? 1 : opts.dur || 400,
      ease: opts.ease || outCubic,
      arc: opts.arc || 0,
      swirl: opts.swirl || 0,
      colourLate: !!opts.colourLate,
      launch: !!opts.from,
    };
  }

  function step(t) {
    let busyFrame = false;
    for (const s of strokes) {
      const w = s.tw;
      if (!w) continue;
      busyFrame = true;
      const p = (t - w.t0) / w.dur;
      if (p < 0) continue;                       // waiting for its turn
      if (p >= 1) { Object.assign(s, { x: w.to.x, y: w.to.y, a: w.to.a, l: w.to.l, c: w.to.c.slice() }); s.tw = null; continue; }
      const e = w.ease(p);
      let x = lerp(w.from.x, w.to.x, e), y = lerp(w.from.y, w.to.y, e);
      let a = w.from.a + angleDelta(w.from.a, w.to.a) * e;
      if (w.arc) {
        const dx = w.to.x - w.from.x, dy = w.to.y - w.from.y, bend = Math.sin(Math.PI * e) * w.arc;
        x += -dy * bend; y += dx * bend;
      }
      if (w.swirl) {
        const spin = w.swirl * Math.sin(Math.PI * e), cs = Math.cos(spin), sn = Math.sin(spin);
        const rx = x - P.cx, ry = y - P.cy;
        x = P.cx + rx * cs - ry * sn; y = P.cy + rx * sn + ry * cs; a += spin;
      }
      const ce = w.colourLate ? Math.pow(e, 2.2) : e;  // accent first, white at the end
      s.x = x; s.y = y; s.a = a; s.l = lerp(w.from.l, w.to.l, e);
      s.c = w.from.c.map((v, k) => lerp(v, w.to.c[k], ce));
    }
    return busyFrame;
  }

  function draw() {
    ctx.clearRect(0, 0, W, H);
    ctx.lineCap = "round";
    for (const s of strokes) {
      const c = s.c;
      if (c[3] < 0.01) continue;
      ctx.strokeStyle = `rgba(${c[0] | 0},${c[1] | 0},${c[2] | 0},${c[3].toFixed(3)})`;
      ctx.lineWidth = s.lw;
      const dx = (Math.cos(s.a) * s.l) / 2, dy = (Math.sin(s.a) * s.l) / 2;
      ctx.beginPath();
      ctx.moveTo(s.x - dx, s.y - dy);
      ctx.lineTo(s.x + dx, s.y + dy);
      ctx.stroke();
    }
    if (scan) drawScan(now());
  }

  // A bright line with a soft trail, sweeping top to bottom inside the panel.
  function drawScan(t) {
    const p = clamp01((t - scan.t0) / scan.dur);
    if (p >= 1) { scan = null; return; }
    const y = P.y + P.h * inOutCubic(p);
    const [r, g, b] = scan.colour;
    ctx.save();
    ctx.beginPath();
    if (ctx.roundRect) ctx.roundRect(P.x, P.y, P.w, P.h, 22); else ctx.rect(P.x, P.y, P.w, P.h);
    ctx.clip();
    const trail = ctx.createLinearGradient(0, y - 46, 0, y);
    trail.addColorStop(0, `rgba(${r},${g},${b},0)`);
    trail.addColorStop(1, `rgba(${r},${g},${b},0.28)`);
    ctx.fillStyle = trail;
    ctx.fillRect(P.x, y - 46, P.w, 46);
    ctx.fillStyle = `rgba(${r},${g},${b},0.95)`;
    ctx.shadowColor = `rgba(${r},${g},${b},0.9)`;
    ctx.shadowBlur = 14;
    ctx.fillRect(P.x + 10, y - 1.5, P.w - 20, 3);
    ctx.restore();
  }

  let raf = 0;
  function kick() { if (!raf) raf = requestAnimationFrame(frame); }
  function frame(t) {
    raf = 0;
    const moving = step(t);
    draw();
    if (moving || scan) kick();
  }

  // ---------------------------------------------------------------
  //  What each event does to the print
  // ---------------------------------------------------------------
  let flightsEnd = 0;

  // Digit k typed: its sixth of the print flies in from box k.
  function flyIn(k, delay) {
    const b = boxCentres[k];
    let last = 0;
    strokes.forEach((s) => {
      if (s.band !== k) return;
      const d = delay + s.jit * 260, dur = 460 + s.jit * 200;
      last = Math.max(last, d + dur);
      tween(s, { x: s.hx, y: s.hy, a: s.ha, l: s.hl, c: [...RIDGE, LIT] }, {
        from: { x: b.x + (s.jit - 0.5) * b.w * 0.6, y: b.y - 6, a: s.jit * Math.PI, l: s.hl * 0.7, c: [...ACCENT, 1] },
        delay: d, dur, arc: (s.jit - 0.5) * 0.5, colourLate: true,
      });
    });
    flightsEnd = Math.max(flightsEnd, now() + (reduce.matches ? 0 : last));
    kick();
  }

  // Digit k deleted: its sixth goes back to faint.
  function dimBand(k) {
    strokes.forEach((s) => {
      if (s.band === k) tween(s, { x: s.hx, y: s.hy, a: s.ha, l: s.hl, c: [...RIDGE, FAINT] }, { dur: 220 });
    });
    kick();
  }

  // The verdict, about a second in all: the scan sweeps down recolouring
  // each ridge as it passes, and the print re-forms behind it.
  async function verdict(kind, colour) {
    const wait = flightsEnd - now();
    if (wait > 0) await sleep(wait);
    scan = { t0: now(), dur: reduce.matches ? 1 : 440, colour };
    strokes.forEach((s) => {
      tween(s, { c: [...colour, LIT] }, { delay: ((s.y - P.y) / P.h) * 440, dur: 120 });
    });
    kick();
    await sleep(400);
    shape = kind;
    shapeColour = colour;
    const targets = shapeTargets(kind);
    strokes.forEach((s, i) => {
      tween(s, { ...targets[i], c: [...colour, LIT] }, {
        delay: s.jit * 90, dur: kind === "check" ? 620 : 520, ease: inOutCubic,
        swirl: kind === "check" ? Math.PI * 0.85 : 0,
      });
    });
    kick();
    await sleep(kind === "check" ? 700 : 600);
  }

  // Back to a fresh, faint print, from the core outwards.
  async function resetPrint() {
    shape = null;
    strokes.forEach((s) => {
      tween(s, { x: s.hx, y: s.hy, a: s.ha, l: s.hl, c: [...RIDGE, FAINT] }, {
        delay: (s.d / P.r) * 160, dur: 520, ease: inOutCubic,
      });
    });
    kick();
    await sleep(600);
  }

  // ---------------------------------------------------------------
  //  The boxes, the field and the server
  // ---------------------------------------------------------------
  let value = "";
  let busy = false;
  let locked = false;

  // Arabic keyboards type ٠-٩ (Persian ۰-۹); fold to 0-9 and drop anything
  // else, so a pasted "Your code: 482 913" still works. The server folds
  // the same way, so this is a convenience, not the check.
  const digitsOf = (text) => String(text)
    .replace(/[\u0660-\u0669]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[\u06F0-\u06F9]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .replace(/\D/g, "")
    .slice(0, N);

  function paintBoxes() {
    const focused = document.activeElement === input;
    boxes.forEach((b, i) => {
      b.textContent = value[i] || "";
      b.classList.toggle("is-filled", i < value.length);
      b.classList.toggle("is-active", focused && !busy && !locked && i === Math.min(value.length, N - 1));
    });
  }

  function say(message, detail, tone) {
    msgEl.textContent = message || "";
    detailEl.textContent = detail || "";
    status.classList.toggle("is-bad", tone === "bad");
    status.classList.toggle("is-good", tone === "good");
  }

  function setValue(next, stagger) {
    const before = value;
    value = next;
    input.value = next;
    for (let k = 0; k < N; k++) {
      const was = k < before.length, is = k < next.length;
      if (is && (!was || before[k] !== next[k])) {
        flyIn(k, stagger ? (k - before.length) * 110 : 0);
        const b = boxes[k];
        b.classList.add("is-pop");
        setTimeout(() => b.classList.remove("is-pop"), 160);
      } else if (!is && was) {
        dimBand(k);
      }
    }
    paintBoxes();
    if (next.length === N) check();
  }

  input.addEventListener("input", () => {
    if (busy || locked) { input.value = value; return; }
    const next = digitsOf(input.value);
    if (next.length > value.length || next !== value.slice(0, next.length)) say("", "");
    setValue(next, next.length - value.length > 1);
  });
  // One field, typed at the end: keep the caret there so the boxes and the
  // field never disagree about which digit is next.
  const caretToEnd = () => { const n = input.value.length; try { input.setSelectionRange(n, n); } catch (e) { /* some input types refuse */ } };
  input.addEventListener("focus", () => { caretToEnd(); paintBoxes(); });
  input.addEventListener("click", caretToEnd);
  input.addEventListener("blur", paintBoxes);

  form.addEventListener("submit", (e) => {
    e.preventDefault();
    if (busy || locked) return;
    if (value.length === N) check(); else say(card.dataset.incomplete, "", "bad");
  });

  async function post(fields) {
    const body = new FormData(fields.form);
    Object.entries(fields.extra).forEach(([k, v]) => body.set(k, v));
    body.set("ajax", "1");
    try {
      // getAttribute, not .action: the form has a field named "action", and
      // form.action returns that field instead of the URL.
      const res = await fetch(fields.form.getAttribute("action"), { method: "POST", body, credentials: "same-origin", headers: { Accept: "application/json" } });
      return await res.json();
    } catch (e) {
      return { result: "error", message: card.dataset.error };
    }
  }

  async function check() {
    if (busy) return;
    busy = true;
    paintBoxes();
    status.setAttribute("aria-busy", "true");
    const data = await post({ form, extra: { code: value } });
    status.removeAttribute("aria-busy");

    if (data.result === "ok") {
      // The server has already logged them in. Let the tick land, hold it a
      // moment so it registers, then go straight on to the page they were
      // headed for: no button to press.
      say(data.message, data.detail, "good");
      tools.hidden = true;
      if (simCode) simCode.closest(".otp-sim").hidden = true;
      const next = data.next || contBtn.getAttribute("href");
      contBtn.href = next;
      await verdict("check", GOOD);
      await sleep(450);
      window.location.assign(next);
      // Only if the page is still here a couple of seconds later (navigation
      // blocked or very slow) does a link appear, so nobody is left stuck.
      setTimeout(() => {
        field.classList.add("is-done");
        contBtn.hidden = false;
        contBtn.focus();
      }, 2500);
      return;                                   // stays verified: no reset
    }

    if (data.result === "wrong") {
      field.classList.add("is-bad");
      say(data.message, data.detail, "bad");
      await verdict("x", BAD);
      await sleep(420);
      field.classList.remove("is-bad");
      setValue("");
      await resetPrint();
      if (data.tries_left === 0) lock();
    } else {
      // Expired, out of tries, nothing waiting, or the request failed: no
      // verdict to show, just the reason and a clean slate.
      field.classList.add("is-bad");
      say(data.message, data.detail, "bad");
      await sleep(700);
      field.classList.remove("is-bad");
      setValue("");
      await resetPrint();
      if (data.result === "expired" || data.result === "spent" || data.result === "none") lock();
    }
    busy = false;
    paintBoxes();
    if (!locked) input.focus();
  }

  // No point typing until a new code arrives.
  function lock() {
    locked = true;
    field.classList.add("is-locked");
    input.disabled = true;
    if (wait === 0) resendBtn.focus();
  }
  function unlock() {
    locked = false;
    field.classList.remove("is-locked");
    input.disabled = false;
  }

  // ---------------------------------------------------------------
  //  Paste and resend
  // ---------------------------------------------------------------
  pasteBtn.addEventListener("click", async () => {
    if (busy || locked) return;
    try {
      const text = await navigator.clipboard.readText();
      const code = digitsOf(text);
      if (!code) throw new Error("nothing to paste");
      setValue("");
      setValue(code, true);
      input.focus();
    } catch (e) {
      // No clipboard access (http, or the visitor said no): the field itself
      // still takes a normal paste.
      input.focus();
      say(card.dataset.pasteHint, "", null);
    }
  });

  let wait = parseInt(card.dataset.wait, 10) || 0;
  let timer = 0;
  function showWait() {
    if (wait > 0) {
      const label = `${Math.floor(wait / 60)}:${String(wait % 60).padStart(2, "0")}`;
      resendBtn.textContent = card.dataset.resendLabel.replace(":time", label);
      resendBtn.disabled = true;
    } else {
      resendBtn.textContent = resendBtn.dataset.label;
      resendBtn.disabled = false;
    }
  }
  function countdown(seconds) {
    wait = seconds;
    clearInterval(timer);
    showWait();
    if (wait > 0) timer = setInterval(() => { wait = Math.max(0, wait - 1); showWait(); if (!wait) clearInterval(timer); }, 1000);
  }

  resendForm.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (busy || wait > 0) return;
    resendBtn.disabled = true;
    const data = await post({ form: resendForm, extra: {} });
    say(data.message, "", data.good ? "good" : "bad");
    if (data.result === "sent") {
      unlock();
      setValue("");
      if (simCode && data.sim_code) {
        simCode.textContent = data.sim_code;
        simCode.closest(".otp-sim").hidden = false;
      }
      input.focus();
    }
    countdown(data.wait || 0);
  });

  // ---------------------------------------------------------------
  //  Start
  // ---------------------------------------------------------------
  countdown(wait);
  // The canvas covers the card, so any change in the card's size (a message
  // appearing, fonts loading, the phone rotating) needs a re-measure, or the
  // drawing would stretch. The print itself is only rebuilt when the panel
  // moved or changed size; otherwise strokes, and any animation in flight,
  // carry on where they are.
  const onResize = () => {
    const old = P;
    measure();
    const moved = !old || Math.abs(old.w - P.w) > 0.5 || Math.abs(old.x - P.x) > 0.5 || Math.abs(old.y - P.y) > 0.5;
    if (moved) { strokes = buildPrint(); snap(); }
    draw();
  };
  if (window.ResizeObserver) new ResizeObserver(onResize).observe(card); else window.addEventListener("resize", onResize);
  rebuild();
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(onResize);
  if (!matchMedia("(hover: none)").matches) input.focus();   // no surprise keyboard on phones
})();
