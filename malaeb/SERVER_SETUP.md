# Wagti — server setup (read before going live)

## 1. PHP
**PHP 8.3 or newer**, kept updated with your host's security releases. The code needs at least
8.1 to run, but 8.1 no longer gets security fixes and 8.2 stops getting them at the end of
2026; on those the site works and stays exposed to whatever PHP bugs are found next.
Extensions: **mysqli**, **mbstring** and **curl**. XAMPP ships all three.
On a Linux host install them (e.g. `php-mysql php-mbstring php-curl`): without mbstring
registration fails with a fatal error, and without curl live payments fail.

## 2. Database
- **Real server:** import **`schema.sql`** — tables only, no accounts, never drops anything.
  Create (or pick) the database first and import into it; the file does not create or select one.
- **A database user for the site with only the rights it uses**, never root. The site reads and
  writes rows and nothing else; it never creates, alters or drops tables (migrations are run by
  you, as an admin user). On production the log warns on every request if the site connects as
  root or without a password.
  ```sql
  CREATE USER 'wagti'@'localhost' IDENTIFIED BY 'a-long-random-password';
  GRANT SELECT, INSERT, UPDATE, DELETE ON malaeb_db.* TO 'wagti'@'localhost';
  ```
  Keep MySQL/MariaDB listening on localhost only (`bind-address = 127.0.0.1`), not the internet.
- **Your machine only:** `database.sql` — drops everything and loads demo accounts with public
  passwords (admin123 / pass1234). Never import it on the real server.
- **A database created before login throttling:** run `migrations/001_login_attempts.sql` once.
- **A database created before sign-ups were rate-limited:** run `migrations/003_signup_ip.sql`.
  Safe to re-run. Until it has run, the sign-up limit is skipped (and logged).
- **A database created before the forgotten-password flow:** run `migrations/004_password_reset.sql`.
  Safe to re-run. Until it has run, phone codes (sign-up and reset) stay off and a password
  change does not sign out other sessions; the log says so.
- **A database created before group booking and the waiting list:** run
  `migrations/005_group_booking_and_waitlist.sql`. It adds three tables and one empty column
  to the same `malaeb_db`. Safe to re-run. Until it has run, both features stay off (the site
  books for one, as before) and the log says so.
- **Later features**, one migration each, run in order, each safe to re-run; until one has
  run its feature is off and the log says which file to run: `006_court_prices.sql` (cheaper
  hours), `007_weekly_bookings.sql` (fixed weekly booking), `008_player_cards.sql` (cards,
  ratings, points), `009_player_requests.sql` («ناقصنا لاعب», needs 005 and 008),
  `010_tournaments.sql` (tournaments), `011_refunds.sql` (the refund policy),
  `012_booking_extras.sql` (extras with a booking), `013_email_codes.sql` (codes by email),
  `014_player_card_details.sql` (photo, foot/hand and a line on the player card),
  `015_player_skills.sql` (six skill ratings per sport; also removes any birth date kept by an
  earlier copy of 014), `016_open_matches_and_ranking.sql` (open matches by level, the district
  ranking), `017_friends_teams_challenges.sql` (friends, block and report, teams and team
  challenges), `018_monthly_tournaments_titles_results.sql` (monthly district
  tournaments, scores both captains confirm, titles on the card). Reports from players appear in Admin → Reports; someone should read them.
- **A database created before the phone code step:** run `migrations/002_phone_verification.sql`.
  Every account that already exists is marked confirmed, so nobody is stopped at a code screen
  after the upgrade. Safe to re-run. Until it has run, the code step is skipped (and logged).

## 3. Create the admin (and court owners)
The website cannot create admins or owners, on purpose. From the command line on the server:
```
php tools/create_user.php admin "Your Name" you@example.com 05XXXXXXXX
php tools/create_user.php owner "Owner Name" owner@club.com 05XXXXXXXX
```
Min 12-character password, or press Enter to generate a strong one (shown once).
Run it with the same `MALAEB_DB_*` environment variables as the site.

