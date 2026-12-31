# Wagti - Online Sports Court Booking Platform
A Saudi sports court booking platform.

## How to run (XAMPP)
1. Start Apache and MySQL in the XAMPP Control Panel.
2. Copy this `malaeb` folder into `C:\xampp\htdocs\`.
3. phpMyAdmin (http://localhost/phpmyadmin) -> Import -> `database.sql` -> Go.
4. Open http://localhost/malaeb/

Re-importing `database.sql` is safe: it drops the three tables and rebuilds them
with fresh sample data, so you can always get back to a clean demo.

## Test accounts
| Role     | Email             | Password |
|----------|-------------------|----------|
| Admin    | admin@wagti.com  | admin123 |
| Customer | saud@example.com  | pass1234 |

## Running the tests
```
php tests/run_tests.php
php tests/payment_tests.php
php tests/i18n_tests.php
php tests/otp_tests.php
php tests/security_tests.php
php tests/reset_tests.php
php tests/group_tests.php
php tests/feature_tests.php
php tests/slots_tests.php
php tests/ten_tests.php
```
No database or web server needed. It checks the template filler and every
validation rule, and confirms the passwords above still match the stored hashes.

## The code after sign-up (by email for now, SMS later)
A new account is not logged in straight away: Wagti sends a 6-digit code, and
only the right code opens the account (`verify.php`). `WAGTI_CODE_CHANNEL`
picks how it goes out:

- `email` (the default, a stopgap until SMS can go live): the code goes to the
  email given at sign-up, and the screen says to check the email (and the spam
  folder). The right code goes straight to the courts page, as before. It
  confirms the **email address only** (`users.email_verified_at`); the phone
  number stays unconfirmed. Needs `migrations/013_email_codes.sql`.
- `sms`: the code goes to the mobile number, as before, and confirms the phone.
  An account whose phone was never confirmed (one that signed up by email) is
  asked for a phone code at its next login once this is switched on.

The animated fingerprint screen is the same for both. Logging in with the right password on an account that never
typed its code leads back to the same screen. The demo accounts above, and
accounts made with `tools/create_user.php`, are already confirmed.

No mail service or SMS provider is connected yet. On your machine both senders
are simulated: nothing is sent, the screen shows the code in a "Test mode" note
and the PHP error log has it too (with the address or number masked).
Each code lasts 10 minutes and allows 3 tries; a new code can be asked for
after 30 seconds, up to 5 an hour per account and 20 an hour per IP.
`WAGTI_MAIL_MODE=off` (or `WAGTI_SMS_MODE=off` on the SMS channel) turns the step
off. On a production server the simulated senders never run, so the step stays
off there until a real sender is added in `includes/mail.php` (or
`includes/sms.php`).

## Forgot your password?
The login page links to `forgot.php`: the customer types their email, gets a
6-digit code (by email to that address, or with `WAGTI_CODE_CHANNEL=sms` by text
message to the account's phone), types it on
the same animated code screen as sign-up, and chooses a new password. Saving
it signs them in and signs out every other device on the account.

The screens say exactly the same thing whether or not the email has an
account, so the page cannot be used to find out who is a customer. Reset
codes and sign-up codes are separate (one never works for the other), and the
same limits apply: 10 minutes, 3 tries, 30 seconds between codes. A reset by email confirms the email address, never the phone. Admin
accounts are never reset by a code; on the server, run
`php tools/set_password.php admin@example.com`.

## Group booking (الحجز الجماعي)
On the booking page, "Who pays?" can split the price between 2 and 20 players.
The organiser pays their own share first; then the slot is held and they get a
link (`group.php?t=...`) to send to friends, with a copy button and WhatsApp.
Each friend opens it, logs in or signs up (and lands back on the link), and
pays their own share through the same checkout as any booking. When every
place is paid for, the booking is confirmed. The organiser can also pay for
all the places still open at once. Everyone who paid sees the booking in My
Bookings; it cannot be moved, only cancelled by the organiser (players are
told by text).

Shares are equal; the organiser's takes the few halalas of rounding, so they
always add up to the price. A friend's unfinished payment keeps their place
for 15 minutes, like an unpaid booking keeps its slot, so two friends can
never pay for the same last place.

**When friends don't pay in time** (`config/groups.php`, set in the
environment):

| Setting | Default | Meaning |
|---|---|---|
| `WAGTI_GROUP_PAY_HOURS` | `24` | how long friends have, never later than an hour before the game |
| `WAGTI_GROUP_UNPAID` | `organizer` | `organizer`: after the deadline the organiser is texted and has extra time to pay for the open places, then the booking is cancelled. `cancel`: cancelled at the deadline. |
| `WAGTI_GROUP_ORGANIZER_MINUTES` | `120` | that extra time, never past the start of the game |

A group booking needs at least 90 minutes before the game. **No refund is
written in**: the refund policy is not decided, so when a group booking is
cancelled the paid shares stay on record in `group_shares` and the
cancellation is logged for whoever handles refunds.

## Waiting list (قائمة انتظار)
When a time is already booked, the booking page offers to put the customer on
the waiting list for it (up to 5 times at once; they are listed in My
Bookings). The moment that time frees up (someone cancels, an unpaid hold
runs out, a group booking is not paid in time, a booking is moved away)
everyone waiting for it gets a text and a note at the top of every page with
a "Book it now" button that fills in the form. Nothing is held for them:
whoever books it first has it.

Texts use the same simulated sender as the phone code: nothing is sent, the
text goes to the PHP error log (in Arabic, then English). The note on the site
is how a customer sees it until a real sender is added.

The pages notice freed times whenever they are opened. To have it happen on
time when the site is quiet, schedule `php tools/run_jobs.php` every few
minutes. Both features need `migrations/005_group_booking_and_waitlist.sql`
on an existing database; until it has run the site books for one, as before.

## Fixed weekly booking (الحجز الثابت)
"Repeat: every week for 4, 8 or 12 weeks" on the booking page books the same
time every week and pays for all the weeks in one checkout. A week that is
already taken is named; tick "Skip the weeks that are taken" to book the rest.
Afterwards each week is an ordinary booking: move or cancel one, or "Stop
weekly" for every week to come. On the last week, "Continue weekly" books the
next run. One payer only (a weekly booking can't also be split).

## Prices by time of day
A court owner (or an admin) sets prices for chosen days and times on
`owner/prices.php` ("Prices by time" on My courts): cheaper quiet afternoons,
dearer evenings. Each half-hour of a booking costs the rule's price when it
falls inside one, the court's price otherwise; where two rules overlap the
cheaper wins. A rule's price is more than 0, not the court's own price, and at
most `PRICE_RULE_MAX_TIMES` (3) times it. The booking page lists them, each
marked Cheaper or Dearer, and its estimate uses them. Bookings already made keep
their price.

## Player cards, ratings and points
Every player has a card (`player.php`, "My card" in the menu), the same idea as
a player card in a football game, drawn in Wagti's own design and colours: the
overall number with the position and sport at the top, a big photo, the first
name, and six skill numbers below. The player picks which sports they play;
only those get a position and level, and the first one picked leads the card.

**The numbers come from the people who played with the player**, never from
what the player types. After a match, its players rate each other on six skills
of that sport, 1 to 5 each (`rate.php`):

| Sport | The six skills |
|---|---|
| Football | pace, shooting, passing, dribbling, defending, physical (السرعة، التسديد، التمرير، المراوغة، الدفاع، البدنية) |
| Padel | serve, volley, smash, wall play, positioning, stamina |
| Basketball | scoring, passing, dribbling, defending, rebounding, athleticism |
| Volleyball | serve, reception, setting, attack, block, defending |
| Tennis | serve, forehand, backhand, volley, movement, consistency |

A skill number is that skill's average score on a 1-99 scale (5 is 99, 4 is 79,
3 is 59); the overall number is the average of the six. Until 3 people have
rated the player in that sport, the card says **New** and shows no numbers. A
rating counts only with all six skills; nobody sees who gave which score. The
card keeps **no age**.

**Optional, and each one only shown to others if the player ticks it:** a photo,
the stronger foot or hand, and a line about themselves. The photo starts hidden.
On your own card, what others don't see has a dashed outline.

**Photos** are checked and remade before they are kept: a real JPEG, PNG or WebP
(by content), at most 2 MB, not tiny and not huge in pixels; turned the right
way up, cropped square, and re-encoded as a new 480-pixel JPEG, which removes
all metadata including the location. They are kept under random names in
`uploads/players/`, which the web server never serves; `player_photo.php` sends
a photo only to a signed-in player, and to anyone but its owner only if shown.
Needs `migrations/014_player_card_details.sql` and `015_player_skills.sql`.

**What other players see on a card**, to confirm before launch: first name,
district, sports with position and level, open to invites or not, matches
played, points, the overall and skill numbers once 3 people have rated them,
and the photo, foot/hand and line about them only if ticked. Never their
surname, phone, email, or who gave which score.

The rating is open to a match's players (the booker, and everyone who paid a
share of a group booking) from My Bookings, for 7 days after it.

Points belong to each player, not to a team: every match played earns points,
whatever team it was with. Points can pay part of that player's own share of a
group booking (asked at the checkout); never someone else's share, and never a
whole booking. The court still gets its full price; the discount is recorded on
the share with who pays for it. Points are spent only when the payment goes
through.

## «ناقصنا لاعب»: a team short of a player
On a group booking that still has an open place, the organiser presses "Short
of a player? Find one nearby", picks the position (keeper, defender, striker,
...) and sees players who play it, take invites, live within the "nearby"
distance of the court, and have no other game at that time; best rated first.
They invite one (up to 5 at once); the player gets a text and a note on every
page, opens the group link and pays their share. The first to pay takes the
place. "Nearby" is district to district: `config/districts.php` holds
approximate district centres, to be checked before launch.

## Open matches by level
A group booking can be opened to players at the organiser's level: on the group
page, after paying their share, the organiser chooses **Open to players at my
level**. The match then shows on **Open matches** (`open_matches.php`), and any
player whose level is within 12 of the organiser's (taken when it was opened)
can take a place by paying a share, the same way the group link works; the link
itself is never shown there. Players outside the range see why ("For levels 68
to 92. Yours is 43.") and no button, and the server refuses them too. The
organiser can close it again; the link still works for their friends. "Short of
a player? Find one nearby" fills the same places, so there is one way to find
players, not two.

**A player's level** in a sport is their overall number there (from the six
skills, once 3 people who played with them have rated them). **A new player**
without enough ratings counts at the level on their own card: beginner 40,
intermediate 60, advanced 80. Without the sport on their card they add it
first. The page says all this in a line at the top, and shows the visitor's own
levels.

## District ranking
`ranking.php`: the best players of a district in one sport, by their overall
number, with ties sharing a place (more ratings first, then name). **Only
players rated by at least 3 people who played with them and who chose to
appear** ("Show me in my district's ranking" on their card, off by default);
the list shows the first name, position and overall number only. It opens on
the visitor's own district and lead sport, with a choice of any other.

Both need `migrations/016_open_matches_and_ranking.sql` (and 005, 008, 015); links
to them are on the player card and in the footer, for signed-in players.

## Teams and team challenges
A player makes a team (`teams.php`): a name and a sport; it plays for the
captain's district. The captain invites friends, who join by saying yes (up to
10 players, so both teams fit one group booking). A team's level is the average
of its players' levels.

On the team page (`team.php`) the captain challenges a team of the same sport at
a level within 12 of theirs, their district's teams first, choosing a court and
a time. The other captain accepts or declines (they get a text). Once accepted,
the challenger books it in one tap: the booking page opens with that court and
time and both teams' players, as one group booking, and everyone pays their share
from their team page as usual. After the game each captain says who won; **the
result counts only when both say the same** (until then nothing counts, and
either can change their answer).

**Team ranking** (`ranking.php`, Teams): the teams of a district in a sport, by
points from agreed results (3 a win, 1 a draw, 0 a loss), then wins, then level.
A win moves the team up.

## Friends, players near you, block and report
Around sport, so players get to know each other through playing:

- **Friends** (`friends.php`): after playing together, a player can add another
  as a friend; it counts once the other says yes. Friends can invite each other
  to a game that still has places (the same invite as «ناقصنا لاعب»: a text and a
  note on the site) and to a team.
- **Players near you** (`nearby.php`): players in or near your district (10 km)
  who take invites, at a level close to yours in a sport (the same rule as open
  matches), closest level first; you can invite them to your game.
- **What others see:** first name, district, sport, position, level and the card.
  Never a phone number, family name or email.
- **Block** (on a player's card): no friend request, invite, team invite, open
  match or challenge between the two, and neither appears in the other's lists or
  rankings. Unblock from Friends.
- **Report** (on a player's card): a reason and a note go to the admin
  (`admin/reports.php`); the player is not told who reported them.

**Every sport:** open matches, the district rankings, players near you, teams
and challenges work the same way for football, padel, basketball, volleyball and
tennis.

Needs `migrations/017_friends_teams_challenges.sql` (and 005, 008, 009, 015, 016).

## Monthly district tournaments
Built on the small tournaments. An owner opens one on their court (Owner →
Tournaments → *Open a monthly district tournament*): the month, the match nights
(week days and a time window), how long a match is, how many teams (up to 8),
the entry fee and when registration closes. The district is the court's. The
court is held for every match night, and the form says plainly if a night is
already booked, or if the teams will not fit the nights.

A captain enters one of their Wagti teams of that sport and district (at least
2 players) and pays the fee as for any tournament. **When registration closes
the schedule is made automatically**: every team plays every other once, one
round a match night, matches one after another; nights not needed are freed and
every captain gets their first match by text. Fewer than two teams: it is
cancelled and every fee refunded in full. The tournament page shows the table
(3 a win, 1 a draw; then difference, then scored) and the matches; when every
match is settled the top team is champion. Agreed results also count in the
district team ranking. `php tools/run_jobs.php` makes due schedules on time;
the pages do it too when opened.

## Results both sides confirm
After a monthly tournament match or a team challenge, each captain gives the
score. **It counts only when both give the same score.** If they differ,
nothing counts and both see that; either can change theirs. If they have not
agreed within 7 days of the match, there is no result: it counts for no one
(no points, no table, no ranking, no title).

After any game a player can also tick *Did not come* for someone (rate.php):
that player gets no ratings from them. When two players of the game say so (or
the only other player), the game counts as missed, and the missing player
cannot rate that game.

## Titles on the player card
Worked out from Wagti's own records on every view, never typed in:
- **Player of the month**: the best overall from teammates' ratings last month
  among the players of the same district in a sport, from at least 3 raters.
- **Never misses a match**: 6 or more games in the last 60 days, none missed.
- **Champion**: in the team that won a monthly district tournament.
- **Played the most**: the most games in the district last month (at least 4).

Needs `migrations/018_monthly_tournaments_titles_results.sql` (and 010, 015, 017).

## Small tournaments
An owner opens a tournament on one of their courts (`owner/tournaments.php`):
name, date and time, players per team, number of teams, entry fee per team,
and when registration closes. The court is held for it. Teams find it under
Tournaments; a captain names the team and pays the whole fee in Wagti. The
owner can cancel; every captain who paid is told by text and refunded.

## Refunds (سياسة الاسترداد)
The policy, shown on the booking page, the group and tournament pages and every
checkout (with the actual deadlines for that booking), and followed by every
cancel button:

| What happens | What comes back |
|---|---|
| The customer cancels 24 hours or more before the time | everything paid |
| The customer cancels later | one refund, after the time has passed: everything if someone else booked the time, half if not |
| Instead of cancelling, the customer moves it | free, once per booking, up to 6 hours before |
| The court cancels (owner dashboard or admin, reason "court") | everything, plus 10% off that customer's next booking, usable for 90 days |
| Weather or a fault stops play (reason "weather" / "fault") | everything (also once play has started) |
| A payment arrives for a place that has gone (slot taken, group closed, tournament full) | everything |
| Extras picked with the booking (rackets, balls, water) | always everything, whenever it is cancelled |

The cancel button says which applies right now ("Cancel (full refund)" /
"Cancel (50% or all back)") and its question names the amounts. A cancelled
booking in My Bookings shows what was refunded, or "Refund after the time: 60 to
120 SAR" while a late cancel waits. The late refund is made by the first page
that shows bookings after the time ends, or by `tools/run_jobs.php`; the customer
gets a text. If others booked only part of the time, the court price for that
part comes back too (e.g. one hour of a two-hour booking rebooked: half, plus
half of the rest).

- **Group bookings:** each share is its own payment and is refunded on its own,
  by the same rule, to whoever paid it. Only the organiser can cancel. While the
  group is still being paid for, it was never a confirmed booking, so everyone
  who paid gets it all back; once confirmed, the 24-hour rule applies to every
  share alike: each payer gets one refund after the time, all of their share if
  someone else booked it, half if not. Points that paid part of a share come back
  whenever the money does in full (not on a late cancel nobody rebooked).
- **Weekly bookings:** each week is a booking with its own date and price. "Cancel
  this week" refunds that week's part of the series payment by the rule; "Stop
  weekly" does the same for each week to come. Each week has its own free move.
- **The 10% off** comes off the next checkout automatically (a single booking, a
  weekly booking, or the customer's own group share), and is used up when that
  payment goes through. It can be used for 90 days; My Bookings says until when.
  Tournament fees are not discounted.
- **Extras** are part of the booking's price, so in a group booking each share
  carries its part of them, and in a weekly booking every week has them. Whatever
  the timing, the extras' part comes back in full; the 24-hour rule only applies
  to the court time.
- **"Someone else books that time"** means a confirmed booking by another customer
  overlapping the cancelled one (the late canceller booking it again themselves
  does not count).

Each refund is one row in `refunds` (status, gateway reference) and one call
to the gateway; in simulate mode it is recorded as made. Needs
`migrations/011_refunds.sql`; until then cancelling and moving work as before
and nothing is refunded by the site.

## Extras with a booking
An owner opens **Extras** on a court (`owner/extras.php`) and ticks what they
offer, with a price and the most per booking: padel rackets, tennis rackets,
balls, water, towels, team bibs. The booking page then shows a number box for
each; the live estimate and the checkout include them; My Bookings lists them,
and the owner's upcoming bookings say "Have ready: 2 × Padel racket · 4 × Water".
The price is kept as it was on the day of booking. Needs
`migrations/012_booking_extras.sql`.

## Closing hours booked by phone or at the door
**Close hours** on each court of the owner dashboard (`owner/closures.php`):
pick a date, from and to, and an optional note only the owner sees ("booked by
phone"). A closed time can't be booked anywhere on Wagti: alone, as a group,
weekly (that week is refused, or skipped with "Skip the weeks that are taken"),
as a tournament or monthly tournament night, by moving a booking onto it, or by
a payment that comes back late. The home page's nearest free time skips it too,
and no waiting list is offered for it. A time that already has a booking, or is
held while someone pays, can't be closed. **Open again** frees it, and anyone on
the waiting list for that time is told. A "to" before the "from" runs past
midnight (until 08:00 at most); the same time in both closes the whole day.
Stored in `court_closures` (`migrations/019_court_closures.sql`); before that
has run the button is there but says the feature is off.

## Opening hours
**Opening hours** on each court of the owner dashboard (`owner/hours.php`): for
each day of the week a time it opens and a time it closes, or **Day off**.
Hours can run past midnight: 4 PM to 3 AM is a closing time before the opening
time, and the hours after midnight belong to the day it opened (Thursday 4 PM
to 3 AM covers early Friday morning). The same time in both is open 24 hours.
**Use Sunday's hours every day** fills the week in one go; **Remove the hours**
goes back to "any time". Times are on the hour or half hour, like bookings.

No booking outside the hours anywhere on Wagti: alone, as a group, weekly, a
team challenge, a tournament or monthly tournament night, moving a booking, or
joining the waiting list (`slot_clash()` answers `'hours'`). The booking page
shows the week's hours with today in bold, warns as soon as a time typed in is
outside them, and the refusal names that day's hours ("On Sunday this court is
open 16:00 - 03:00"). The home page's nearest free time and the booking page's
"next free time" count the closed hours as taken. The court list shows each
court's hours for today ("Open today 16:00 - 03:00", "Closed today").

A booking made before the hours changed stays valid: payments coming back,
group shares and weekly payments don't test the hours, and moving such a
booking is refused only if the new time is outside them. The owner's hours page
lists the upcoming bookings that now fall outside, and saving says how many.
A court with no hours yet can be booked at any time, as before, and the
dashboard asks the owner to set them, court by court. Stored in `court_hours`
(`migrations/020_court_hours.sql`), one row per day; until it has run, every
court can be booked at any time.

## Bookings past midnight
A booking from 11 PM to 1 AM works, and so does one from 10 PM to 4 AM (up to
the longest booking, 8 hours). On the form, an end before the start is the next
morning, and the page says "Ends after midnight, on the next day." A booking
belongs to the date it starts on and its end is stored past 24:00 (`25:00:00`
is 1 AM the next day), so every clash test (`slot_clash()`, `includes/slots.php`)
compares real moments across the date change. People always see the clock
(`01:00`). The same rule runs through the price (after midnight each half hour
is priced as the next day; a cheaper-hours rule can run past midnight too, from
22:00 to 02:00), refunds, the waiting list, weekly bookings, group bookings,
team challenges, tournaments and their match nights, the owner's numbers (an
hour after midnight counts on the next weekday; set `WAGTI_NUMBERS_DAY_TO` up
to 30 to look into the small hours), and "already started". No table change
was needed for this. The database connection uses Riyadh time (`+03:00`), the
same as PHP, so `NOW()` in a query and a booking's time agree.

## The owner numbers page
**Numbers** on the owner dashboard (`owner/numbers.php`): hours booked this
week and last week per court, the times that are usually empty (per weekday,
booked in fewer than 25% of the last 8 weeks, between 06:00 and 24:00), and
income for this week, this month and last month, split into court time and
extras. Income counts confirmed bookings by the day they are played; cancelled
bookings are not counted. Each owner sees only their own courts; an admin sees
all. Needs no migration.

## Bookings added by the owner (phone, WhatsApp, at the court)
**Add a booking** on each court (`owner/manual.php`): the customer's name, an
optional mobile, how it came (phone, WhatsApp, at the court), the date and
times, and the price paid (empty = the court's price for that time). It is a
confirmed booking in the owner's name with `payment_id = 'outside'`, so the hour
can't be booked twice on Wagti, and it shows on the dashboard with the customer's
name and a "Paid outside Wagti" tag. It is never refunded or charged by Wagti,
is not in the owner's own My Bookings, and the dashboard counts it apart
("of which X paid outside Wagti"). With a mobile the customer gets the same
reminder as anyone. Cancel frees the time and tells the waiting list.
`migrations/021_manual_bookings.sql`.

## Special hours (Ramadan, Eid)
On the Opening hours page, under the week: **Add special hours** for a run of
days (Ramadan hours, Eid al-Fitr, Eid al-Adha, a national holiday, other), open
from/to (past midnight allowed) or closed. On those days they replace the
weekly hours, then the week carries on. At most `SPECIAL_HOURS_MAX_DAYS` (45) in
one go; two runs can't overlap. Every booking path follows them, like the weekly
hours, and the booking page, the court card and the "outside the hours" warning
name them. `migrations/022_special_hours.sql`.

## Reminder before the booking
A text `REMINDER_HOURS` (2) hours before the time to whoever booked, each
friend who paid a share of a group booking, the customer of an owner-added
booking (if a mobile was given) and a coach booked with it. Once per booking
(`bookings.reminded_at`), not for a booking made less than 2 hours before its
time. Sent by `tools/run_jobs.php`, and by the home page and My Bookings when
nothing runs on a schedule. My Bookings marks "Starts in under 2 hours".
`migrations/023_reminders.sql`.

## Dust storm
**Dust storm** on the owner dashboard (`owner/storm.php`): a date and a time
(the same time twice = the whole day) on some of your courts, or, for an admin,
every court on Wagti. Everyone booked in it gets a text, and on My Bookings a
**Move for free (dust storm)** button: one move to any free time up to
`STORM_MOVE_DAYS` (14) days later, even after the usual move deadline, without
using their own free move. The move keeps the price paid. Removing the storm
ends the offer; moves already made stay. `migrations/024_dust_storms.sql`.

## Covered and air-conditioned courts
Two ticks on each court's form: covered (roof or shade), air-conditioned. Shown
as badges on the court card and booking page ("Open air" otherwise), and as two
filters on the courts list. `migrations/025_court_amenities.sql`.

## Company packages
**For companies** (footer, `company.php`): a company asks with its name,
10-digit commercial registration number and a contact mobile. Wagti's admin
approves it on `admin/approvals.php` before it can book. Then it books a court
every week for 2 to `COMPANY_MAX_WEEKS` (26) weeks; each week is priced like any
booking of that court and time, taken weeks are skipped, and nothing is paid at
booking. On the 1st of each month `tools/run_jobs.php` makes one invoice for the
weeks of the month before (less `COMPANY_DISCOUNT_PERCENT`, 0 by default), due in
`COMPANY_INVOICE_DAYS` (15) days, and texts the contact. The invoice is paid at
the normal checkout (`company_pay.php`), never by a saved card. A week can be
called off for free up to `COMPANY_CANCEL_HOURS` (24) hours before. With an
invoice overdue, no new weeks. The court sees each week as "Company: name ·
monthly invoice". `migrations/026_companies.sql`.

## Coach with the court
**Coach on Wagti** (footer, `coach.php`): sports, a fee per hour between
`COACH_FEE_MIN` and `COACH_FEE_MAX` (50 to 400 SAR), district and a line about
them. The admin approves them on `admin/approvals.php`; until then (or while they
pause) no player is offered them. On the booking page a player can pick an
approved coach of that sport (nearest first); the fee is added to the price of
the booking, each week or the group's total, and paid in the same checkout. A
coach can't be booked twice at once, on any court, and a move keeps the coach
only if they are free at the new time. The coach is texted when it is paid and
before the time, and sees the sessions on their page. The coach's fee is left
out of the court's earnings. `migrations/027_coaches.sql`.

## Invite a friend
**Invite a friend** (footer, `invite.php`): your link (`register.php?ref=CODE`),
to copy or send on WhatsApp. When a friend who signed up with it has played
their first paid booking (confirmed, its time over), both get
`REFERRAL_CREDIT_SAR` (10) SAR off a booking for `REFERRAL_CREDIT_DAYS` (90)
days, taken off at the checkout by itself, at most `REFERRAL_MAX_PERCENT` (50%)
of one booking. Once per friend, at most `REFERRAL_MAX_FRIENDS` (10) friends
each, not yourself. Paid for by `REFERRAL_PAID_BY` (Wagti): the court is paid in
full. `migrations/028_referrals.sql`.

## Last-minute price
An owner turns **Last-minute price** on per court (dashboard). Then an hour on
that court still free `LAST_MINUTE_MINUTES` (60) minutes before it starts costs
`LAST_MINUTE_PERCENT` (10%) less: the court-time part, for one person booking
that one date. The booking page says so, its estimate and the checkout use it,
and the home page's next free time shows "10% off". Players who turn on alerts
(My Bookings; their card needs a district) get a text when such an hour comes
up within `WAGTI_NEARBY_KM` of them for a sport on their card: at most
`LAST_MINUTE_ALERT_MAX` (10) players per hour, each at most
`LAST_MINUTE_ALERTS_PER_DAY` (1) a day, never twice for one hour. Paid for by
`LAST_MINUTE_PAID_BY` (the owner: the court takes less; with `wagti` the numbers
page counts the full price). `migrations/029_last_minute.sql`.

## Settings nobody has decided yet
All in the environment, read by `config/features.php` (and `config/groups.php`):

| Setting | Default | What it is |
|---|---|---|
| `WAGTI_POINTS_PER_MATCH` | `10` | points a player earns for each match played |
| `WAGTI_POINT_VALUE_HALALAS` | `10` | what a point is worth: 10 halalas, so 100 points = 10 SAR |
| `WAGTI_POINTS_MAX_PERCENT` | `50` | the most of a player's own share that points may pay |
| `WAGTI_POINTS_PAID_BY` | `wagti` | who pays for a points discount: `wagti` or `owner` (recorded on the share) |
| `WAGTI_NEARBY_KM` | `10` | how far "nearby" is, district centre to court district centre |
| `WAGTI_INVITES_PER_REQUEST` | `5` | invites out at once for one missing player |
| `WAGTI_RATING_DAYS` | `7` | days after a match when its players can rate each other |
| `WAGTI_RATING_MIN_SHOWN` | `3` | ratings needed before a card shows the average |
| `WAGTI_WEEKLY_MAX_WEEKS` | `12` | the longest weekly booking |
| `WAGTI_TOURNAMENT_MAX_TEAMS` | `16` | the most teams in one tournament |
| `WAGTI_OPEN_MATCH_BAND` | `12` | how close a level must be to join an open match |
| `WAGTI_RANKING_SIZE` | `20` | players (or teams) listed in a district ranking |
| `WAGTI_TEAM_MIN` / `WAGTI_TEAM_MAX` | `2` / `10` | players a team needs to challenge, and the most it can have |
| `WAGTI_TEAMS_PER_PLAYER` | `5` | teams one player can be in |
| `WAGTI_LEAGUE_MAX_TEAMS` | `8` | teams in a monthly district tournament |
| `WAGTI_RESULT_AGREE_DAYS` | `7` | days both captains have to give the same score |
| `WAGTI_TITLE_RELIABLE_GAMES` / `WAGTI_TITLE_RELIABLE_DAYS` | `6` / `60` | «Never misses a match»: games, in how many days |
| `WAGTI_TITLE_ACTIVE_MIN` | `4` | «Played the most»: the fewest games that can win it |

The refund policy is decided; its numbers are settings too, so they can be tuned:

| Setting | Default | What it is |
|---|---|---|
| `WAGTI_REFUND_FULL_HOURS` | `24` | cancel this many hours ahead or more: full refund |
| `WAGTI_REFUND_LATE_PERCENT` | `50` | what a later cancel gets back if nobody else books the time |
| `WAGTI_REFUND_LATE_ONCE` | `1` | `1`: a late cancel is refunded once, after the time. `0`: half at once, the other half when someone books it |
| `WAGTI_FREE_MOVES` | `1` | free moves per booking |
| `WAGTI_MOVE_UNTIL_HOURS` | `6` | a move is allowed up to this many hours before |
| `WAGTI_COURT_CREDIT_PERCENT` | `10` | off the next booking when the court cancels |
| `WAGTI_COURT_CREDIT_DAYS` | `90` | how long that discount can be used |

The numbers page:

| Setting | Default | What it is |
|---|---|---|
| `WAGTI_NUMBERS_WEEKS` | `8` | weeks looked back over for "usually empty" |
| `WAGTI_NUMBERS_EMPTY_PERCENT` | `25` | booked in fewer than this share of those weeks = usually empty |
| `WAGTI_NUMBERS_DAY_FROM` / `_TO` | `6` / `24` | the hours of the day it looks at (`_TO` up to `30`: past midnight) |

Discounts, credits and who pays for them (nothing here charges a saved card):

| Setting | Default | What it is |
|---|---|---|
| `WAGTI_REMINDER_HOURS` | `2` | the reminder text, this many hours before (`0` = none) |
| `WAGTI_SPECIAL_HOURS_MAX_DAYS` | `45` | the longest run of special hours |
| `WAGTI_STORM_MOVE_DAYS` | `14` | a storm move can go this many days after the booking (the court carries a dearer new time) |
| `WAGTI_PRICE_RULE_MAX_TIMES` | `3` | a price by time is at most this many times the court's price |
| `WAGTI_COMPANY_MAX_WEEKS` | `26` | the longest company booking |
| `WAGTI_COMPANY_INVOICE_DAYS` | `15` | days to pay a company invoice |
| `WAGTI_COMPANY_DISCOUNT_PERCENT` | `0` | off every company invoice |
| `WAGTI_COMPANY_DISCOUNT_PAID_BY` | `owner` | who carries that discount: `owner` or `wagti` |
| `WAGTI_COMPANY_CANCEL_HOURS` | `24` | a company week can be called off for free until this many hours before |
| `WAGTI_COACH_FEE_MIN` / `_MAX` | `50` / `400` | a coach's fee per hour, SAR |
| `WAGTI_REFERRAL_CREDIT_SAR` | `10` | each, when an invited friend has played their first paid game (`0` = off) |
| `WAGTI_REFERRAL_CREDIT_DAYS` | `90` | how long that credit can be used |
| `WAGTI_REFERRAL_MAX_PERCENT` | `50` | the most of one booking it can take off |
| `WAGTI_REFERRAL_MAX_FRIENDS` | `10` | friends one person can be credited for |
| `WAGTI_REFERRAL_PAID_BY` | `wagti` | who carries the invite credit: `wagti` or `owner` |
| `WAGTI_LAST_MINUTE_MINUTES` | `60` | how close a free hour must be for the last-minute price |
| `WAGTI_LAST_MINUTE_PERCENT` | `10` | how much less it costs |
| `WAGTI_LAST_MINUTE_PAID_BY` | `owner` | who carries it: `owner` (opts in per court) or `wagti` |
| `WAGTI_LAST_MINUTE_ALERT_MAX` | `10` | nearby players texted per free hour (`0` = no alerts) |
| `WAGTI_LAST_MINUTE_ALERTS_PER_DAY` | `1` | alerts one player gets a day |

Each feature has its own migration (`migrations/006_court_prices.sql`,
`007_weekly_bookings.sql`, `008_player_cards.sql`, `009_player_requests.sql`,
`010_tournaments.sql`, `011_refunds.sql`, `012_booking_extras.sql`, `013_email_codes.sql`,
`014_player_card_details.sql`, `015_player_skills.sql`, `016_open_matches_and_ranking.sql`,
`017_friends_teams_challenges.sql`, `018_monthly_tournaments_titles_results.sql`, `019_court_closures.sql`,
`020_court_hours.sql`, `021_manual_bookings.sql`, `022_special_hours.sql`, `023_reminders.sql`,
`024_dust_storms.sql`, `025_court_amenities.sql`, `026_companies.sql`, `027_coaches.sql`,
`028_referrals.sql`, `029_last_minute.sql`); until one has run, that feature
is off and the rest of the site works as before. `tools/run_jobs.php` also awards match points and
makes the late-cancel refunds whose time has passed, sends the reminders and last-minute alerts,
makes the company invoices and gives the invite credits.

## The opening
The home page opens with a filmed camera move: a floodlit court at night stands
in front of the name. The scroll flies the camera down to the ball; it goes in,
the clock of twelve courts comes up at once with its hands at the nearest free
time («وقتك. / Your time.», with the hour), then straight down to your lit court
(«ملعبك. / Your court.») and the real courts below. Each court card is a link to
its booking page, shown first in a viewer you turn with a finger. Pick football,
padel, basketball, volleyball or tennis to change the court.

A bar fixed at the bottom (`#op-next`) always shows the chosen sport's nearest
free hour: when, and on which court, with a button that opens the booking page
with that time filled in. It is real: `next_free_slots()` (`includes/slots.php`)
works it out on every load, by the booking page's own rules (courts that are
listed and open, inside the court's opening hours, not booked, not held while
someone pays, not closed by the owner, not started; one hour, starting at least 10 minutes ahead, the cheaper
court first when two are free at once). The page carries every sport's in

    <script type="application/json" id="next-slots">{"Football":{"start":"2027-01-01T20:00:00+03:00",
      "court":"…","courtEn":"…","url":"booking.php?court_id=1&date=2027-01-01&start=20:00&end=21:00"},
      "Padel":null, …}</script>

