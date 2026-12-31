<?php
// ============================================================
//  template.php  —  THE LINK BETWEEN PHP AND HTML
//  A .html file holds the page structure with blanks like {{name}}.
//  view() loads that .html file and fills each blank with a value.
//  This is how the PHP logic "connects" to the HTML.
//
//  Two rules make this safe:
//   1. Every value is HTML-escaped automatically. To insert ready-made
//      markup instead, wrap it in raw(...) so you have to say so out loud.
//      Forgetting to escape is the most common way a site gets attacked,
//      so the safe option is the default one.
//   2. All the blanks are filled in ONE pass. A value that happens to
//      contain the text "{{something}}" is printed as-is and can never turn
//      into another blank. (The old version replaced blanks one after
//      another, so a customer registering under the name "{{content}}" saw
//      the whole page body pasted into the navbar.)
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/i18n.php';

// A tiny wrapper meaning "this string is already HTML, do not escape it".
final class Html {
    public function __construct(public readonly string $html) {}
    public function __toString(): string { return $this->html; }
}

// Mark a string as ready-made HTML. Only ever call this on markup you built
// yourself — never on something that came from a form or the database.
function raw(string $html): Html {
    return new Html($html);
}

// Escape a value for safe printing inside HTML.
function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Load one pure-HTML template and replace its {{placeholders}} in a single pass.
// {{t:Some English text}} is translated (see i18n.php) and escaped like any value.
// {{v:js/main.js}} is that file's version, "?v=<its change time>", to put after
// a stylesheet or script address: a browser that kept an older copy fetches the
// new one, so new code never meets old code (or old pictures) in one visit.
function view(string $file, array $data = []): Html {
    // Template names come from our own code, never from the user, but block
    // traversal anyway so a later refactor cannot turn this into a file-read hole.
    if (preg_match('#(^/|\.\.)#', $file)) {
        throw new InvalidArgumentException("Invalid template name: {$file}");
    }

    $path = __DIR__ . '/../templates/' . $file;
    if (!is_file($path)) {
        throw new RuntimeException("Template not found: {$file}");
    }
    $html = file_get_contents($path);

    return raw(preg_replace_callback(
        '/\{\{\s*(?:t:([^{}]+?)|v:([\w\/.-]+)|(\w+))\s*\}\}/',
        static function (array $m) use ($data, $file): string {
            if (($m[1] ?? '') !== '') {
                return e(__(trim($m[1])));
            }
            if (($m[2] ?? '') !== '') {
                return e(asset_version($m[2]));
            }
            $key = $m[3];
            if (!array_key_exists($key, $data)) {
                // An unfilled blank is a bug in the calling .php file. Render
                // nothing rather than printing "{{price}}" at the customer.
                error_log("Template {$file}: no value supplied for {{{$key}}}");
                return '';
            }
            $value = $data[$key];
            return $value instanceof Html ? $value->html : e($value);
        },
        $html
    ));
}

// "?v=..." for a file of the site (css/style.css, js/opening.js ...): its change
// time, short. Nothing for a path that isn't a file here or tries to leave.
function asset_version(string $path): string {
    if (str_contains($path, '..')) return '';
    $f = dirname(__DIR__) . '/' . ltrim($path, '/');
    return is_file($f) ? '?v=' . base_convert((string)filemtime($f), 10, 36) : '';
}

