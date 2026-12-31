// just handles the booking form (dates/price) and the confirm popups
// Wording the script itself shows, in the page's language (<html lang>).
const AR = document.documentElement.lang === "ar";
const TXT = {
  sar: AR ? " ر.س" : " SAR",
  endAfterStart: AR ? "وقت النهاية لازم يكون بعد وقت البداية." : "End time must be after start time.",
  longest: AR ? "أطول حجز ٨ ساعات." : "A single booking can be at most 8 hours.",
  each: AR ? " لكل لاعب" : " each",
};

document.addEventListener("DOMContentLoaded", () => {
  const bookingForm = document.getElementById("bookingForm");
  if (bookingForm) {
    const dateInput  = bookingForm.querySelector('[name="booking_date"]');
    const startInput = bookingForm.querySelector('[name="start_time"]');
    const endInput   = bookingForm.querySelector('[name="end_time"]');
    const priceBox   = document.getElementById("livePrice");
    const players    = bookingForm.querySelector('[name="players"]');
    const weeksSel   = bookingForm.querySelector('[name="weeks"]');
    const rate       = parseFloat(bookingForm.dataset.rate || "0");
    // Cheaper quiet hours, as the server prices them (includes/prices.php).
    let rules = [];
    try { rules = JSON.parse(bookingForm.dataset.rules || "[]"); } catch (err) { rules = []; }
    const DAYS = ["sun", "mon", "tue", "wed", "thu", "fri", "sat"];

    // toISOString() converts to UTC first, so in Riyadh (UTC+3) anyone opening
    // this page between midnight and 3am got yesterday as the earliest date.
    // Build the string from the local calendar instead.
    const todayLocal = () => {
      const d = new Date();
      return [
        d.getFullYear(),
        String(d.getMonth() + 1).padStart(2, "0"),
        String(d.getDate()).padStart(2, "0"),
      ].join("-");
    };
    if (dateInput && !dateInput.min) dateInput.min = todayLocal();

    const minutes = (value) => {
      const [h, m] = value.split(":").map(Number);
      return h * 60 + m;
    };
    // An end that is not after the start is the next morning (23:00 to 01:00),
    // as the server reads it (includes/slots.php): minutes past midnight + 24h.
    const endMinutes = () => {
      const s = minutes(startInput.value), e = minutes(endInput.value);
      return e > s ? e : e + 1440;
    };
    const nextDay = document.getElementById("endsNextDay");

    // The court's opening hours, as the server tests them (hours_allow() in
    // includes/slots.php): days, 7 from Sunday, each [opens, closes] in minutes
    // (closes past 1440 after midnight) or null on a day off, [] when none are
    // set; special, runs of dates {from, to, h} that replace the week's day.
    let week = { days: [], special: [] };
    try { week = Object.assign(week, JSON.parse(bookingForm.dataset.hours || "{}")); } catch (err) { /* keep none */ }
    const ymd = (d) => d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
    const dayHours = (d) => {
      const s = ymd(d);
      const sp = week.special.find((x) => x.from <= s && s <= x.to);
      return sp ? sp.h : (week.days.length ? week.days[d.getDay()] : [0, 1440]);
    };
    const outside = document.getElementById("outsideHours");
    function updateHours() {
      if (!outside) return;
      const a = startInput.value ? minutes(startInput.value) : NaN;
      if ((!week.days.length && !week.special.length) || !dateInput || !dateInput.value || !endInput.value || isNaN(a) || minutes(endInput.value) === a) { outside.hidden = true; return; }
      const spans = [];
      [-1, 0, 1].forEach((k) => {
        const d = new Date(dateInput.value + "T12:00:00"); d.setDate(d.getDate() + k);
        const h = dayHours(d); if (h) spans.push([h[0] + 1440 * k, h[1] + 1440 * k]);
      });
      spans.sort((x, y) => x[0] - y[0]);
      const joined = [];
      spans.forEach(([s, e]) => { const l = joined[joined.length - 1]; if (l && s <= l[1]) l[1] = Math.max(l[1], e); else joined.push([s, e]); });
      const z = endMinutes();
      outside.hidden = joined.some(([s, e]) => a >= s && z <= e);
    }

    function updatePrice() {
      updateHours();
      if (!priceBox) return;
      if (!startInput.value || !endInput.value) {
        priceBox.textContent = "--";
        return;
      }
      const hours = minutes(endInput.value) === minutes(startInput.value) ? 0 : (endMinutes() - minutes(startInput.value)) / 60;
      if (nextDay) nextDay.hidden = !(hours > 0 && endMinutes() > 1440);
      const n = players ? parseInt(players.value, 10) || 1 : 1;
      let total = hours * rate;
      if (rules.length && dateInput && dateInput.value && hours > 0) {
        // Half hour by half hour, each on its own day (after midnight it is
        // the next day), as price_for_slot() does on the server.
        const first = new Date(dateInput.value + "T12:00:00").getDay();
        total = 0;
        for (let m = minutes(startInput.value); m < endMinutes(); m += 30) {
          const w = (first + Math.floor(m / 1440)) % 7, mm = m % 1440;
          // A rule's price replaces the court's, cheaper or dearer; the cheaper of two overlapping rules wins.
          let best = null;
          rules.forEach((x) => {
            const on = x.d.split(","), a = minutes(x.s), z = minutes(x.e);
            if ((on.includes(DAYS[w]) && a <= mm && mm + 30 <= z) || (on.includes(DAYS[(w + 6) % 7]) && a <= mm + 1440 && mm + 1470 <= z)) best = best === null ? x.p : Math.min(best, x.p);
          });
          total += (best === null ? rate : best) / 2;
        }
      }
      // Last-minute price (includes/lastminute.php): one person, one date, an
      // hour starting within the court's window. The server checks it again.
      const lm = JSON.parse(bookingForm.dataset.lm || "null");
      const w1 = weeksSel ? parseInt(weeksSel.value, 10) || 1 : 1;
      if (lm && n === 1 && w1 === 1 && dateInput && dateInput.value && hours > 0) {
        // The court's own clock (Riyadh), whatever the phone's time zone is.
        const [y, mo, dd] = dateInput.value.split("-").map(Number);
        const slotMs = Date.UTC(y, mo - 1, dd) + minutes(startInput.value) * 60000 - (lm.tz || 0) * 1000;
        const away = (slotMs - lm.now - performance.now()) / 60000;
        if (away > 0 && away <= lm.mins) total = Math.round(total * (100 - lm.pct)) / 100;
      }
      // Extras picked (rackets, balls, water) are part of each week's price.
      bookingForm.querySelectorAll("[data-extra-price]").forEach((x) => {
        const q = Math.max(0, Math.min(parseInt(x.max, 10) || 0, parseInt(x.value, 10) || 0));
        total += q * (parseFloat(x.dataset.extraPrice) || 0);
      });
      // A coach booked with the court: their fee per hour (includes/coaches.php).
      const coachSel = bookingForm.querySelector("[data-coach]");
      if (coachSel && coachSel.selectedOptions[0]) total += hours * (parseFloat(coachSel.selectedOptions[0].dataset.fee) || 0);
      const w = weeksSel ? parseInt(weeksSel.value, 10) || 1 : 1;
      priceBox.textContent = hours <= 0 ? "--"
        : total.toFixed(2) + TXT.sar + (w > 1 ? " × " + w : "") + (n > 1 ? " · " + (Math.floor(total * 100 / n) / 100).toFixed(2) + TXT.sar + TXT.each : "");
    }
    if (players) players.addEventListener("change", updatePrice);
    if (dateInput) dateInput.addEventListener("change", updatePrice);
    if (weeksSel) weeksSel.addEventListener("change", updatePrice);
    bookingForm.querySelectorAll("[data-extra-price]").forEach((x) => x.addEventListener("input", updatePrice));
    bookingForm.querySelectorAll("[data-coach]").forEach((x) => x.addEventListener("change", updatePrice));

    // "input" as well as "change", so the total keeps up while someone is still
    // typing or holding down an arrow key.
    [startInput, endInput].forEach((el) => {
      el.addEventListener("change", updatePrice);
      el.addEventListener("input", updatePrice);
    });
    // Run once at load. The edit page arrives with both times already filled
    // in, and it used to show "--" until you touched one of them.
    updatePrice();

    bookingForm.addEventListener("submit", (e) => {
      if (!startInput.value || !endInput.value) return;
      // Compare the times as numbers. Comparing "9:00" < "18:00" as text works
      // by luck only while every value has a leading zero.
      const length = endMinutes() - minutes(startInput.value);
      if (minutes(endInput.value) === minutes(startInput.value) || (length > 8 * 60 && endMinutes() > 1440)) {
        e.preventDefault();
        alert(TXT.endAfterStart);
      } else if (length > 8 * 60) {
        e.preventDefault();
        alert(TXT.longest);
      }
    });
  }

  // The player card form (player.php): a sport's position and level show
  // only once that sport is picked.
  document.querySelectorAll("[data-sport-pick]").forEach((box) => {
    const row = document.querySelector('.player-sport-row[data-sport="' + box.dataset.sportPick + '"]');
    if (!row) return;
    box.addEventListener("change", () => { row.hidden = !box.checked; });
  });

  // Copy a group booking's link (group.php).
  document.querySelectorAll("[data-copy]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const field = document.getElementById(btn.dataset.copy);
      if (!field) return;
      field.select();
      const done = () => { btn.textContent = btn.dataset.copied || btn.textContent; };
      if (navigator.clipboard) navigator.clipboard.writeText(field.value).then(done, () => {});
      else if (document.execCommand("copy")) done();
    });
  });

  // Confirmation prompts. These sit on <button> elements inside small POST
  // forms now, so saying "no" has to stop the submit, not just the click.
  document.querySelectorAll("[data-confirm]").forEach((el) => {
    el.addEventListener("click", (e) => {
      // An empty data-confirm (e.g. "Publish") means no question to ask.
      if (el.dataset.confirm && !confirm(el.dataset.confirm)) {
        e.preventDefault();
        e.stopPropagation();
      }
    });
  });
});