(`null`: nothing free in the next 14 days; the bar says so). Nothing is cached:
the page asks `next_slots.php` again when the time shown comes, and every 5
minutes while it is open, and `wagti.setNext(object)` (same shape) puts new
times in from outside. A time that has passed, or a link that is not to the
booking page, is never shown. The booking page checks the time again when it
opens: if someone took it meanwhile it says so and fills in that court's next
free time instead. Courts have one name for now, so `court` and `courtEn` are
the same.

The move is pictures, rendered once per sport, one file each, in
`img/opening/film/<Sport>/`: `p/` and `w/` (112 each, for tall and wide
screens), `t/` (48, the court from all round) and `c/` (the clock: the dial for
each shape, `h1` to `h12` for each hour lit, your court lit, the ring, and a
6x4 sprite of the ball turning). Next to them sit the masts cut out to stand in front of the
name (`front-<Sport>-p.webp`, `-w.webp`) and each sport's card picture and ball
(`card-<Sport>.jpg`, `ball-<Sport>.jpg`). `js/opening/scene.js` draws them on a
canvas as you scroll, with the clock's hands, the rolling ball and the rings of
light drawn live between them; `js/opening/courts.js` holds each sport's colour
and where its ball lands. The pictures and those numbers belong together:
replace the whole `film/` folder and both scripts at once.

