// js/opening/courts.js — the five sports of the opening: their colours, where
// each ball lies on the clock of courts, and where their pictures are.
//
// ball, close, fall: where the sport's ball lies on the clock (metres), how far
// down and how big it is in picture 52, and how many metres the film shows as it
// lands there, for tall (p) and wide (w) screens. These numbers belong with the pictures in
// img/opening/film/ (they were measured from them), so they change together.
// Courts.v is the pictures' version (includes/opening_frames.php), put on
// every address so a returning visitor never sees an old picture.
const Courts = {
  names: ["Football", "Padel", "Basketball", "Volleyball", "Tennis"],
  list: {
    Football: { light: "#6fce7c", ink: "#138649",
      ball: [0.00, 0.00, 0.110], close: { p: [0.506, 0.245], w: [0.511, 0.424] }, fall: { p: [67.1, 62.6, 58.5, 54.7, 51.1, 47.6, 44.3, 41.0], w: [67.1, 62.6, 58.5, 54.7, 51.1, 47.6, 44.3, 41.0] } },
    Padel: { light: "#5b93ff", ink: "#2B68FF",
      ball: [1.22, -4.35, 0.046], close: { p: [0.480, 0.253], w: [0.465, 0.437] }, fall: { p: [86.2, 80.5, 75.2, 70.2, 65.6, 61.2, 56.9, 52.7], w: [67.2, 62.7, 58.6, 54.7, 51.1, 47.7, 44.3, 41.1] } },
    Basketball: { light: "#ff9a5c", ink: "#C45200",
      ball: [0.00, -2.01, 0.128], close: { p: [0.505, 0.243], w: [0.508, 0.420] }, fall: { p: [71.1, 66.4, 62.0, 58.0, 54.1, 50.5, 46.9, 43.5], w: [68.5, 63.9, 59.7, 55.8, 52.1, 48.6, 45.2, 41.9] } },
    Volleyball: { light: "#b79cff", ink: "#8453F5",
      ball: [0.74, -3.22, 0.130], close: { p: [0.508, 0.246], w: [0.514, 0.425] }, fall: { p: [83.2, 77.6, 72.5, 67.8, 63.3, 59.0, 54.9, 50.9], w: [66.0, 61.6, 57.5, 53.7, 50.2, 46.8, 43.5, 40.3] } },
    Tennis: { light: "#cfe75a", ink: "#617F15",
      ball: [1.12, -4.28, 0.034], close: { p: [0.496, 0.249], w: [0.493, 0.430] }, fall: { p: [68.4, 63.9, 59.7, 55.8, 52.1, 48.6, 45.2, 41.9], w: [68.4, 63.9, 59.7, 55.8, 52.1, 48.6, 45.2, 41.9] } },
  },
  base: "img/opening/film/",
  v: "",
  // One picture's address, e.g. url("Football/p/000.webp").
  url(path) { return `${this.base}${path}?v=${this.v}`; },
  // A still of one court: "card" (seen from above) or "ball" (its ball, close up).
  photo(name, kind = "card") { return this.url(`${kind}-${name}.jpg`); },
};
