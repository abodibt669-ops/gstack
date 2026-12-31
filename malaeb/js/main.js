// just handles the booking form (dates/price) and the confirm popups
// Wording the script itself shows, in the page's language (<html lang>).
const AR = document.documentElement.lang === "ar";
const TXT = {
  sar: AR ? " ر.س" : " SAR",
  endAfterStart: AR ? "وقت النهاية لازم يكون بعد وقت البداية." : "End time must be after start time.",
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

    function updatePrice() {
      if (!priceBox) return;
      if (!startInput.value || !endInput.value) {
        priceBox.textContent = "--";
        return;
      }
      const hours = (minutes(endInput.value) - minutes(startInput.value)) / 60;
      const n = players ? parseInt(players.value, 10) || 1 : 1;
      let total = hours * rate;
      if (rules.length && dateInput && dateInput.value && hours > 0) {
        const day = DAYS[new Date(dateInput.value + "T12:00:00").getDay()];
        total = 0;
        for (let m = minutes(startInput.value); m < minutes(endInput.value); m += 30) {
          let r = rate;
          rules.forEach((x) => { if (x.d.split(",").includes(day) && minutes(x.s) <= m && m + 30 <= minutes(x.e)) r = Math.min(r, x.p); });
          total += r / 2;
        }
      }
      // Extras picked (rackets, balls, water) are part of each week's price.
      bookingForm.querySelectorAll("[data-extra-price]").forEach((x) => {
        const q = Math.max(0, Math.min(parseInt(x.max, 10) || 0, parseInt(x.value, 10) || 0));
        total += q * (parseFloat(x.dataset.extraPrice) || 0);
      });
      const w = weeksSel ? parseInt(weeksSel.value, 10) || 1 : 1;
      priceBox.textContent = hours <= 0 ? "--"
        : total.toFixed(2) + TXT.sar + (w > 1 ? " × " + w : "") + (n > 1 ? " · " + (Math.floor(total * 100 / n) / 100).toFixed(2) + TXT.sar + TXT.each : "");
    }
    if (players) players.addEventListener("change", updatePrice);
    if (dateInput) dateInput.addEventListener("change", updatePrice);
    if (weeksSel) weeksSel.addEventListener("change", updatePrice);
    bookingForm.querySelectorAll("[data-extra-price]").forEach((x) => x.addEventListener("input", updatePrice));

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
      if (minutes(endInput.value) <= minutes(startInput.value)) {
        e.preventDefault();
        alert(TXT.endAfterStart);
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