Only the sport on screen is downloaded: its first picture, then every 4th, the
clock (with only the four hours around the nearest free time), then the ones
between. `includes/opening_frames.php` checks that a sport
has every picture and versions every address from the files' names, sizes and
times; the folder's `.htaccess` serves `.webp` and `.jpg` only, the `.webp`
cached for a year, so a new set reaches everyone at once under new addresses.
The stylesheet and scripts carry their own version (`{{v:path}}` in a template),
so a returning visitor never gets new pictures with old code. Every picture is
a plain image from the site itself, so the Content-Security-Policy stays as
strict as before. With motion reduced, or no scripts, the opening shows three
still pictures instead (the ball, the clock, your court; with scripts the
still clock is drawn at the nearest free time), and the court links and the
bar still work.

## The back button
Every page but the home page has a «رجوع / Back» button at the top, in the same
place, big enough to tap, the arrow pointing back (right in Arabic). It returns
to the page this tab came from: `js/main.js` keeps a short trail of the Wagti
pages the tab opened (sessionStorage, this tab only). Checkouts and code pages
are left out of the trail, and switching language is not a step. A page opened
from a link or in a new tab has nothing before it, so the button goes to the
page above it (a tournament to the tournaments list, a team to My teams, an
owner page to My courts); the list is `PAGE_PARENTS` in `includes/template.php`.

