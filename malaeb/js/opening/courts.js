// The five courts: measurements, lines and the 2D painting of each surface.
// Used by the 3D scene (scene.js) and by the pictures on the booking cards.
// Units: the slab is 18 wide (x) and 30 long (z), centred on 0,0.
const Courts = (() => {
  "use strict";
  const W = 18, L = 30, LW = 0.13;
  const rect = (w, l) => [["l", -w, -l, w, -l], ["l", w, -l, w, l], ["l", w, l, -w, l], ["l", -w, l, -w, -l]];
  const both = (f) => [...f(1), ...f(-1)];
  const PI = Math.PI;

  // Lines are ["l", x0, z0, x1, z1], arcs are ["a", x, z, radius, from, to].
  const list = {
    Football: { light: "#34e08a", ink: "#138649", line: "#f4f7ee",
      lines: [...rect(7.5, 13), ["l", -7.5, 0, 7.5, 0], ["a", 0, 0, 3, 0, 2 * PI],
        ...both((s) => [
          ["a", -2.1, 13 * s, 4, s > 0 ? PI : PI / 2, s > 0 ? 1.5 * PI : PI],
          ["a", 2.1, 13 * s, 4, s > 0 ? 1.5 * PI : 0, s > 0 ? 2 * PI : PI / 2],
          ["l", -2.1, 9 * s, 2.1, 9 * s], ["a", 0, 7.4 * s, 0.09, 0, 2 * PI]])] },
    Padel: { light: "#5b93ff", ink: "#2B68FF", line: "#f4f7ff",
      lines: [["l", -6.5, 9, 6.5, 9], ["l", -6.5, -9, 6.5, -9], ["l", 0, -9, 0, 9]] },
    Basketball: { light: "#ff8a35", ink: "#C45200", line: "#fff6ea",
      lines: [...rect(7, 13), ["l", -7, 0, 7, 0], ["a", 0, 0, 1.7, 0, 2 * PI],
        ...both((s) => {
          const z = 11.5 * s, r = 6.2, x = 6.1, dz = Math.sqrt(r * r - x * x), a = Math.atan2(dz, x);
          return [["l", -2.3, 13 * s, -2.3, 7.6 * s], ["l", 2.3, 13 * s, 2.3, 7.6 * s], ["l", -2.3, 7.6 * s, 2.3, 7.6 * s],
            ["a", 0, 7.6 * s, 1.7, 0, 2 * PI], ["l", -x, 13 * s, -x, z - dz * s], ["l", x, 13 * s, x, z - dz * s],
            s > 0 ? ["a", 0, z, r, PI + a, 2 * PI - a] : ["a", 0, z, r, a, PI - a]];
        })] },
    Volleyball: { light: "#a585ff", ink: "#8453F5", line: "#3d5cff",
      lines: rect(6, 12) },
    Tennis: { light: "#c9ee4a", ink: "#617F15", line: "#f7faf0",
      lines: [...rect(6, 13), ["l", -4.5, -13, -4.5, 13], ["l", 4.5, -13, 4.5, 13],
        ["l", -4.5, 7, 4.5, 7], ["l", -4.5, -7, 4.5, -7], ["l", 0, -7, 0, 7]] },
  };

  const seeded = (s) => () => {
    s = (s + 0x6d2b79f5) | 0;
    let t = Math.imul(s ^ (s >>> 15), 1 | s);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };

  // Paint one whole slab, lines included, `u` pixels to a unit.
  function paint(name, u) {
    const c = document.createElement("canvas");
    c.width = Math.round(W * u); c.height = Math.round(L * u);
    const g = c.getContext("2d"), rnd = seeded(name.length * 77);
    g.scale(c.width / W, c.height / L); g.translate(W / 2, L / 2);
    const fill = (col, x, z, w, l) => { g.fillStyle = col; g.fillRect(x, z, w, l); };
    // Soft blotches keep big flat areas from looking like plastic.
    const blotch = (n, light, dark, a, r) => {
      for (let i = 0; i < n; i++) {
        const x = (rnd() - 0.5) * W, z = (rnd() - 0.5) * L, q = r * (0.5 + rnd());
        const k = g.createRadialGradient(x, z, 0, x, z, q);
        k.addColorStop(0, `rgba(${rnd() < 0.5 ? light : dark},${a})`); k.addColorStop(1, `rgba(${light},0)`);
        g.fillStyle = k; g.fillRect(x - q, z - q, 2 * q, 2 * q);
      }
    };
    if (name === "Football") {
      fill("#113f26", -9, -15, 18, 30);
      for (let i = 0; i < 12; i++) fill(i % 2 ? "#23703f" : "#174f2e", -9, -15 + i * 2.5, 18, 2.5);
      blotch(60, "120,200,110", "4,40,18", 0.07, 3);
    } else if (name === "Padel") {
      fill("#0a1a36", -9, -15, 18, 30); fill("#174aae", -6.5, -13, 13, 26);
      blotch(50, "120,170,255", "4,18,70", 0.08, 3);
    } else if (name === "Basketball") {
      const tones = ["#c98d52", "#bf8147", "#d09a60", "#b87a42", "#c58a50"];
      for (let x = -9; x < 9; x += 0.3) for (let z = -15 - rnd() * 3; z < 15;) {
        const l = 2 + rnd() * 3; fill(tones[(rnd() * 5) | 0], x, z, 0.3, l); fill("rgba(60,28,8,.35)", x, z, 0.3, 0.025); z += l;
      }
      for (let x = -9; x < 9; x += 0.3) fill("rgba(60,28,8,.28)", x, -15, 0.02, 30);
      g.fillStyle = "#17382d"; g.beginPath(); g.rect(-9, -15, 18, 30); g.rect(-7, -13, 14, 26); g.fill("evenodd");
      fill("#d1491f", -2.3, 7.6, 4.6, 5.4); fill("#d1491f", -2.3, -13, 4.6, 5.4);
      g.beginPath(); g.arc(0, 0, 1.7, 0, 7); g.fill();
    } else if (name === "Volleyball") {
      fill("#d6b47c", -9, -15, 18, 30);
      blotch(240, "255,232,186", "150,108,58", 0.16, 1.5);
      blotch(500, "255,240,205", "120,84,44", 0.2, 0.35);
    } else {
      fill("#0e332b", -9, -15, 18, 30); fill("#226b4d", -6, -13, 12, 26);
      blotch(50, "190,230,150", "4,40,30", 0.07, 3);
    }
    // Fine grain.
    for (let i = 0; i < 9000; i++) fill(rnd() < 0.5 ? "rgba(255,255,255,.05)" : "rgba(0,0,0,.07)", (rnd() - 0.5) * W, (rnd() - 0.5) * L, 0.05, 0.05 + rnd() * 0.08);
    g.strokeStyle = list[name].line; g.lineWidth = LW; g.lineCap = "square";
    for (const [k, a, b, d, e, f] of list[name].lines) {
      g.beginPath();
      if (k === "l") { g.moveTo(a, b); g.lineTo(d, e); } else g.arc(a, b, d, e, f);
      g.stroke();
    }
    return c;
  }
  return { W, L, LW, list, names: Object.keys(list), paint, seeded };
})();