// Put page content inside the shared layout (nav + footer) and print it.
// $base is '' for main pages and '../' for pages inside /admin.
// The page "above" each page: where its back button goes when this tab has no
// earlier Wagti page (the page was opened from a link, or in a new tab).
// Paths from the site root. The home page has no back button.
const PAGE_PARENTS = [
    'courts.php' => 'index.php', 'booking.php' => 'courts.php', 'my_bookings.php' => 'index.php',
    'edit_booking.php' => 'my_bookings.php', 'pay.php' => 'my_bookings.php', 'group.php' => 'my_bookings.php',
    'group_pay.php' => 'my_bookings.php', 'series_pay.php' => 'my_bookings.php', 'need_player.php' => 'my_bookings.php',
    'rate.php' => 'my_bookings.php', 'player.php' => 'index.php', 'open_matches.php' => 'player.php',
    'ranking.php' => 'player.php', 'friends.php' => 'player.php', 'nearby.php' => 'friends.php',
    'teams.php' => 'player.php', 'team.php' => 'teams.php', 'tournaments.php' => 'index.php',
    'tournament.php' => 'tournaments.php', 'tournament_pay.php' => 'tournaments.php',
    'login.php' => 'index.php', 'register.php' => 'index.php', 'verify.php' => 'login.php', 'forgot.php' => 'login.php',
    'reset_code.php' => 'forgot.php', 'reset_password.php' => 'login.php',
    'owner/dashboard.php' => 'index.php', 'admin/dashboard.php' => 'index.php',
];
// Pages the back button never returns to: checkouts and one-time codes.
const PAGE_NO_RETURN = ['pay.php', 'group_pay.php', 'series_pay.php', 'tournament_pay.php', 'verify.php', 'reset_code.php'];

// This page's path from the site root ('player.php', 'owner/prices.php').
function page_path(string $base): string {
    $script = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
    return ($base !== '' ? basename(dirname($_SERVER['SCRIPT_NAME'] ?? '')) . '/' : '') . $script;
}

function page_parent(string $path): ?string {
    if ($path === 'index.php') return null;
    if ($path === 'need_player.php' && preg_match('/^[0-9a-f]{32}$/', (string)($_GET['t'] ?? ''))) return 'group.php?t=' . $_GET['t'];
    if (isset(PAGE_PARENTS[$path])) return PAGE_PARENTS[$path];
    if (preg_match('#^(owner|admin)/#', $path, $m)) return $m[1] . '/dashboard.php';
    return 'index.php';
}

// The back button: js/main.js sends it to the page this tab came from; its
// link is the page above, for when there is none.
function back_button_html(string $base): string {
    $path = page_path($base);
    $parent = page_parent($path);
    if ($parent === null) return '';
    return '<div class="container page-back-wrap"' . (in_array($path, PAGE_NO_RETURN, true) ? ' data-trail="no"' : '') . '>'
         . '<a class="page-back" href="' . e($base . $parent) . '" data-back>' . e(__('Back')) . '</a></div>';
}