## Arabic / English
The whole site is bilingual. The switch in the top bar (العربية / English)
flips the page and is remembered in a `wagti_lang` cookie; a first visit
follows the browser's language, and Arabic is the default. Arabic pages are
right-to-left and use the Cairo font (`fonts/`, SIL Open Font License).

The English sentence is the key. In PHP: `__('Booking cancelled.')`, with
placeholders like `__('Wait :minutes minutes.', ['minutes' => 15])`. In a
template: `{{t:Booking cancelled.}}`. The Arabic lives in
`includes/lang/ar.php`. Adding a sentence without its Arabic makes
`tests/i18n_tests.php` fail and shows it in English meanwhile (and logs it).
Sport names and statuses stay English in the database and are only
translated for display.

## How the HTML and PHP are separated
- **`.html` files** (in `templates/`) hold ONLY the page structure. They are pure
  HTML with blanks written as `{{name}}`, `{{price}}`, etc. No PHP code inside.
- **`.php` files** hold ONLY the logic: database queries, form handling, calculations.
- They are connected by one helper, `includes/template.php`. Its `view()` function
  loads a `.html` file and replaces each `{{blank}}` with a real value:

```php
// inside a .php file:
$content = view('courts.html', [
    'max_price' => $maxPrice,   // fills {{max_price}} in courts.html
    'cards'     => $cards,      // fills {{cards}} in courts.html
]);
render_page('Courts', $content);   // wraps it in layout.html and prints it
```