## 4. Environment variables
| Variable | Production value |
|---|---|
| `MALAEB_ENV` | `production` (hides errors from visitors; switches payments to strict mode) |
| `MALAEB_DB_HOST` / `MALAEB_DB_USER` / `MALAEB_DB_PASS` / `MALAEB_DB_NAME` | a dedicated DB user — not root with an empty password |
| `WAGTI_PAYMENTS_MODE` | `live` |
| `MOYASAR_SECRET_KEY` / `MOYASAR_PUBLISHABLE_KEY` | your real keys from the Moyasar dashboard |
| `WAGTI_BASE_URL` | **Required.** The site's public `https://` address, e.g. `https://wagti.example.com` (include the subfolder if the site lives in one). The payment callback URL is built from it; without it the callback would come from the visitor's `Host` header, which a visitor can forge, so payments stay off until it is set. |
| `WAGTI_CODE_CHANNEL` | `email` (default) or `sms`: how sign-up and password-reset codes go out. See section 7. |
| `WAGTI_MAIL_MODE` | leave unset. No mail sender is connected yet, so on production the email code step is **off** and the log says so. Locally it defaults to `simulate`. `off` turns it off anywhere. |
| `WAGTI_SMS_MODE` | leave unset. No SMS provider is connected yet, so on production the phone code step is **off** (sign-up works as before) and the log says so. Locally it defaults to `simulate`. `off` turns it off anywhere. |
| `WAGTI_AUDIT_LOG` | optional: a file **outside the web root**, writable by the web server, e.g. `/var/log/wagti/audit.log`. The activity log (logins, failed and blocked logins, sign-ups, phone codes, bookings, payments, every admin and owner change) goes there, one JSON line per event. Unset, it goes to the PHP error log. |
| `WAGTI_GROUP_PAY_HOURS` / `WAGTI_GROUP_UNPAID` / `WAGTI_GROUP_ORGANIZER_MINUTES` | optional; defaults `24` / `organizer` / `120`. What happens when a group's friends don't pay in time: see the README. |
| `WAGTI_POINTS_*`, `WAGTI_NEARBY_KM`, `WAGTI_RATING_*`, `WAGTI_WEEKLY_MAX_WEEKS`, `WAGTI_TOURNAMENT_MAX_TEAMS`, `WAGTI_INVITES_PER_REQUEST`, `WAGTI_REFUND_*`, `WAGTI_FREE_MOVES`, `WAGTI_MOVE_UNTIL_HOURS`, `WAGTI_COURT_CREDIT_*`, `WAGTI_NUMBERS_*` | optional; the numbers, with their defaults, are in the README ("Settings nobody has decided yet"). |
| `MOYASAR_API_BASE` | **leave unset** (defaults to `https://api.moyasar.com/v1`). It exists only so tests can point at a stub gateway; set on a real server, your secret key would be sent to whatever it points at. |

With Apache + mod_php (the XAMPP setup), set these with `SetEnv NAME value` in the virtual host.

With `MALAEB_ENV=production`, payments stay **switched off** until `WAGTI_PAYMENTS_MODE=live`,
both real keys are set, and `WAGTI_BASE_URL` is the site's `https://` address; customers see
"Online payment is temporarily unavailable" and the server log names what is missing.
On your own machine (no `MALAEB_ENV`) the simulated checkout works as before.

## 5. Web server
The `.htaccess` files block `*.sql`, `*.md`, hidden files, `.git/`, `config/`, `includes/`,
`templates/`, `tests/`, `tools/` and `migrations/`, and add basic security headers.
They need Apache with `AllowOverride All` (XAMPP default) and, for the headers, `mod_headers`.
On nginx, add equivalent rules — `.htaccess` is ignored there.
Serve the site over HTTPS only, then add an HSTS header at the host.

## 6. Login protection
Within any 15 minutes, logins are refused for 15 minutes after:
- 5 failures for one email **from one IP**: that email is locked on that device only, so someone
  guessing a customer's password cannot lock the customer out on their own device;
- 20 failures from one IP, whichever emails they tried;
- 50 failures for one email across all IPs together (guessing spread over many addresses).

Also limited: 5 new accounts an hour from one IP (sign-up), and 3 unpaid bookings at a time
per customer (each one holds its slot for 15 minutes).

A successful login clears that email's failures. If the site sits behind a proxy/CDN (e.g.
Cloudflare), configure Apache `mod_remoteip` so the real visitor IP is used — otherwise every
visitor shares the proxy's IP, and the per-IP limits then apply to everyone at once.

## 7. The code step (email now, SMS later)
After sign-up, a customer types a 6-digit code before the account opens. `WAGTI_CODE_CHANNEL`
says how it goes out: `email` (default, to the address given at sign-up; needs
`migrations/013_email_codes.sql`) or `sms` (to the mobile). An email code confirms the email
address only; switching to `sms` later asks every account whose phone was never confirmed for a
phone code at its next login.

**SMS** needs an SMS provider, which is not connected yet (it waits for the commercial
registration): a `live` mode in `includes/sms.php`, key read from the environment, sender name
registered with CST.