function render_page(string $title, Html $content, string $base = ''): void {
    // the only part of the nav that changes: it depends on who is logged in
    if (isLoggedIn()) {
        $navAuth  = '<li><a href="' . e($base) . 'my_bookings.php">' . e(__('My Bookings')) . '</a></li>';
        global $conn;
        if (($_SESSION['role'] ?? '') === 'customer' && $conn instanceof mysqli && function_exists('players_ready') && players_ready($conn)) {
            $navAuth .= '<li><a href="' . e($base) . 'player.php">' . e(__('My card')) . '</a></li>';
        }
        if (isOwner()) {
            $navAuth .= '<li><a href="' . e($base) . 'owner/dashboard.php">' . e(__('My Courts')) . '</a></li>';
        }
        if (isAdmin()) {
            $navAuth .= '<li><a href="' . e($base) . 'admin/dashboard.php">' . e(__('Admin')) . '</a></li>';
        }
        // A form, not a link: a link is something any other site can make the
        // browser follow (an <img src=".../logout.php"> is enough), so logging
        // out has to be a POST carrying the token, like every other change.
        $navAuth .= '<li><form class="inline-form" method="POST" action="' . e($base) . 'logout.php">'
                  . csrf_field()->html
                  . '<button class="btn btn-outline btn-sm" type="submit">'
                  . e(__('Logout')) . ' <span class="nav-name">(' . e($_SESSION['full_name'] ?? '') . ')</span></button></form></li>';
    } else {
        $navAuth  = '<li><a href="' . e($base) . 'login.php">' . e(__('Login')) . '</a></li>'
                  . '<li><a class="btn btn-primary btn-sm" href="' . e($base) . 'register.php">' . e(__('Register')) . '</a></li>';
    }

    // The switcher always names the OTHER language, in that language.
    $other      = current_lang() === 'ar' ? 'en' : 'ar';
    $langSwitch = '<a class="lang-switch" href="' . e(lang_switch_url()) . '" hreflang="' . $other
                . '" lang="' . $other . '">' . ($other === 'ar' ? 'العربية' : 'English') . '</a>';

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
        header('Content-Language: ' . current_lang());
        // The same URL answers in two languages, so caches must key on these.
        header('Vary: Cookie, Accept-Language');
    }
    // A time this customer was waiting for has come free (includes/waitlist.php).
    global $conn;   // (also read by the nav, for the tournaments link)
    $notice = (isLoggedIn() && $conn instanceof mysqli && function_exists('waitlist_notice_html') && groups_ready($conn))
        ? waitlist_notice_html($conn, $base) : '';
    // A team that needs this player has invited them (includes/requests.php).
    if (isLoggedIn() && $conn instanceof mysqli && function_exists('requests_ready') && requests_ready($conn)) {
        $notice .= invites_notice_html($conn, $base);
    }

    echo view('layout.html', [
        'title'    => __($title) . ' | ' . __('Wagti'),
        'base'     => $base,
        'lang'     => current_lang(),
        'dir'      => lang_dir(),
        'lang_switch' => raw($langSwitch),
        'nav_auth' => raw($navAuth),
        'year'     => date('Y'),
        'nav_extra'=> raw(($conn instanceof mysqli && function_exists('tournaments_ready') && tournaments_ready($conn))
            ? '<li class="nav-optional"><a href="' . e($base) . 'tournaments.php">' . e(__('Tournaments')) . '</a></li>' : ''),
        'footer_extra' => raw('<p class="footer-links">'
            . (($conn instanceof mysqli && function_exists('tournaments_ready') && tournaments_ready($conn))
                ? '<a class="footer-link" href="' . e($base) . 'tournaments.php">' . e(__('Tournaments')) . '</a>' : '')
            . (($conn instanceof mysqli && function_exists('matches_ready') && isLoggedIn() && matches_ready($conn))
                ? '<a class="footer-link" href="' . e($base) . 'open_matches.php">' . e(__('Open matches')) . '</a>'
                  . '<a class="footer-link" href="' . e($base) . 'ranking.php">' . e(__('District ranking')) . '</a>' : '')
            . (($conn instanceof mysqli && function_exists('social_ready') && isLoggedIn() && social_ready($conn))
                ? '<a class="footer-link" href="' . e($base) . 'teams.php">' . e(__('My teams')) . '</a>'
                  . '<a class="footer-link" href="' . e($base) . 'friends.php">' . e(__('Friends')) . '</a>' : '')
            . (($conn instanceof mysqli && function_exists('referrals_ready') && isLoggedIn() && referrals_ready($conn))
                ? '<a class="footer-link" href="' . e($base) . 'invite.php">' . e(__('Invite a friend')) . '</a>' : '')
            . (($conn instanceof mysqli && function_exists('coaches_ready') && coaches_ready($conn))
                ? '<a class="footer-link" href="' . e($base) . 'coach.php">' . e(__('Coach on Wagti')) . '</a>' : '')
            . (($conn instanceof mysqli && function_exists('companies_ready') && companies_ready($conn))
                ? '<a class="footer-link" href="' . e($base) . 'company.php">' . e(__('For companies')) . '</a>' : '')
            . '</p>'),
        'content'  => $content,
        'back'     => raw(back_button_html($base)),
        'notice'   => raw($notice),
    ]);
}

// Small helpers to build alert boxes from their HTML templates.
// The Html overload is for the few messages that contain a link we wrote.
function alert_error(string|Html $msg): Html   { return view('partials/alert_error.html',   ['msg' => $msg]); }
function alert_success(string|Html $msg): Html { return view('partials/alert_success.html', ['msg' => $msg]); }

// Render a destructive action as a small POST form instead of a plain link.
// Browsers follow links on their own (an <img src> on another site is enough),
// so anything that changes or deletes data has to travel by POST with a token.
function post_button(string $action, array $fields, string $label, string $class, string $confirm = ''): Html {
    $hidden = csrf_field()->html;
    foreach ($fields as $name => $value) {
        $hidden .= '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
    }
    return view('partials/post_button.html', [
        'action'  => $action,
        'hidden'  => raw($hidden),
        'label'   => $label,
        'class'   => $class,
        'confirm' => $confirm,
    ]);
}