So the flow is:  **PHP (logic)  ->  view() fills the .html blanks  ->  finished page.**

### Two rules about values
1. **Everything is escaped for you.** If a court is named `<script>...</script>`,
   `view()` prints those characters instead of letting the browser run them.
   To insert markup you built yourself, say so with `raw(...)`:

```php
'name'   => $court['name'],                       // escaped (the safe default)
'action' => raw('<a href="booking.php">Book</a>'), // inserted as HTML
```

2. **Blanks are filled in one pass.** A value that happens to contain the text
   `{{price}}` is printed as-is; it never becomes another blank.

## Folder map
```
malaeb/
  bootstrap.php               # the one line every page starts with
  config/db.php               # DB connection (php)
  includes/
    auth.php                  # sessions, login/role checks, CSRF tokens, flash messages
    validation.php            # the rules for what counts as valid input
    template.php              # view() + render_page() -> links php to html
  templates/                  # PURE HTML (structure only, with {{blanks}})
    layout.html               # shared shell: nav + footer
    index.html  courts.html  booking.html
    my_bookings.html  edit_booking.html  login.html  register.html
    admin/dashboard.html  admin/bookings.html
    admin/add_court.html  admin/edit_court.html
    partials/                 # small reusable HTML pieces (rows, cards, alerts, buttons)
  index.php  courts.php  booking.php  ...   # LOGIC (php) for each page
  admin/dashboard.php  ...                   # admin logic (php)
  logout.php  admin/delete_court.php         # redirect only (no template)
  tests/run_tests.php         # checks the template filler and the validation rules
  tests/i18n_tests.php        # every English sentence has an Arabic translation
  tests/otp_tests.php         # the phone code: right, wrong, expired, out of tries
  tests/security_tests.php    # tripwires: CSP, CSRF, access gates, SQL, password cost, logging
  tests/reset_tests.php       # forgotten password: same answers for strangers, codes kept apart
  tests/group_tests.php       # group booking: shares, deadlines, the return to the link
  group.php  group_pay.php  group_callback.php  includes/groups.php  config/groups.php   # group booking
  includes/waitlist.php  tools/run_jobs.php           # the waiting list, and the scheduled jobs
  booking.php + includes/series.php  series_pay.php  series_callback.php   # fixed weekly booking
  owner/prices.php  includes/prices.php                # prices by time of day (cheaper or dearer)
  owner/manual.php  includes/manual.php                # bookings the owner adds (phone, WhatsApp, at the court)
  includes/reminders.php                               # the text before the booking
  owner/storm.php  includes/storms.php                 # dust storm: a free move
  includes/amenities.php                               # covered / air-conditioned
  company.php  company_pay.php  company_callback.php  includes/companies.php   # company weeks, monthly invoice
  coach.php  includes/coaches.php                      # coach with the court
  invite.php  includes/referrals.php                   # invite a friend
  owner/deal.php  deals.php  includes/lastminute.php   # last-minute price and alerts
  admin/approvals.php                                  # the admin approves companies and coaches
  includes/slots.php  owner/closures.php  owner/hours.php  next_slots.php   # is a time free: clashes, past midnight, closed hours, opening hours, the nearest free time
  player.php  rate.php  includes/players.php  config/districts.php        # cards, ratings, points
  need_player.php  includes/requests.php               # «ناقصنا لاعب»
  tournaments.php  tournament.php  tournament_pay.php  tournament_callback.php  owner/tournaments.php  includes/tournaments.php
  config/features.php                                  # the settings of all of the above
  tests/feature_tests.php                              # prices, weeks, points, nearby, tournaments
  tests/ten_tests.php                                  # dearer hours, coach fee, last-minute cut, the safe defaults
  forgot.php  reset_code.php  reset_password.php  includes/password_reset.php   # forgot password
  verify.php  includes/otp.php  includes/sms.php  config/sms.php   # phone code step
  includes/i18n.php  includes/lang/ar.php   # Arabic / English
  css/style.css   js/main.js   js/otp.js (the animated code screen)   database.sql
  js/opening.js  js/opening/scene.js  js/opening/courts.js  # the opening (its pictures: img/opening/film/)
  includes/opening_frames.php                        # counts and versions those pictures
```