// ---- redesign: reveal-on-scroll (progressive enhancement, no dependencies) ----
// Set synchronously, before first paint: the CSS only hides .reveal items under
// .js, so that with scripting off they are simply visible rather than stuck at
// opacity 0 waiting for an observer that will never run.
document.documentElement.classList.add('js');

document.addEventListener("DOMContentLoaded", () => {
  const items = document.querySelectorAll(".reveal");
  if (!items.length) return;
  if (!("IntersectionObserver" in window) ||
      window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
    items.forEach((el) => el.classList.add("in"));
    return;
  }
  const io = new IntersectionObserver((entries) => {
    entries.forEach((e, i) => {
      if (e.isIntersecting) {
        setTimeout(() => e.target.classList.add("in"), i * 60);
        io.unobserve(e.target);
      }
    });
  }, { threshold: 0.12 });
  items.forEach((el) => io.observe(el));
});

// The back button (includes/template.php): back to the page this tab came
// from. The tab keeps a short trail of the Wagti pages it opened, in
// sessionStorage (this tab only, gone when it closes). Opening the page before
// the last one counts as going back, so the browser's own back button keeps
// the trail right too. The language switch is not a new page. With no earlier
// page (opened from a link, a new tab), the button's own link is used: the
// page above.
(() => {
  const KEY = "wagtiTrail";
  const pageKey = (href) => {
    const u = new URL(href, location.href);
    u.searchParams.delete("lang");
    return u.pathname + u.search;
  };
  let trail = [];
  try { trail = JSON.parse(sessionStorage.getItem(KEY) || "[]"); } catch (err) { trail = []; }
  if (!Array.isArray(trail)) trail = [];
  const here = pageKey(location.href);
  const wrap = document.querySelector(".page-back-wrap");
  const skip = wrap && wrap.dataset.trail === "no";       // a checkout or a code page: never returned to
  if (trail[trail.length - 1] === here) {
    // the same page again (reloaded, or a form on it sent)
  } else if (trail[trail.length - 2] === here) {
    trail.pop();                                           // came back one page
  } else if (!skip) {
    trail.push(here);
  }
  trail = trail.slice(-30);
  try { sessionStorage.setItem(KEY, JSON.stringify(trail)); } catch (err) { /* private mode: the link still works */ }

  const back = document.querySelector("[data-back]");
  if (!back) return;
  back.addEventListener("click", (ev) => {
    if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;   // a new tab: the page above
    if (ev.defaultPrevented) return;                                    // someone else (the trial page) handles it
    const i = trail[trail.length - 1] === here ? trail.length - 2 : trail.length - 1;
    if (i >= 0 && trail[i] && trail[i] !== here) {
      ev.preventDefault();
      location.href = trail[i];
    }
  });
})();