**What a real mail sender needs** (a `live` mode in `mail_send()`, `includes/mail.php`):
- **A sending service** (Amazon SES, Postmark, SendGrid, Mailgun, or the host's SMTP) and an
  account with it; its API key in the environment (e.g. `WAGTI_MAIL_KEY`), never in the code.
- **A sending address on a domain you control** (e.g. `no-reply@wagti.sa`, `WAGTI_MAIL_FROM`),
  with that domain's DNS set up for the service: **SPF** and **DKIM** records, and a **DMARC**
  policy. Without them codes land in spam or are refused, by Gmail and Outlook especially.
- **A support address** to reply to, and a plain-text body (the codes need no HTML). Arabic
  and English are already in the message; the subject and body must go out as UTF-8.
- **One HTTPS request per code**, with a short timeout; any failure returns `false`, so the
  code nobody received is retired (`otp_send()` already does that) and the customer can ask
  for another.
- **Bounces and complaints**: watch the service's dashboard or webhook; repeated bounces to an
  address should stop further mail to it.
- **Limits**: the existing ones (5 codes an hour per account, 20 per IP) also protect the mail
  account's sending reputation. Some services start new accounts in a sandbox that only sends
  to verified addresses until a limit increase is asked for.
- **The privacy page** should say that the email address is used to send codes.
Until it exists, `WAGTI_MAIL_MODE=live` is refused and treated as off, with a log line. The simulated sender used on development machines shows the code on screen
and is refused on production, because a code shown on the page proves nothing.
Limits: 10 minutes and 3 tries per code, 30 seconds between codes, 5 codes an hour per account,
20 an hour per IP (texts cost money per message). The per-IP limit needs the real visitor IP,
the same `mod_remoteip` note as above.

## 8. Forgotten passwords
`forgot.php` resets a password with a 6-digit code sent the same way as the sign-up code
(`WAGTI_CODE_CHANNEL`): by email to the account's address, or by text to its phone. It needs
the same sender and is off (it says so) until one is connected. A reset by email confirms the
email address, never the phone.
It answers the same way whether or not an email has an account. Reset codes are separate from
sign-up codes and have the same limits. Saving the new password ends every other sign-in of the
account. Admin accounts are never reset by a code (whoever took over the admin's number or
mailbox would own the site): reset them on the server with `php tools/set_password.php <email>`.

## 9. Group booking and the waiting list
Both need migration 005 (section 2). Group shares are paid through the same Moyasar checkout as
bookings and are checked the same way, so they follow the payment rules above. Waiting-list and
group texts use the same SMS sender as the code step, so on production they are not sent until a
real sender exists; customers still see every alert on the site. Schedule the timed jobs (a
waiting-list alert at night, a group cancelled right at its deadline) every five minutes:

    */5 * * * *  cd /path/to/malaeb && php tools/run_jobs.php

with the same `MALAEB_*` / `WAGTI_*` environment as the site. When a group booking is cancelled
after some shares were paid, each paid share is refunded by the refund policy (section 10).

## 10. Refunds
The policy is in the README ("Refunds"); it needs `migrations/011_refunds.sql`. Every refund is
a row in `refunds` and one request to Moyasar, `POST /v1/payments/{id}/refund` with `amount` in
halalas (`gateway_refund()` in `includes/refunds.php`), and an activity-log line `refund.made`
or `refund.failed`. **Check before going live:**

- **More than one partial refund on one payment.** A single or group booking's payment is now
  refunded once (a late cancel waits until after the time, `WAGTI_REFUND_LATE_ONCE=1`). A weekly
  booking is still one payment with a refund for each week cancelled, so it can get several
  partial refunds. Whether Moyasar accepts that has **not been confirmed** (its documentation
  could not be read from here). Confirm it with Moyasar, and test it on a test-mode payment,
  before switching `MALAEB_PAYMENTS_MODE` to live. If it does not, the later refunds come back
  `failed` in `refunds` and must be paid by hand.
- **The timed job** (`tools/run_jobs.php`, section 9) makes late-cancel refunds when nobody opens
  a page after the time; schedule it.
  It also makes monthly tournament schedules the moment registration closes, and closes
  results not agreed within 7 days.
- **The endpoint and its answer.** The refund call and how its reply is read were written from
  the shape of the other Moyasar calls in `includes/payments.php`, not from Moyasar's
  documentation: check both, and what a failed refund returns.
- **Failed refunds** stay `failed` in `refunds` with no retry; look for them
  (`SELECT * FROM refunds WHERE status = 'failed'`) until a retry job exists.
- **Who bears a refund.** Refunds go back to the customer from the payment; how a refunded or
  half-refunded booking is settled with the court owner is outside the site.

## 11. Player photos
Players can put a photo on their card (README, "Player cards"). Before going live:

- **The upload folder** is `uploads/players/` inside the site, or `WAGTI_UPLOAD_DIR` (its
  `players/` subfolder) if set; keeping it outside the web root is better still. The web server's
  user must be able to write to it (`chown www-data uploads` on Linux). `uploads/.htaccess`
  refuses every direct request; on nginx or another server, deny `/uploads/` the same way.
  Photos are only ever sent by `player_photo.php`, which checks who may see each one.
- **Size:** photos up to `WAGTI_PHOTO_MAX_KB` (default 2048 KB). PHP's own limits must allow
  that: `upload_max_filesize` (XAMPP's default is 2M) and `post_max_size` in php.ini.
- **The GD extension** (with JPEG, PNG and WebP) and **exif** must be enabled: GD remakes every
  photo, which removes its metadata (location included); exif turns phone photos upright.
- **Backups:** photos are files, not in the database. Back up `uploads/players/` with it.
- A player who removes or replaces their photo has the old file deleted at once.