## How the security pieces fit together
- **Prepared statements** everywhere a value reaches SQL, so input is data and
  never becomes part of the query.
- **Passwords** are stored as bcrypt hashes (`password_hash`), never as text.
- **Escaping on output** is automatic in `view()`, so a stored value cannot turn
  into markup on the page.
- **CSRF tokens** on every form that changes something. Anything that cancels,
  deletes, or edits is a POST carrying a token; none of it happens on a link,
  because a link is something another site can make your browser follow.
- **Sessions** get a new id at login, and the cookie is HttpOnly + SameSite=Lax.
- **Ownership checks** in the query itself: `WHERE booking_id = ? AND user_id = ?`,
  so changing the id in the address bar cannot reach someone else's booking.
- **Phone codes** are checked on the server, stored only as hashes, die after
  10 minutes or 3 wrong tries, and are limited per account and per IP.
- **HTTPS and headers**: on production plain HTTP goes to HTTPS, and every page
  sends a strict Content-Security-Policy (no inline script or style anywhere),
  HSTS and the usual anti-framing / anti-sniffing headers (`includes/http.php`).
- **Limits** on login guessing, phone codes, new accounts per IP (5 an hour)
  and unpaid holds per customer (3 at a time).
- **Activity log**: sign-ins, payments and every admin/owner change, one JSON
  line each (`includes/audit.php`).
- **Paid bookings** can be moved but keep their length and price, and nothing
  that has already started can be edited, cancelled or paid.
- **Overlapping bookings** are prevented inside a transaction, so two people
  clicking at the same moment cannot both get the slot.

## Configuration
`config/db.php` uses the XAMPP defaults. To point it somewhere else without
editing the file, set `MALAEB_DB_HOST`, `MALAEB_DB_USER`, `MALAEB_DB_PASS`, or
`MALAEB_DB_NAME`. Set `MALAEB_ENV=production` to keep error details out of the
page and in the log where they belong.

## Technologies
HTML5 | CSS | JavaScript | PHP (mysqli prepared statements) | MySQL (XAMPP)
