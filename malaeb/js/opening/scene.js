// The 3D journey. One court, one ball and one camera move tied to the scroll:
//   0.00  the court floats in front of the name, lit in the sport's colour
//   0.20  camera rises over it, the centre opens like an iris, the ball drops in
//   0.42  below is a clock whose twelve hours are courts; the hand runs 7 to 10 PM
//   0.56  camera falls onto the ten o'clock court, which becomes a real pitch at night
//   0.78  the floodlights come on, camera walks up to the ball
//   0.94  the last bit of scroll takes the shot
// startScene(stage, options) returns { setSport, setProgress, view, ... }.
function startScene(stage, opt) {
  "use strict";
  const T = THREE, { W, L, LW, list, names, seeded } = Courts;
  const PI = Math.PI, V = (x, y, z) => new T.Vector3(x, y, z);
  const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x));
  const lerp = (a, b, t) => a + (b - a) * t;
  const ease = (t) => t * t * (3 - 2 * t);
  const span = (p, a, b) => clamp((p - a) / (b - a));     // 0..1 across a..b
  const ss = (p, a, b) => ease(span(p, a, b));

  const renderer = new T.WebGLRenderer({ antialias: true, powerPreference: "high-performance" });
  renderer.toneMapping = T.ACESFilmicToneMapping;
  renderer.toneMappingExposure = 1.05;
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = T.PCFSoftShadowMap;
  renderer.shadowMap.autoUpdate = false;
  const canvas = renderer.domElement;
  canvas.setAttribute("aria-hidden", "true");
  stage.appendChild(canvas);
  const maxAniso = Math.min(8, renderer.capabilities.getMaxAnisotropy());

  const scene = new T.Scene();
  const camera = new T.PerspectiveCamera(42, 1, 0.5, 2600);
  camera.rotation.order = "YXZ";

  // ---- shared values the shaders read ----
  const U = {
    hole: { value: 0 }, pool: { value: 1 }, spin: { value: 0 }, col: { value: new T.Color(list.Football.light) },
    beam: { value: 1 }, arena: { value: 0 }, glowDir: { value: V(0, 0, -1) }, glow: { value: 1 },
  };
  const HOLE = 3.1;

  // ---- small painted textures ----
  const tex = (c, srgb = true) => {
    const t = new T.CanvasTexture(c);
    if (srgb) t.colorSpace = T.SRGBColorSpace;
    t.anisotropy = maxAniso; return t;
  };
  const board = (w, h, f) => { const c = document.createElement("canvas"); c.width = w; c.height = h; f(c.getContext("2d"), w, h); return c; };
  const rnd = seeded(9);
  const detail = tex(board(256, 256, (g) => {
    const d = g.createImageData(256, 256);
    for (let i = 0; i < d.data.length; i += 4) { const v = 128 + (rnd() - 0.5) * 120; d.data[i] = d.data[i + 1] = d.data[i + 2] = v; d.data[i + 3] = 255; }
    g.putImageData(d, 0, 0);
  }), false);
  detail.wrapS = detail.wrapT = T.RepeatWrapping;
  const mesh = (n, lw, col, diag) => {
    const t = tex(board(128, 128, (g, w) => {
      g.strokeStyle = col; g.lineWidth = lw; const s = w / n;
      if (diag) for (let i = -n; i <= 2 * n; i++) { g.beginPath(); g.moveTo(i * s, 0); g.lineTo(i * s + w, w); g.moveTo(i * s, 0); g.lineTo(i * s - w, w); g.stroke(); }
      else for (let i = 0; i <= n; i++) { g.beginPath(); g.moveTo(i * s, 0); g.lineTo(i * s, w); g.moveTo(0, i * s); g.lineTo(w, i * s); g.stroke(); }
    }));
    t.wrapS = t.wrapT = T.RepeatWrapping; return t;
  };
  const netTex = mesh(4, 5, "#fff"), linkTex = mesh(4, 4, "#cfd8d2", true);
  const dotTex = tex(board(128, 128, (g) => {
    const k = g.createRadialGradient(64, 64, 0, 64, 64, 64);
    k.addColorStop(0, "rgba(255,255,255,1)"); k.addColorStop(0.18, "rgba(255,255,255,.55)"); k.addColorStop(0.5, "rgba(255,255,255,.12)"); k.addColorStop(1, "rgba(255,255,255,0)");
    g.fillStyle = k; g.fillRect(0, 0, 128, 128);
  }));

  // ---- reflections: a dark studio with a few light panels ----
  {
    const s = new T.Scene(), pm = new T.PMREMGenerator(renderer);
    const panel = (c, i, x, y, z, w, h) => { const m = new T.Mesh(new T.PlaneGeometry(w, h), new T.MeshBasicMaterial({ color: new T.Color(c).multiplyScalar(i), side: T.DoubleSide })); m.position.set(x, y, z); m.lookAt(0, 0, 0); s.add(m); };
    s.background = new T.Color(0x07110d);
    panel(0xffffff, 9, 0, 9, 3, 7, 3); panel(0xffffff, 6, -9, 4, -3, 2, 7); panel(0xdfffe9, 6, 9, 4, -3, 2, 7); panel(0x8fb7a6, 1.2, 0, 2, 11, 14, 3);
    scene.environment = pm.fromScene(s, 0.03).texture; pm.dispose();
  }

  // ---- materials ----
  // Everything that lies on the slab can open in the middle: an eight-sided
  // iris that turns as it widens, with a lit edge.
  function iris(mat, grain) {
    mat.onBeforeCompile = (s) => {
      Object.assign(s.uniforms, { uHole: U.hole, uPool: U.pool, uSpin: U.spin, uCol: U.col, uDet: { value: detail } });
      s.vertexShader = "varying vec3 vP;\n" + s.vertexShader.replace("#include <begin_vertex>", "#include <begin_vertex>\nvP=position;");
      s.fragmentShader = "varying vec3 vP;uniform float uHole,uSpin,uPool;uniform vec3 uCol;uniform sampler2D uDet;\n" + s.fragmentShader
        .replace("#include <map_fragment>", `#include <map_fragment>
          float rr=length(vP.xz),sg=.785398,aa=mod(atan(vP.z,vP.x)+uSpin+6.283185,sg)-sg*.5;
          float dd=mix(rr*cos(aa)/cos(sg*.5),rr,smoothstep(.55,1.,uHole/${HOLE.toFixed(2)}));
          if(dd<uHole)discard;
          vec2 pq=abs(vP.xz)-vec2(3.2,6.2);float pool=.2+1.02*exp(-dot(pq,pq)/34.)+.28*exp(-dot(vP.xz,vP.xz)/26.);
          diffuseColor.rgb*=mix(1.,pool,uPool);
          ${grain ? `diffuseColor.rgb*=1.+(texture2D(uDet,vP.xz*.9).r-.5)*${grain}+(texture2D(uDet,vP.xz*.21).r-.5)*${grain};` : ""}`)
        .replace("#include <emissivemap_fragment>", "#include <emissivemap_fragment>\ntotalEmissiveRadiance+=uCol*exp(-(dd-uHole)*2.4)*smoothstep(.02,.5,uHole)*3.;");
    };
    mat.customProgramCacheKey = () => "iris" + grain;
    return mat;
  }
  const std = (color, rough, metal, more) => new T.MeshStandardMaterial({ color, roughness: rough, metalness: metal, envMapIntensity: 0.7, ...more });
  const M = {
    white: std(0xf4f6f0, 0.35, 0.1), steel: std(0x8d9a94, 0.35, 0.85), dark: std(0x101a16, 0.45, 0.7),
    orange: std(0xff5b2e, 0.4, 0.1), slab: iris(std(0x0d1a15, 0.38, 0.75), 0),
    glass: new T.MeshPhysicalMaterial({ color: 0xbfe0ff, roughness: 0.04, metalness: 0, transparent: true, opacity: 0.16, envMapIntensity: 2.2, side: T.DoubleSide, depthWrite: false }),
    net: (rx, ry, o = 0.75) => { const t = netTex.clone(); t.repeat.set(rx, ry); return new T.MeshStandardMaterial({ map: t, transparent: true, opacity: o, side: T.DoubleSide, depthWrite: false, roughness: 0.9 }); },
    link: (rx, ry, o = 0.5) => { const t = linkTex.clone(); t.repeat.set(rx, ry); return new T.MeshStandardMaterial({ map: t, transparent: true, opacity: o, side: T.DoubleSide, depthWrite: false, roughness: 0.6, metalness: 0.4 }); },
    led: new T.MeshBasicMaterial({ toneMapped: false }), lamp: new T.MeshBasicMaterial({ color: 0xffffff, toneMapped: false }),
  };

  const box = (g, m, w, h, d, x, y, z, shadow = true) => { const o = new T.Mesh(new T.BoxGeometry(w, h, d), m); o.position.set(x, y, z); o.castShadow = shadow; g.add(o); return o; };
  const plane = (g, m, w, h, x, y, z, ry = 0, rx = 0) => { const o = new T.Mesh(new T.PlaneGeometry(w, h), m); o.position.set(x, y, z); o.rotation.set(rx, ry, 0, "YXZ"); g.add(o); return o; };
  const tube = (g, m, r, a, b) => {
    const A = V(...a), B = V(...b), o = new T.Mesh(new T.CylinderGeometry(r, r, A.distanceTo(B), 12), m);
    o.position.copy(A).add(B).multiplyScalar(0.5);
    o.quaternion.setFromUnitVectors(V(0, 1, 0), B.sub(A).normalize()); o.castShadow = true; g.add(o); return o;
  };
  function merge(parts) {                                   // [geometry already placed] into one
    let n = 0, k = 0; for (const p of parts) { n += p.attributes.position.count; k += p.index.count; }
    const pos = new Float32Array(n * 3), nor = new Float32Array(n * 3), uv = new Float32Array(n * 2), idx = new Uint32Array(k);
    let o = 0, q = 0;
    for (const p of parts) {
      pos.set(p.attributes.position.array, o * 3); nor.set(p.attributes.normal.array, o * 3); uv.set(p.attributes.uv.array, o * 2);
      for (let i = 0; i < p.index.count; i++) idx[q++] = p.index.array[i] + o;
      o += p.attributes.position.count; p.dispose();
    }
    const g = new T.BufferGeometry();
    g.setAttribute("position", new T.BufferAttribute(pos, 3)); g.setAttribute("normal", new T.BufferAttribute(nor, 3));
    g.setAttribute("uv", new T.BufferAttribute(uv, 2)); g.setIndex(new T.BufferAttribute(idx, 1)); return g;
  }

  // ---- the courts ----
  const surface = {};                                       // painted once, shared with the clock
  for (const n of names) surface[n] = tex(Courts.paint(n, 56));

  function buildCourt(name) {
    const g = new T.Group(), c = list[name], sink = new T.Group();
    const top = new T.Mesh(new T.PlaneGeometry(W, L, 1, 1).rotateX(-PI / 2),
      iris(new T.MeshStandardMaterial({ map: surface[name], roughness: name === "Basketball" ? 0.32 : 0.88, envMapIntensity: name === "Basketball" ? 0.55 : 0.25 }),
        { Football: 0.55, Volleyball: 0.4, Basketball: 0.06, Padel: 0.22, Tennis: 0.22 }[name]));
    top.receiveShadow = true; g.add(top);
    // The lines again as real shapes, so they stay sharp when the camera is at grass height.
    const parts = c.lines.map(([k, a, b, d, e, f]) => {
      if (k === "a") return new T.RingGeometry(Math.max(0, d - LW / 2), d + LW / 2, 72, 1, -f, f - e).rotateX(-PI / 2).translate(a, 0.012, b);
      const len = Math.hypot(d - a, e - b);
      return new T.PlaneGeometry(len + LW, LW).rotateX(-PI / 2).rotateY(-Math.atan2(e - b, d - a)).translate((a + d) / 2, 0.012, (b + e) / 2);
    });
    const lines = new T.Mesh(merge(parts), iris(new T.MeshStandardMaterial({ color: c.line, roughness: 0.8, envMapIntensity: 0.3, polygonOffset: true, polygonOffsetFactor: -2, polygonOffsetUnits: -2 }), 0.12));
    lines.receiveShadow = true; g.add(lines);

    const net = (w, y0, y1, n) => {                         // a net across the middle
      plane(sink, M.net(w * 1.1, (y1 - y0) * 1.1, 0.7), w, y1 - y0, 0, (y0 + y1) / 2, 0);
      box(sink, M.white, w, 0.12, 0.04, 0, y1, 0);
      for (const s of [-1, 1]) tube(sink, M.steel, n, [s * w / 2, 0, 0], [s * w / 2, y1 + 0.1, 0]);
    };
    if (name === "Football") for (const s of [1, -1]) {
      const z = 13 * s, b = z + 1.5 * s, x = 2.1, h = 2.35, r = 0.075;
      tube(g, M.white, r, [-x, 0, z], [-x, h, z]); tube(g, M.white, r, [x, 0, z], [x, h, z]); tube(g, M.white, r, [-x - r, h, z], [x + r, h, z]);
      for (const q of [-x, x]) { tube(g, M.steel, 0.035, [q, h, z], [q, h, z + 0.7 * s]); tube(g, M.steel, 0.035, [q, h, z + 0.7 * s], [q, 0, b]); tube(g, M.steel, 0.035, [q, 0.03, z], [q, 0.03, b]); }
      tube(g, M.steel, 0.035, [-x, 0.03, b], [x, 0.03, b]);
      const tilt = Math.atan2(0.8, h);
      plane(g, M.net(5, 3), 2 * x, Math.hypot(h, 0.8), 0, h / 2, z + 1.1 * s, 0, tilt * -s);
      plane(g, M.net(5, 0.8), 2 * x, 0.7, 0, h, z + 0.35 * s, 0, -PI / 2);
      for (const q of [-x, x]) plane(g, M.net(1.3, 2.6), 1.1, h, q, h / 2, z + 0.55 * s, PI / 2);
    }
    if (name === "Padel") {
      net(13, 0.04, 1.15, 0.06);
      const h = 3.7;
      for (const s of [1, -1]) {
        plane(g, M.glass, 13, h, 0, h / 2, 13 * s);
        for (let i = -3; i <= 3; i++) tube(g, M.dark, 0.05, [i * 13 / 6, 0, 13 * s], [i * 13 / 6, h + 1.1, 13 * s]);
        plane(g, M.link(9, 0.8), 13, 1.1, 0, h + 0.55, 13 * s); tube(g, M.dark, 0.05, [-6.5, h + 1.1, 13 * s], [6.5, h + 1.1, 13 * s]);
        for (const q of [-6.5, 6.5]) {
          plane(g, M.glass, 4.6, h, q, h / 2, 10.7 * s, PI / 2);
          plane(g, M.link(4.6, 2.4), 6.2, h, q, h / 2, 5.3 * s, PI / 2);
          for (const z of [10.7, 8.4, 5.3, 2.2]) tube(g, M.dark, 0.05, [q, 0, z * s], [q, h, z * s]);
          tube(g, M.dark, 0.05, [q, h, 13 * s], [q, h, 2.2 * s]);
        }
      }
    }
    if (name === "Basketball") for (const s of [1, -1]) {
      const z = 12 * s;
      box(g, M.dark, 1.1, 0.5, 1.6, 0, 0.25, 14.2 * s); tube(g, M.dark, 0.14, [0, 0.4, 14.2 * s], [0, 3.3, 13.9 * s]); tube(g, M.dark, 0.1, [0, 3.3, 13.9 * s], [0, 3.5, z + 0.1 * s]);
      box(g, new T.MeshStandardMaterial({ color: 0xffffff, transparent: true, opacity: 0.3, roughness: 0.05, envMapIntensity: 1.5 }), 1.9, 1.15, 0.05, 0, 3.6, z);
      for (const [w, hh, y] of [[1.95, 1.2, 3.6], [0.62, 0.48, 3.42]]) { const f = z - 0.05 * s; for (const q of [-1, 1]) { box(g, M.white, 0.05, hh, 0.03, q * w / 2, y, f); box(g, M.white, w, 0.05, 0.03, 0, y + q * hh / 2, f); } }
      const rim = new T.Mesh(new T.TorusGeometry(0.33, 0.028, 10, 36).rotateX(PI / 2), M.orange); rim.position.set(0, 3.05, 11.5 * s); rim.castShadow = true; g.add(rim);
      const nt = new T.Mesh(new T.CylinderGeometry(0.32, 0.2, 0.5, 20, 1, true), M.net(4, 1, 0.9)); nt.position.set(0, 2.8, 11.5 * s); g.add(nt);
    }
    if (name === "Volleyball") { net(13, 1.75, 2.95, 0.09); for (const s of [-1, 1]) tube(sink, M.orange, 0.03, [s * 6, 1.75, 0], [s * 6, 3.8, 0]); }
    if (name === "Tennis") { net(13, 0.03, 1.2, 0.07); box(sink, M.white, 0.1, 1.15, 0.05, 0, 0.6, 0); }
    g.add(sink); g.userData.sink = sink;
    return g;
  }

  // root: where the court stands. pivot: turns when the sport changes.
  const root = new T.Group(), pivot = new T.Group(); root.add(pivot); scene.add(root);
  const built = {}; let sport = null;
  const slab = new T.Mesh(merge([new T.BoxGeometry(W + 0.3, 1.5, L + 0.3).translate(0, -0.78, 0)]), M.slab); pivot.add(slab);
  const led = new T.Mesh(merge([[W + 0.36, 0.08, 0, L / 2 + 0.16], [W + 0.36, 0.08, 0, -L / 2 - 0.16], [0.08, L + 0.36, W / 2 + 0.16, 0], [0.08, L + 0.36, -W / 2 - 0.16, 0]]
    .map(([w, d, x, z]) => new T.BoxGeometry(w, 0.09, d).translate(x, -0.42, z))), M.led); pivot.add(led);
  const shaftMat = new T.ShaderMaterial({ side: T.BackSide, uniforms: U, vertexShader: "varying float h;void main(){h=position.y;gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}",
    fragmentShader: "varying float h;uniform vec3 col;void main(){float b=smoothstep(.12,.0,abs(fract(-h*1.35)-.5)-.02);gl_FragColor=vec4(col*(.1+b*.95),1.);}" });
  const shaft = new T.Mesh(new T.CylinderGeometry(HOLE, HOLE, 1.5, 64, 1, true).translate(0, -0.78, 0), shaftMat); pivot.add(shaft);

  // ---- floodlights ----
  const masts = new T.Group(); pivot.add(masts);
  const beamMat = (on) => new T.ShaderMaterial({ transparent: true, depthWrite: false, blending: T.AdditiveBlending, side: T.DoubleSide, uniforms: { beam: U.beam, on },
    vertexShader: "varying float v;varying vec3 n,e;void main(){v=uv.y;vec4 m=modelViewMatrix*vec4(position,1.);n=normalize(normalMatrix*normal);e=normalize(-m.xyz);gl_Position=projectionMatrix*m;}",
    fragmentShader: "varying float v;varying vec3 n,e;uniform float beam,on;void main(){float a=pow(v,2.6)*pow(abs(dot(n,e)),1.6)*beam*on*.34;gl_FragColor=vec4(vec3(.93,1.,.95)*a,1.);}" });
  const flood = [];
  for (const [sx, sz] of [[-1, -1], [1, -1], [-1, 1], [1, 1]]) {
    const x = 8.35 * sx, z = 11.6 * sz, h = 10.5, on = { value: 1 };
    tube(masts, M.steel, 0.13, [x, 0, z], [x, h, z]); box(masts, M.dark, 0.6, 0.25, 0.6, x, 0.12, z);
    const head = new T.Group(); head.position.set(x, h, z); head.lookAt(-1.2 * sx, 0, 2.5 * sz); masts.add(head);
    box(head, M.dark, 2.3, 1.35, 0.18, 0, 0, 0);
    const lamps = []; for (let i = 0; i < 4; i++) for (let j = 0; j < 2; j++) lamps.push(new T.CircleGeometry(0.22, 20).translate(-0.81 + i * 0.54, j * 0.58 - 0.29, 0.11));
    const lm = new T.Mesh(merge(lamps), M.lamp.clone()); head.add(lm);
    const beam = new T.Mesh(new T.CylinderGeometry(0.75, 5.4, 16, 40, 1, true).translate(0, -8, 0).rotateX(-PI / 2), beamMat(on)); beam.renderOrder = 5; head.add(beam);
    const halo = new T.Sprite(new T.SpriteMaterial({ map: dotTex, blending: T.AdditiveBlending, depthWrite: false, transparent: true, toneMapped: false })); halo.position.set(0, 0, 0.5); halo.scale.setScalar(6.5); halo.renderOrder = 6; head.add(halo);
    flood.push({ on, lm, halo });
  }

  const hemi = new T.HemisphereLight(0xcfe8dc, 0x0a1a14, 0.5); scene.add(hemi);
  const key = new T.DirectionalLight(0xfffbf0, 3); key.position.set(-9, 22, 10); key.castShadow = true;
  key.shadow.mapSize.set(2048, 2048); key.shadow.bias = -0.0006; key.shadow.normalBias = 0.03; key.shadow.radius = 3;
  Object.assign(key.shadow.camera, { left: -20, right: 20, top: 20, bottom: -20, near: 2, far: 60 });
  const rim = new T.DirectionalLight(0xffffff, 3); rim.position.set(7, 7, -16);
  const rim2 = new T.DirectionalLight(0xffffff, 1.4); rim2.position.set(-14, 3, -6);
  root.add(key, key.target, rim, rim.target, rim2, rim2.target);

  // ---- the ball: each pattern is worked out per pixel on the sphere ----
  const ballTex = (name) => {
    const w = 512, h = 256, f = 1.618034, C = [];
    if (name === "Football") {
      const add = (x, y, z, p) => { const l = Math.hypot(x, y, z); C.push([x / l, y / l, z / l, p]); };
      for (const a of [-1, 1]) for (const b of [-1, 1]) { add(0, a, b * f, 1); add(a, b * f, 0, 1); add(a * f, 0, b, 1); add(0, a / f, b * f, 0); add(a / f, b * f, 0, 0); add(a * f, 0, b / f, 0); for (const c of [-1, 1]) add(a, b, c, 0); }
    }
    return tex(board(w, h, (g) => {
      const d = g.createImageData(w, h);
      for (let j = 0; j < h; j++) for (let i = 0; i < w; i++) {
        const th = (i / w) * 2 * PI, ph = ((j + 0.5) / h) * PI, x = Math.sin(ph) * Math.cos(th), y = Math.cos(ph), z = Math.sin(ph) * Math.sin(th);
        let c, seam = 0; const mix = (s) => clamp(s);
        if (name === "Football") {
          let a = -9, b = -9, p = 0;
          for (const q of C) { const v = x * q[0] + y * q[1] + z * q[2] - (q[3] ? 0.018 : 0); if (v > a) { b = a; a = v; p = q[3]; } else if (v > b) b = v; }
          c = p ? [16, 38, 31] : [246, 248, 242]; seam = mix(1 - (a - b) / 0.014) * 0.7;
        } else if (name === "Basketball") {
          c = [214, 98, 34]; const k = Math.abs(x) - 0.62 + 0.35 * y * y;
          seam = Math.max(mix(1 - Math.abs(y) / 0.022), mix(1 - Math.abs(z) / 0.022), mix(1 - Math.abs(k) / 0.024)) * 0.92;
          const n = Math.sin(i * 1.9) * Math.sin(j * 1.9) * 9; c = c.map((v) => v + n);
        } else if (name === "Volleyball") {
          const ax = Math.abs(x), ay = Math.abs(y), az = Math.abs(z); let u, v, m;
          if (ax >= ay && ax >= az) { u = y / ax; m = 0; } else if (ay >= az) { u = z / ay; m = 1; } else { u = x / az; m = 2; }
          v = (u + 1) * 1.5; const q = Math.floor(v), e = Math.min(v - q, q + 1 - v);
          c = q === 1 ? [132, 83, 245] : [246, 246, 240]; if ((m + q) % 4 === 3) c = [216, 251, 79];
          const s = [ax, ay, az].sort((a, b) => b - a); seam = Math.max(mix(1 - e / 0.03), mix(1 - (s[0] - s[1]) / 0.025)) * 0.55;
        } else {
          c = [206, 232, 62]; const e = Math.abs(y - 0.55 * Math.sin(2 * th) * (1 - y * y * 0.3));
          const s = mix((0.075 - e) / 0.03); c = c.map((v, n) => lerp(v + (rnd() - 0.5) * 26, [250, 250, 244][n], s));
        }
        const o = (j * w + i) * 4; for (let n = 0; n < 3; n++) d.data[o + n] = c[n] * (1 - seam) + 18 * seam; d.data[o + 3] = 255;
      }
      g.putImageData(d, 0, 0);
    }));
  };
  const ballTexes = {};
  const ball = new T.Mesh(new T.SphereGeometry(1, 48, 32), new T.MeshStandardMaterial({ roughness: 0.42, envMapIntensity: 0.9 })); scene.add(ball);
  const blob = new T.Mesh(new T.PlaneGeometry(1, 1).rotateX(-PI / 2), new T.MeshBasicMaterial({ map: dotTex, color: 0x000000, transparent: true, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -4, polygonOffsetUnits: -4 })); blob.renderOrder = 2; scene.add(blob);

  // ---- behind everything ----
  const dome = new T.Mesh(new T.SphereGeometry(1200, 32, 20), new T.ShaderMaterial({ side: T.BackSide, depthWrite: false, depthTest: false, uniforms: U,
    vertexShader: "varying vec3 d;void main(){d=normalize(position);gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}",
    fragmentShader: `varying vec3 d;uniform vec3 col,glowDir;uniform float arena,glow;
      float h(vec2 p){return fract(sin(dot(p,vec2(12.99,78.23)))*43758.5);}
      void main(){vec3 n=normalize(d);float g=max(0.,dot(n,glowDir));
        vec3 a=vec3(.012,.035,.027)+col*(pow(g,60.)*.26+pow(g,9.)*.07)*glow;
        float y=max(0.,n.y);vec3 b=mix(vec3(.04,.095,.085),vec3(.008,.03,.034),pow(y,.42))+col*.05*exp(-y*9.);
        vec2 q=vec2(atan(n.z,n.x)*70.,n.y*90.),c=floor(q);float s=h(c);b+=step(.985,s)*smoothstep(.22,.0,length(fract(q)-.5))*smoothstep(.12,.5,n.y)*.55*fract(s*331.);
        gl_FragColor=vec4(mix(a,b,arena)+(h(gl_FragCoord.xy)-.5)/170.,1.);}` }));
  dome.renderOrder = -10; dome.frustumCulled = false; scene.add(dome);

  // ---- the name, standing behind the court ----
  const word = new T.Mesh(new T.PlaneGeometry(1, 1), new T.MeshBasicMaterial({ transparent: true, toneMapped: false, depthWrite: false })); word.renderOrder = -5; scene.add(word);
  let wordAspect = 2;
  function setWord(text, font) {
    const c = board(8, 8, (g) => { g.font = font; const m = g.measureText(text), l = m.actualBoundingBoxLeft, r = m.actualBoundingBoxRight, a = m.actualBoundingBoxAscent, b = m.actualBoundingBoxDescent;
      g.canvas.width = Math.ceil(l + r) + 16; g.canvas.height = Math.ceil(a + b) + 16; const k = g.canvas.getContext("2d"); k.font = font; k.fillStyle = "#f1f3ec"; k.fillText(text, l + 8, a + 8); });
    word.material.map?.dispose(); word.material.map = tex(c); word.material.needsUpdate = true; wordAspect = c.width / c.height; layout();
  }

  // ---- light rings the camera falls through ----
  const rings = new T.Group(); scene.add(rings);
  const ringMat = new T.MeshBasicMaterial({ transparent: true, blending: T.AdditiveBlending, depthWrite: false, toneMapped: false });
  for (let i = 0; i < 7; i++) { const m = new T.Mesh(new T.TorusGeometry(1, 0.007, 6, 90).rotateX(PI / 2), ringMat); rings.add(m); }

  // ---- the clock of courts ----
  const R = 57, HOUR = 10, dial = new T.Group(); scene.add(dial);
  const at = (h) => (h / 12) * 2 * PI, slot = V(Math.sin(at(HOUR)) * R, 0, -Math.cos(at(HOUR)) * R), turn = -at(HOUR) + 2 * PI;
  const hours = [], numeral = (n) => tex(board(256, 256, (g) => { g.font = "400 210px Anton, Impact, sans-serif"; g.textAlign = "center"; g.textBaseline = "middle"; g.fillStyle = "#fff"; g.fillText(n, 128, 138); }));
  const slabGeo = new T.PlaneGeometry(W, L).rotateX(-PI / 2), sideGeo = new T.PlaneGeometry(W + 1, L + 1).rotateX(-PI / 2);
  for (let h = 1; h <= 12; h++) {
    const g = new T.Group(); g.position.set(Math.sin(at(h)) * R, 0, -Math.cos(at(h)) * R); g.rotation.y = -at(h);
    const face = new T.Mesh(slabGeo, new T.MeshBasicMaterial({ toneMapped: false })), edge = new T.Mesh(sideGeo, new T.MeshBasicMaterial({ toneMapped: false }));
    edge.position.y = -0.4; g.add(edge, face); dial.add(g);
    const num = new T.Mesh(new T.PlaneGeometry(12, 12).rotateX(-PI / 2), new T.MeshBasicMaterial({ map: numeral(h), transparent: true, toneMapped: false, depthWrite: false }));
    num.position.set(Math.sin(at(h)) * 32, 0.1, -Math.cos(at(h)) * 32); dial.add(num);
    hours.push({ h, g, face, edge, num, name: names[(h + 2) % 5] });
  }
  const floor = new T.Mesh(new T.PlaneGeometry(900, 900).rotateX(-PI / 2), new T.ShaderMaterial({ uniforms: { ...U, k: { value: 0 } }, vertexShader: "varying vec2 q;void main(){q=position.xz;gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}",
    fragmentShader: `varying vec2 q;uniform vec3 col;uniform float k;float h(vec2 p){return fract(sin(dot(p,vec2(12.99,78.23)))*43758.5);}
      void main(){float r=length(q),a=atan(q.x,-q.y);vec3 c=vec3(.012,.035,.027)+col*.17*exp(-r*r/3600.);
        float tk=smoothstep(.012,.004,abs(fract(a/6.283185*60.+.5)-.5)/60.*6.283)*step(77.,r)*step(r,79.5);
        c+=col*.5*(smoothstep(.35,.0,abs(r-76.))+tk);c+=col*.16*smoothstep(.3,.0,abs(r-22.));
        gl_FragColor=vec4(c*k+(h(gl_FragCoord.xy)-.5)/170.,1.);}` })); floor.position.y = -1; dial.add(floor);
  const hand = (len, w) => { const m = new T.Mesh(new T.PlaneGeometry(w, len).rotateX(-PI / 2).translate(0, 0, -len / 2), new T.MeshBasicMaterial({ color: 0xf1f3ec, transparent: true, toneMapped: false })), g = new T.Group(); g.add(m); g.position.y = 0.6; dial.add(g); g.userData.m = m; return g; };
  const hourHand = hand(26, 2.2), minHand = hand(38, 0.9);

  // ---- the pitch at night: ground, fence, boards, palms, city ----
  const arena = new T.Group(); arena.position.copy(slot); arena.rotation.y = turn; scene.add(arena);
  const ground = new T.Mesh(new T.CircleGeometry(420, 48).rotateX(-PI / 2), new T.ShaderMaterial({ uniforms: { ...U, k: { value: 0 }, lit: { value: 0 } }, vertexShader: "varying vec2 q;void main(){q=position.xz;gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}",
    fragmentShader: `varying vec2 q;uniform vec3 col;uniform float k,lit;float h(vec2 p){return fract(sin(dot(p,vec2(12.99,78.23)))*43758.5);}
      void main(){float r=length(q*vec2(1.,.7));vec3 c=vec3(.03,.055,.05)*(.75+.25*h(floor(q*9.)))+vec3(.2,.25,.22)*lit*exp(-r*r/420.)+col*.05*exp(-r*r/3000.);
        c=mix(c,vec3(.035,.075,.066),smoothstep(30.,80.,r));c=mix(c,vec3(.04,.095,.085)+col*.05,smoothstep(110.,400.,length(q)));gl_FragColor=vec4(c*k,1.);}` })); ground.position.y = -0.5; arena.add(ground);
  {
    const x = 11, z = 17.5, h = 4.6;
    plane(arena, M.link(26, 5, 0.32), 2 * x, h, 0, h / 2 - 0.5, -z);
    for (const s of [-1, 1]) plane(arena, M.link(40, 5, 0.32), 34, h, s * x, h / 2 - 0.5, -0.5, PI / 2);
    for (let i = -4; i <= 4; i++) tube(arena, M.dark, 0.06, [i * x / 4, -0.5, -z], [i * x / 4, h - 0.5, -z]).castShadow = false;
    for (const s of [-1, 1]) { for (let i = 0; i < 9; i++) tube(arena, M.dark, 0.06, [s * x, -0.5, -z + i * 4.25], [s * x, h - 0.5, -z + i * 4.25]).castShadow = false; tube(arena, M.dark, 0.05, [s * x, h - 0.5, -z], [s * x, h - 0.5, 16.5]).castShadow = false; }
    tube(arena, M.dark, 0.05, [-x, h - 0.5, -z], [x, h - 0.5, -z]).castShadow = false;
  }
  let boards = null;
  function setBoards(text, font) {
    if (boards) { arena.remove(boards); boards.material.map.dispose(); }
    const t = tex(board(2048, 128, (g, w, h) => { g.fillStyle = "#0b231b"; g.fillRect(0, 0, w, h); g.font = font; g.fillStyle = "#d8fb4f"; g.textAlign = "center"; g.textBaseline = "middle"; for (let i = 0; i < 6; i++) g.fillText(text, (i + 0.5) * w / 6, h * 0.52); }));
    boards = new T.Mesh(new T.PlaneGeometry(20, 1.25), new T.MeshBasicMaterial({ map: t, toneMapped: false })); boards.position.set(0, 0.2, -17.2); arena.add(boards);
  }
  const winTex = tex(board(256, 512, (g, w, h) => { g.fillStyle = "#0a1a18"; g.fillRect(0, 0, w, h); for (let y = 0; y < 32; y++) for (let x = 0; x < 16; x++) { const r = rnd(); g.fillStyle = r < 0.13 ? `rgba(255,214,150,${0.25 + rnd() ** 2 * 0.75})` : r < 0.19 ? `rgba(190,235,225,${0.3 + rnd() * 0.45})` : "rgba(24,48,45,.6)"; g.fillRect(x * 16 + 4, y * 16 + 5, 8, 6); } }));
  winTex.wrapS = winTex.wrapT = T.RepeatWrapping;
  {
    const parts = [], tips = [];
    for (let i = 0; i < 120; i++) {
      const a = rnd() * 2 * PI, r = 95 + rnd() * 150, w = 8 + rnd() * 12, d = 8 + rnd() * 12, tall = rnd() ** 3, h = 7 + rnd() * 14 + tall * 48;
      const g = new T.BoxGeometry(w, h, d), uv = g.attributes.uv, ox = (rnd() * 16 | 0) / 16, oy = (rnd() * 32 | 0) / 32;
      for (let k = 0; k < uv.count; k++) { const flat = k >= 8 && k < 16; uv.setXY(k, flat ? 0 : uv.getX(k) * Math.round(w / 0.8) / 16 + ox, flat ? 0 : uv.getY(k) * Math.round(h / 1.15) / 32 + oy); }
      g.rotateY(rnd() * 0.5); g.translate(Math.sin(a) * r, h / 2 - 0.5, Math.cos(a) * r); parts.push(g);
      if (h > 38) tips.push([Math.sin(a) * r, h + 1, Math.cos(a) * r]);
    }
    const city = new T.Mesh(merge(parts), new T.MeshBasicMaterial({ map: winTex, toneMapped: false }));
    city.material.onBeforeCompile = (s) => {                // far towers melt into the night haze
      s.uniforms.uCol = U.col; s.vertexShader = "varying float vD,vY;\n" + s.vertexShader.replace("#include <project_vertex>", "#include <project_vertex>\nvD=-mvPosition.z;vY=position.y;");
      s.fragmentShader = "varying float vD,vY;uniform vec3 uCol;\n" + s.fragmentShader.replace("#include <dithering_fragment>", "gl_FragColor.rgb=mix(gl_FragColor.rgb,vec3(.045,.105,.094)+uCol*.06,smoothstep(60.,290.,vD)*.8);gl_FragColor.rgb=mix(gl_FragColor.rgb,vec3(.035,.075,.066),exp(-max(vY,0.)*.13));");
    };
    arena.add(city);
    for (const t of tips) { const s = new T.Sprite(new T.SpriteMaterial({ map: dotTex, color: 0xff5b2e, blending: T.AdditiveBlending, transparent: true, depthWrite: false, toneMapped: false })); s.position.set(...t); s.scale.setScalar(4); arena.add(s); }
    // Palms: painted once, planted as flat cut-outs facing the pitch.
    const palm = tex(board(256, 512, (g) => {
      g.strokeStyle = "#0a1a14"; g.lineCap = "round"; g.lineWidth = 13; g.beginPath(); g.moveTo(124, 512); g.quadraticCurveTo(136, 330, 128, 128); g.stroke();
      for (let i = 0; i < 17; i++) {
        const a = -PI * 1.12 + (i / 16) * PI * 1.24, l = 92 + rnd() * 26, ex = 128 + Math.cos(a) * l, ey = 122 + Math.sin(a) * l * 0.75 + 34, cx = 128 + Math.cos(a) * l * 0.55, cy = 122 + Math.sin(a) * l - 12;
        g.lineWidth = 3; g.strokeStyle = i % 2 ? "#0a1d17" : "#10291f"; g.beginPath(); g.moveTo(128, 124); g.quadraticCurveTo(cx, cy, ex, ey); g.stroke();
        for (let t = 0.15; t < 1; t += 0.03) { const u = 1 - t, x = u * u * 128 + 2 * u * t * cx + t * t * ex, y = u * u * 124 + 2 * u * t * cy + t * t * ey, q = 21 * Math.sin(PI * (0.15 + t * 0.8)); g.lineWidth = 1.9; g.beginPath(); g.moveTo(x, y); g.lineTo(x + Math.cos(a) * 9, y + q); g.moveTo(x, y); g.lineTo(x + Math.cos(a) * 13, y - q * 0.3); g.stroke(); }
      }
    }));
    const pm = new T.MeshBasicMaterial({ map: palm, transparent: true, alphaTest: 0.35, toneMapped: false, side: T.DoubleSide });
    for (const [x, z, s] of [[-7, -25, 1], [4.5, -27, 1.15], [11, -24, 0.9], [-14, -22, 1.1], [-15, -10, 1], [15, -13, 1.1], [-15, 3, 0.95], [16, 0, 1], [20, -26, 1.2], [-22, -28, 1.2], [-1.5, -36, 1.05]]) { const m = plane(arena, pm, 6 * s, 12 * s, x, 6 * s - 0.5, z, x > 12 ? -0.8 : x < -12 ? 0.8 : 0); m.renderOrder = -1; }
  }
  // Grass blades around the spot, only for football and only up close.
  const blades = new T.InstancedMesh(new T.BufferGeometry(), new T.MeshBasicMaterial({ side: T.DoubleSide, vertexColors: true, toneMapped: false }), 15000);
  {
    const g = blades.geometry; g.setAttribute("position", new T.BufferAttribute(new Float32Array([-0.013, 0, 0, 0.013, 0, 0, 0.004, 0.105, 0.02]), 3));
    g.setAttribute("normal", new T.BufferAttribute(new Float32Array([0, 1, 0, 0, 1, 0, 0, 1, 0]), 3)); g.setAttribute("color", new T.BufferAttribute(new Float32Array([0.62, 0.66, 0.6, 0.62, 0.66, 0.6, 1.3, 1.25, 1.15]), 3));
    const m = new T.Matrix4(), q = new T.Quaternion(), e = new T.Euler(), c = new T.Color();
    for (let i = 0; i < 15000; i++) {
      const z = 4.4 - 8.5 * rnd() ** 1.35, x = (rnd() - 0.5) * 6; e.set((rnd() - 0.5) * 0.7, rnd() * PI, (rnd() - 0.5) * 0.7); q.setFromEuler(e); const k = (0.55 + rnd() * 0.75) * clamp((3 - Math.abs(x)) * 1.2) * clamp((z + 4.1) / 2.2);
      m.compose(V(x, 0, z), q, V(1, k, 1)); blades.setMatrixAt(i, m);
      const white = Math.abs(z) < 0.07 || Math.abs(Math.hypot(x, z) - 3) < 0.07, dark = Math.floor((z + 15) / 2.5) % 2;
      c.set(white ? 0xe8eee0 : dark ? 0x3f9f58 : 0x24703f).multiplyScalar(0.82 + rnd() * 0.36); blades.setColorAt(i, c);
    }
    blades.frustumCulled = false; arena.add(blades);
  }
  // Dust in the light.
  const dust = new T.Points(new T.BufferGeometry(), new T.PointsMaterial({ map: dotTex, size: 0.16, transparent: true, opacity: 0.5, blending: T.AdditiveBlending, depthWrite: false, toneMapped: false }));
  { const a = new Float32Array(900); for (let i = 0; i < 300; i++) a.set([(rnd() - 0.5) * 24, rnd() * 13, (rnd() - 0.5) * 34], i * 3); dust.geometry.setAttribute("position", new T.BufferAttribute(a, 3)); root.add(dust); }

  // ---------------------------------------------------------------- the camera path
  let HY = 500, HD = 400, HT = 50, tanH = 0.2, tanV = 0.4, heroD = 60, K = [], slopes = [];
  const fit = (w, h) => Math.max(w / 2 / tanH, h / 2 / tanV);
  const ELEV = 0.5;
  // Where each sport's last scene starts and where its ball ends up (pitch coordinates).
  const SHOT = {
    Football: { from: [0, 0.24, 0], to: [1.45, 1.85, -13.7], up: 1.0, cam: [0, 1.25, 4.6], look: -0.03, r: 0.24 },
    Basketball: { from: [0, 1.75, -4.4], to: [0, 2.7, -11.5], up: 2.9, cam: [0, 1.95, -0.6], look: 0.07, r: 0.24 },
    Tennis: { from: [0.3, 1.15, 6], to: [-1.8, 0.14, -9.5], up: 1.5, cam: [0, 1.75, 10], look: -0.05, r: 0.14 },
    Padel: { from: [0.3, 1.1, 6], to: [-1.8, 0.14, -9.5], up: 1.5, cam: [0, 1.75, 10], look: -0.04, r: 0.14 },
    Volleyball: { from: [0.2, 2.1, 4.6], to: [1.6, 0.26, -8.5], up: 3.2, cam: [0, 1.8, 9.4], look: 0.06, r: 0.26 },
  };
  const toWorld = (x, y, z) => V(x, y, z).applyAxisAngle(V(0, 1, 0), turn).add(slot);
  function layout() {
    const w = stage.clientWidth || 1, h = stage.clientHeight || 1, asp = w / h;
    camera.aspect = asp; tanV = Math.tan(21 * PI / 180); tanH = tanV * asp;
    HD = fit(162, 166); HY = HD * 1.3; HT = fit(21, 34); heroD = Math.max(fit(32.5, 34), 38);
    const S = SHOT[sport || "Football"], wide = asp > 1;
    const lift = wide ? -2.6 : 0.2, orbit = (d, e, l = lift) => [0, HY + l + d * Math.sin(e), d * Math.cos(e), 0, -e];
    K = [[0, ...orbit(heroD, ELEV), 42], [0.08, ...orbit(heroD * 0.93, ELEV + 0.08), 42], [0.15, ...orbit(HT * 0.96, 1.15, 0.5), 42],
      [0.2, 0, HY + HT * 0.8, 0, 0, -PI / 2, 42], [0.27, 0, HY + 13, 0, 0, -PI / 2, 42], [0.31, 0, HY + 0.5, 0, 0, -PI / 2, 46], [0.35, 0, HY * 0.93, 0, 0, -PI / 2, 46],
      [0.43, 0, HD, 0, 0, -PI / 2, 42], [0.56, 0, HD * 0.94, 0, 0.1, -PI / 2, 42]];
    const h0 = HD * 0.94, h1 = fit(17, 27);
    for (let i = 1; i <= 6; i++) { const t = i / 6, e = Math.sin(t * PI / 2) * 0.35 + t * 0.65, y = h0 * (h1 / h0) ** e, f = (h0 - y) / (h0 - h1); K.push([0.56 + 0.17 * t, slot.x * f, y, slot.z * f, lerp(0.1, turn, ease(t)), -PI / 2, 42]); }
    const local = (p, x, y, z, pitch, fov) => { const q = toWorld(x, y, z); K.push([p, q.x, q.y, q.z, turn, pitch, fov]); };
    local(0.765, 0, h1 * 0.6, 17, -0.95, 50); local(0.8, 0, 11.5, wide ? 23 : 28, -0.27, 58); local(0.87, 0, 7, wide ? 17 : 20, -0.17, 58);
    local(0.945, ...S.cam, S.look, 56); local(1, S.cam[0] + S.to[0] * 0.1, S.cam[1] + 0.12, S.cam[2] - 1.6, S.look + 0.02, 52);
    for (const k of K) k[2] = Math.log(k[2]);                // heights span 1 to 500: move in ratios
    // Smooth curve through the keys that never overshoots one (monotone cubic).
    const n = K.length; slopes = K.map(() => []);
    for (let c = 1; c <= 6; c++) {
      const d = []; for (let i = 0; i < n - 1; i++) d.push((K[i + 1][c] - K[i][c]) / (K[i + 1][0] - K[i][0]));
      for (let i = 0; i < n; i++) { const a = d[i - 1], b = d[i]; slopes[i][c] = a === undefined || b === undefined || a * b <= 0 ? 0 : 2 * a * b / (a + b); }
    }
    // The name fills the width behind the court, high enough to stay readable.
    const back = 30, cam = K[0], dist = heroD + back, vw = 2 * dist * tanH, vh = 2 * dist * tanV, ww = Math.min(vw * 0.9, vh * (wide ? 0.52 : 0.5) * wordAspect), wh = ww / wordAspect;
    word.scale.set(ww, wh, 1); word.rotation.set(-ELEV, 0, 0);
    word.position.set(0, Math.exp(cam[2]), cam[3]).add(V(0, wide ? vh * 0.17 : vh * 0.235, -dist).applyAxisAngle(V(1, 0, 0), -ELEV));
    U.glowDir.value.set(0, wide ? 0.05 : 0.08, -1).normalize().applyAxisAngle(V(1, 0, 0), -ELEV);
    rings.children.forEach((r, i) => { const t = (i + 1) / 8; r.position.y = HY * (1 - 0.05 * (i + 1)) ; r.scale.setScalar(3.6 + t * 26); });
  }
  function cameraAt(p) {
    let i = 0; while (i < K.length - 2 && p > K[i + 1][0]) i++;
    const a = K[i], b = K[i + 1], h = b[0] - a[0], t = clamp((p - a[0]) / h), t2 = t * t, t3 = t2 * t, o = [];
    for (let c = 1; c <= 6; c++) o[c] = (2 * t3 - 3 * t2 + 1) * a[c] + (t3 - 2 * t2 + t) * h * slopes[i][c] + (3 * t2 - 2 * t3) * b[c] + (t3 - t2) * h * slopes[i + 1][c];
    camera.position.set(o[1], Math.exp(o[2]), o[3]); camera.rotation.set(o[5], o[4], 0); camera.fov = o[6];
  }

  // ---------------------------------------------------------------- the sport
  const colour = new T.Color(list.Football.light), tint = new T.Color();
  let flip = null, extra = 0, drag = 0;
  function showCourt(name) {
    if (built[sport]) pivot.remove(built[sport]);
    built[name] ||= buildCourt(name); pivot.add(built[name]); sport = name;
    ball.material.map = ballTexes[name] ||= ballTex(name); ball.material.roughness = { Football: 0.35, Basketball: 0.65, Volleyball: 0.5 }[name] || 0.9; ball.material.needsUpdate = true;
    for (const s of hours) { const n = s.h === HOUR ? name : s.name; if (s.face.material.map !== surface[n]) { s.face.material.map = surface[n]; s.face.material.needsUpdate = true; } s.ink = new T.Color(list[n].light); }
    layout(); renderer.shadowMap.needsUpdate = true;
  }
  function setSport(name, instant) {
    colour.set(list[name].light);
    if (name === sport && !flip) return;
    if (instant || !sport || shown > 0.14 && !viewing) { showCourt(name); flip = null; return; }
    flip = { name, t0: performance.now(), done: false };
  }

  // ---------------------------------------------------------------- one frame
  let target = 0, shown = 0, viewing = null, still = false;
  const q1 = new T.Quaternion(), white = new T.Color(0xffffff);
  function place(p, now) {
    const S = SHOT[sport];
    U.col.value.lerp(colour, still ? 1 : 0.09); tint.copy(U.col.value);
    M.led.color.copy(tint); ringMat.color.copy(tint); rim.color.copy(tint).lerp(white, 0.15); rim2.color.copy(tint);
    const onPitch = p > 0.36 && !viewing, inArena = !viewing && p > 0.655;

    // Court: floating in the hero, then the ten o'clock slab.
    const calm = 1 - ss(p, 0.03, 0.15);
    if (viewing) { root.position.set(0, HY, 0); root.rotation.set(0, 0, 0); }
    else if (onPitch) { root.position.copy(slot); root.rotation.set(0, turn, 0); }
    else { const s = still ? 0 : now; root.position.set(0, HY + Math.sin(s / 1700) * 0.35 * calm, 0); root.rotation.set(Math.sin(s / 2300) * 0.02 * calm, (-0.33 + Math.sin(s / 3600) * 0.07 + drag) * calm, Math.sin(s / 2900) * 0.015 * calm); }
    if (root.userData.on !== onPitch) { root.userData.on = onPitch; renderer.shadowMap.needsUpdate = true; }
    pivot.rotation.z = 0;
    if (flip) {
      const t = clamp((now - flip.t0) / 850), e = t < 0.5 ? 4 * t * t * t : 1 - (-2 * t + 2) ** 3 / 2;
      if (e >= 0.5 && !flip.done) { flip.done = true; showCourt(flip.name); }
      pivot.rotation.z = e * PI - (e >= 0.5 ? PI : 0); renderer.shadowMap.needsUpdate = true; if (t >= 1) flip = null;
    }
    const open = viewing || onPitch ? 0 : ss(p, 0.17, 0.27);
    U.hole.value = open * HOLE; U.pool.value = viewing ? 0.8 : onPitch ? 0.92 * ss(p, 0.74, 0.8) : 1 - open * 0.5; U.spin.value = open * 2.4; shaft.visible = open > 0.01;
    built[sport].userData.sink.scale.y = Math.max(0.001, 1 - ss(p, 0.13, 0.19) * (onPitch || viewing ? 0 : 1));
    pivot.visible = viewing || p < 0.36 || inArena;

    // Lights: full in the hero, off as the pitch comes near, then back mast by mast.
    const night = onPitch ? 1 : 0; let sum = 0;
    flood.forEach((f, i) => { const a = 0.785 + [0, 1, 2, 3][i] * 0.014, k = night ? span(p, a, a + 0.012) * (span(p, a, a + 0.012) < 1 ? 0.55 + 0.45 * Math.sin(p * 9000) : 1) : 1; f.on.value = k; f.lm.material.color.setScalar(0.12 + k * 1.2); f.halo.material.opacity = k * (night ? 0.95 : 0.55); f.halo.scale.setScalar(night ? 9 : 6.5); sum += k / 4; });
    const top = night ? 1 - ss(p, 0.7, 0.765) : 1, lit = Math.max(top, sum);
    U.beam.value = viewing ? 0.45 : night ? 0.8 : 1 - ss(p, 0.12, 0.2) * 0.85;
    key.intensity = night ? 0.12 + lit * 2.9 : 2.7; hemi.intensity = night ? 0.22 + lit * 0.5 : 0.45;
    rim.intensity = night ? 0.5 + lit * 0.7 : 3.4; rim2.intensity = night ? 0.3 : 1.6;
    scene.environment && (M.steel.envMapIntensity = 0.7);
    dust.material.opacity = viewing ? 0 : (night ? lit * 0.4 : 0.35 * calm); dust.visible = dust.material.opacity > 0.01;
    if (!still) dust.rotation.y = now / 60000;

    // Clock.
    const cp = ss(p, 0.18, 0.29) * (1 - ss(p, 0.62, 0.68)); dial.visible = !viewing && cp > 0.002;
    const hour = lerp(7, 10, ss(p, 0.42, 0.55)), show = 1 - ss(p, 0.58, 0.63);
    if (dial.visible) {
      floor.material.uniforms.k.value = cp; hourHand.rotation.y = -at(hour); minHand.rotation.y = -(hour % 1) * 2 * PI;
      hourHand.userData.m.material.opacity = cp * show; minHand.userData.m.material.opacity = cp * show * 0.8;
      for (const s of hours) {
        const mine = s.h === HOUR, near = clamp(1 - Math.abs(hour - s.h) * 1.15), on = Math.max(near, 0), b = cp * (0.3 + 0.75 * on);
        s.face.material.color.setScalar(b); s.edge.material.color.copy(s.ink).multiplyScalar(cp * (0.12 + 0.88 * on)); s.num.material.opacity = cp * show * (0.38 + 0.62 * on);
        s.g.scale.setScalar(1 + 0.07 * on * show); s.g.visible = !(mine && inArena);
      }
    }
    rings.visible = !viewing && p > 0.22 && p < 0.46; ringMat.opacity = ss(p, 0.24, 0.3) * (1 - ss(p, 0.36, 0.45)) * 0.8;

    // Pitch surroundings.
    const ap = ss(p, 0.655, 0.72); arena.visible = inArena; U.arena.value = inArena ? ap : 0; U.glow.value = viewing ? 0.8 : onPitch ? 0 : 1 - ss(p, 0.13, 0.22) * 0.8;
    ground.material.uniforms.k.value = ap; ground.material.uniforms.lit.value = sum;
    if (boards) boards.material.color.setScalar(0.35 + sum * 0.65);
    blades.visible = inArena && sport === "Football" && p > 0.885 && quality > 0; blades.scale.y = ss(p, 0.885, 0.935) + 0.001;

    // Name.
    word.visible = !viewing && p < 0.17; word.material.opacity = 1 - ss(p, 0.08, 0.16);

    // Ball.
    let r, by = 0; const P = ball.position;
    if (viewing) { r = 0.55; P.set(0, HY + r, 0); if (sport !== "Football" && sport !== "Basketball") P.x = 2; }
    else if (p < 0.24) { r = 0.95; const off = sport === "Football" || sport === "Basketball" ? 0 : 1.7 * (1 - ss(p, 0.12, 0.19)); P.set(off, r, off * 0.8).applyEuler(pivot.rotation); root.localToWorld(P); }
    else if (p < 0.55) { const t = span(p, 0.24, 0.41), y = lerp(HY + 0.95, 5.5, t ** 1.5); r = lerp(0.95, 5.5, ss(p, 0.27, 0.41)); const b = span(p, 0.41, 0.45); P.set(0, y + (t >= 1 ? Math.abs(Math.sin(b * PI)) * 9 * (1 - b) : 0), 0); }
    else {
      const t = ss(p, 0.55, 0.65); r = lerp(5.5, S.r, ss(p, 0.57, 0.71)); const home = toWorld(S.from[0], 0, S.from[2]); P.set(lerp(0, home.x, t), r + 0.02, lerp(0, home.z, t));
      if (p > 0.7) {
        const up = ss(p, 0.88, 0.935), s = span(p, 0.945, 0.995), e = s; const A = S.from, B = S.to;
        by = A[1] > 0.5 ? lerp(S.r, A[1], up) + (still || s > 0 ? 0 : Math.sin(now / 420) * 0.03 * up) : A[1];
        P.copy(toWorld(lerp(A[0], B[0], e), lerp(by, B[1], e) + Math.sin(e * PI) * S.up, lerp(A[2], B[2], e)));
      }
    }
    ball.scale.setScalar(r); ball.visible = viewing || flip === null || p > 0.24 || Math.abs(pivot.rotation.z) < 1.2;
    q1.setFromAxisAngle(V(1, 0.25, 0.1).normalize(), viewing ? 0.6 : 0.6 - span(p, 0.2, 0.43) * 14 - span(p, 0.55, 0.65) * 16 - span(p, 0.945, 1) * 17 + (still || p > 0.2 ? 0 : 0)); ball.quaternion.copy(q1);
    // Contact shadow under the ball.
    const flatY = viewing || p < 0.24 ? root.position.y : 0, hgt = Math.max(0, P.y - r - flatY);
    blob.visible = (p < 0.2 || p > 0.62 || viewing) && !flip && ball.visible; blob.position.set(P.x, flatY + 0.03, P.z); blob.scale.setScalar(r * (4.2 + hgt * 1.5)); blob.material.opacity = 0.85 / (1 + hgt * 1.4);
    if (p < 0.2 && !viewing) blob.rotation.set(root.rotation.x, 0, root.rotation.z); else blob.rotation.set(0, 0, 0);
    return hour;
  }

  // ---- drawing only when there is something to see ----
  let raf = 0, last = 0, awake = true, quality = 2, sum = 0, before = 0, settled = false, frames = 0;
  const steps = [1, 1.5, 2];
  function size() {
    const w = stage.clientWidth, h = stage.clientHeight, box = viewing ? viewing.el : stage;
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, steps[quality])); renderer.setSize(box.clientWidth || w, box.clientHeight || h, false);
    layout(); if (viewing) { camera.aspect = box.clientWidth / box.clientHeight; }
  }
  function render(now) {
    const hour = place(shown, now);
    if (viewing) {
      const a = viewing.a, e = viewing.e, asp = camera.aspect, d = Math.max(33 / 2 / (tanV * asp), 27 / 2 / tanV) * 0.98 + 4;
      camera.position.set(Math.sin(a) * Math.cos(e) * d, HY + 2 + Math.sin(e) * d, Math.cos(a) * Math.cos(e) * d); camera.rotation.set(-e, a, 0); camera.fov = 42;
      U.glowDir.value.copy(V(0, 0.05, -1).normalize().applyEuler(camera.rotation));
    } else cameraAt(shown);
    const alt = viewing ? 30 : shown > 0.76 ? 1 : shown < 0.3 ? 8 : Math.abs(camera.position.y); camera.near = clamp(alt * 0.03, 0.12, 6); if (shown > 0.26 && shown < 0.34) camera.near = 0.12;
    camera.updateProjectionMatrix(); dome.position.copy(camera.position);
    if (window.innerWidth > 0) renderer.render(scene, camera);
    opt.onFrame?.(shown, hour);
  }
  function frame(now) {
    raf = 0; const dt = Math.min(100, now - last || 16); last = now;
    // The view follows the finger with a slight ease, so wheel steps don't jerk.
    shown += (target - shown) * (1 - Math.exp(-dt / 85)); if (Math.abs(target - shown) < 0.00004) shown = target;
    drag *= dragging ? 1 : Math.exp(-dt / 900);
    if (viewing && !viewing.held && !still) viewing.a += dt * 0.00018;
    render(now);
    // Too slow: try a lower resolution. If that doesn't help (a phone in low
    // power mode draws 30 a second whatever we do), go back up and stop trying.
    if (!opt.fixed && !settled && dt < 100 && ++frames > 30) {
      sum += dt;
      if (frames === 80) {
        const avg = sum / 50; frames = 30; sum = 0;
        if (before && avg > before * 0.85) { quality++; settled = true; size(); }
        else if (avg > 22 && quality > 0) { before = avg; quality--; size(); }
        else before = 0;
      }
    }
    if (awake) raf = requestAnimationFrame(frame);
  }
  const wake = (on) => { awake = on; if (on && !raf) { last = 0; raf = requestAnimationFrame(frame); } };

  // A sideways drag turns the floating court; up and down stays the page's scroll.
  let dragging = null;
  stage.addEventListener("pointerdown", (e) => { if (shown < 0.08 && !viewing) dragging = { id: e.pointerId, x: e.clientX, d: drag }; });
  addEventListener("pointermove", (e) => { if (dragging && e.pointerId === dragging.id) drag = clamp(dragging.d + (e.clientX - dragging.x) * 0.006, -1.6, 1.6); });
  for (const n of ["pointerup", "pointercancel"]) addEventListener(n, () => { dragging = null; });

  showCourt("Football"); size();
  let sw = stage.clientWidth, sh = stage.clientHeight;
  new ResizeObserver(() => { const w = stage.clientWidth, h = stage.clientHeight; if (w && (w !== sw || Math.abs(h - sh) > 2)) { sw = w; sh = h; size(); } }).observe(stage);
  canvas.addEventListener("webglcontextlost", (e) => { e.preventDefault(); wake(false); opt.onLost?.(); });

  return {
    canvas, info: renderer.info, setSport, setWord, setBoards, wake, get sport() { return sport; },
    warm() { for (const o of [dial, arena, rings]) o.visible = true; renderer.compile(scene, camera); for (const n of names) renderer.initTexture(surface[n]); },
    setProgress(p, jump) { target = clamp(p); if (jump) shown = target; },
    still(p) { still = true; target = shown = p; render(0); },
    // Turn-it-yourself view of one court, inside another element.
    view(el, name) {
      viewing = { el, a: 0.55, e: 0.56, held: false }; el.appendChild(canvas); setSport(name, true); size(); wake(true);
      let s = null; const v = viewing;
      canvas.onpointerdown = (e) => { s = [e.clientX, e.clientY, v.a, v.e]; v.held = true; canvas.setPointerCapture(e.pointerId); };
      canvas.onpointermove = (e) => { if (s) { v.a = s[2] - (e.clientX - s[0]) * 0.009; v.e = clamp(s[3] + (e.clientY - s[1]) * 0.006, 0.12, 1.45); } };
      canvas.onpointerup = canvas.onpointercancel = () => { s = null; };
      return { nudge(d) { v.held = true; v.a += d; } };
    },
    unview() { viewing = null; canvas.onpointerdown = canvas.onpointermove = canvas.onpointerup = canvas.onpointercancel = null; stage.appendChild(canvas); size(); },
  };
}
