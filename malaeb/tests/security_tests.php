<?php
// ============================================================
//  security_tests.php — tripwires for the site's security rules.
//
//  Run it from the malaeb folder:   php tests/security_tests.php
//
//  Most of these read the source rather than run it: they fail the moment
//  a change reintroduces something the rules forbid (an inline script the
//  Content-Security-Policy would block, a POST handler without the CSRF
//  check, an admin page without the admin gate, SQL built from a variable),
//  so the mistake shows up here instead of in production.
// ============================================================

define('MALAEB', true);
require_once __DIR__ . '/../includes/http.php';

$passed = 0;
$failed = 0;
function check(string $what, $expected, $actual): void {
    global $passed, $failed;
    if ($expected === $actual) { $passed++; echo "  ok   {$what}\n"; return; }
    $failed++;
    echo "  FAIL {$what}\n";
    echo "         expected: " . var_export($expected, true) . "\n";
    echo "         actual:   " . var_export($actual, true) . "\n";
}

$root = dirname(__DIR__);
$rel  = fn(string $f) => substr($f, strlen($root) + 1);
$pagePhp = array_merge(glob("$root/*.php"), glob("$root/admin/*.php"), glob("$root/owner/*.php"));
$allPhp  = array_merge($pagePhp, glob("$root/includes/*.php"));
$templates = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/templates")) as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.html')) $templates[] = $f->getPathname();
}

// ---------------------------------------------------------------
echo "\nContent-Security-Policy\n";
// ---------------------------------------------------------------
check('scripts and styles may only come from this site, never inline',
    [true, true, false],
    [str_contains(CONTENT_SECURITY_POLICY, "script-src 'self'"),
     str_contains(CONTENT_SECURITY_POLICY, "style-src 'self'"),
     str_contains(CONTENT_SECURITY_POLICY, 'unsafe-')]);
$inline = [];
foreach (array_merge($templates, $allPhp) as $f) {
    $src = file_get_contents($f);
    // A data block (type="application/json") is not run, so the policy has nothing to block.
    if (preg_match('/<script(?![^>]*\bsrc=)(?![^>]*\btype="application\/json")[^>]*>/i', $src)
        || preg_match('/\sstyle\s*=\s*["\']/i', $src)
        || preg_match('/<[a-z][^>]*\son[a-z]+\s*=\s*["\']/i', $src)) {
        $inline[] = $rel($f);
    }
}
check('no page has an inline <script>, style="" or onclick="" (the policy would block it)', [], $inline);

$remote = [];
$scripts = array_merge(glob("$root/js/*.js"), glob("$root/js/opening/*.js"));
foreach (array_merge($templates, $scripts) as $f) {
    $src = file_get_contents($f);
    if (preg_match('/<script[^>]*\bsrc="(?:https?:)?\/\//i', $src) || preg_match('/\bload\(\s*["\'](?:https?:)?\/\//', $src)) $remote[] = $rel($f);
}
check('every script comes from this site, none from a CDN', [], $remote);

// ---------------------------------------------------------------
echo "\nForms and access\n";
// ---------------------------------------------------------------
$noCsrf = [];
foreach ($pagePhp as $f) {
    $src = file_get_contents($f);
    if (preg_match('/isPost\(\)|REQUEST_METHOD/', $src) && !str_contains($src, 'csrf_check()')) $noCsrf[] = $rel($f);
}
check('every page that handles a POST checks the CSRF token', [], $noCsrf);

$ungated = [];
foreach (glob("$root/admin/*.php") as $f) if (!str_contains(file_get_contents($f), "requireAdmin('../')")) $ungated[] = $rel($f);
foreach (glob("$root/owner/*.php") as $f) if (!str_contains(file_get_contents($f), "requireOwner('../')")) $ungated[] = $rel($f);
check('every admin page requires an admin, every owner page an owner', [], $ungated);

$logout = file_get_contents("$root/logout.php");
check('logging out needs a POST with the token (a link from another site cannot do it)',
    [true, true], [str_contains($logout, 'if (!isPost())'), str_contains($logout, 'csrf_check()')]);
check('the nav logs out with a form, not a link',
    false, (bool)preg_match('/<a[^>]*logout\.php/', file_get_contents("$root/includes/template.php")));

// ---------------------------------------------------------------
echo "\nSQL\n";
// ---------------------------------------------------------------
// query() runs a string as-is, so it may only ever see a fixed string. Values
// go through prepare() + bind_param(); the only things spliced into SQL text
// are our own integer constants (PENDING_HOLD_MINUTES and the like).
$spliced = [];
foreach ($allPhp as $f) {
    $src = file_get_contents($f);
    if (preg_match_all('/->(?:query|prepare)\(\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')(\s*\.\s*[^;]*?)\)\s*(?:->|;)/s', $src, $m)) {
        foreach ($m[1] as $tail) {
            $vars = preg_match_all('/\$[a-zA-Z_]\w*/', $tail, $v) ? array_unique($v[0]) : [];
            // $scope in owner/dashboard.php is one of two fixed strings.
            $vars = array_diff($vars, ['$scope', '$isAdmin', '$forUpdate']);
            if ($vars) $spliced[] = $rel($f) . ': ' . implode(',', $vars);
        }
    }
    if (preg_match('/->query\(\s*\$/', $src)) $spliced[] = $rel($f) . ': query($variable)';
}
check('no SQL is built by splicing in a variable', [], $spliced);

// ---------------------------------------------------------------
echo "\nPasswords\n";
// ---------------------------------------------------------------
$weak = [];
foreach (array_merge($allPhp, ["$root/tools/create_user.php"]) as $f) {
    if (preg_match_all('/password_(?:hash|needs_rehash)\(([^;]*?)\)\s*[;)]/', file_get_contents($f), $m)) {
        foreach ($m[1] as $args) if (!str_contains($args, 'PASSWORD_OPTIONS')) $weak[] = $rel($f);
    }
}
check('every password is hashed (and re-hashed) at our bcrypt cost, never PHP\'s lower default', [], array_unique($weak));
$login = file_get_contents("$root/login.php");
check('an unknown email still costs one bcrypt, so reply timing does not reveal who has an account',
    true, (bool)preg_match('/if \(!\$user\) \{\s*password_hash\(/', $login));

// ---------------------------------------------------------------
echo "\nActivity log (includes/audit.php)\n";
// ---------------------------------------------------------------
$tmp = tempnam(sys_get_temp_dir(), 'wagti_audit_');
$code = 'define("MALAEB",1); require "' . $root . '/includes/audit.php";'
      . '$_SESSION = ["user_id" => 7, "role" => "admin"]; $_SERVER["REMOTE_ADDR"] = "203.0.113.9";'
      . 'audit("admin.court_deleted", ["court" => 12]);';
shell_exec('WAGTI_AUDIT_LOG=' . escapeshellarg($tmp) . ' php -r ' . escapeshellarg($code) . ' 2>&1');
$line = (string)@file_get_contents($tmp);
@unlink($tmp);
$entry = json_decode(substr($line, (int)strpos($line, '{')), true) ?: [];
check('an event is written with who, what, from where',
    ['event' => 'admin.court_deleted', 'user' => 7, 'role' => 'admin', 'ip' => '203.0.113.9', 'court' => 12], $entry);

$leaky = [];
foreach ($allPhp as $f) {
    if (preg_match_all('/audit\([^;]*\);/s', file_get_contents($f), $m)) {
        foreach ($m[0] as $call) {
            if (preg_match('/\'(password|pass|code|token|csrf|card)\'\s*=>|\$pass\b|\$code\b/i', $call)) $leaky[] = $rel($f) . ': ' . trim($call);
        }
    }
}
check('no activity-log call records a password, code or token', [], $leaky);
$logged = 0;
foreach (['login.php' => 'login.failed', 'login.php ' => 'login.ok', 'logout.php' => 'logout',
          'admin/delete_court.php' => 'admin.court_deleted', 'admin/bookings.php' => 'admin.booking_deleted',
          'payment_callback.php' => 'payment.confirmed', 'verify.php' => 'phone.code_'] as $file => $event) {
    if (str_contains(file_get_contents("$root/" . trim($file)), "'$event")) $logged++;
}
check('sign-ins, admin changes, payments and phone codes are all logged', 7, $logged);

// ---------------------------------------------------------------
echo "\nHTTPS detection (includes/http.php)\n";
// ---------------------------------------------------------------
$cases = [
    'plain http'                  => [[], false],
    'HTTPS=on'                    => [['HTTPS' => 'on'], true],
    'HTTPS=off (IIS says off)'    => [['HTTPS' => 'off'], false],
    'port 443'                    => [['SERVER_PORT' => '443'], true],
    'TLS ended at a proxy or CDN' => [['HTTP_X_FORWARDED_PROTO' => 'https'], true],
];
$got = [];
foreach ($cases as $name => [$server, $want]) {
    $saved = $_SERVER;
    unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    $_SERVER = array_merge($_SERVER, $server);
    $got[$name] = request_is_https();
    $_SERVER = $saved;
}
check('HTTPS is recognised directly and behind a proxy, and plain HTTP is not',
    array_map(fn($c) => $c[1], $cases), $got);

// ---------------------------------------------------------------
echo "\nOpening pictures (img/opening/film/)\n";
// ---------------------------------------------------------------
$ht = (string)@file_get_contents("$root/img/opening/film/.htaccess");
check('the pictures folder serves .webp and .jpg only, the .webp cached for a year as immutable',
    [true, true, true],
    [str_contains($ht, 'Header set Cache-Control "public, max-age=31536000, immutable"'),
     str_contains($ht, '<FilesMatch "^(?!.+\.(webp|jpg)$)">'),
     str_contains($ht, 'Require all denied')]);
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/opening_frames.php';
$tmp = sys_get_temp_dir() . '/wagti-film-' . bin2hex(random_bytes(4));
$put = function (string $sport) use ($tmp) {
    $files = ["front-$sport-p.webp", "front-$sport-w.webp", "ball-$sport.jpg", "card-$sport.jpg"];
    foreach (OPENING_FILM as $kind => $n) for ($i = 0; $i < $n; $i++) $files[] = sprintf('%s/%s/%03d.webp', $sport, $kind, $i);
    foreach (OPENING_CLOCK as $c) $files[] = "$sport/c/$c.webp";
    foreach ($files as $f) { @mkdir(dirname("$tmp/$f"), 0777, true); file_put_contents("$tmp/$f", "x $f"); }
};
$put('Football'); $put('Tennis'); $put('Padel');
unlink("$tmp/Tennis/p/080.webp");                         // one film picture missing
unlink("$tmp/Padel/c/h9.webp");                           // one hour of the clock missing
$a = opening_frames($tmp);
check('the server lists only sports with every picture (112 film, 48 turn and the clock)',
    ['Football' => ['p' => 112, 'w' => 112, 't' => 48]], $a['sports'] ?? null);
file_put_contents("$tmp/Football/w/001.webp", 'changed picture');
check('changed pictures get a new version, so a year of caching never serves an old one',
    true, ($a['v'] ?? '') !== (opening_frames($tmp)['v'] ?? ''));
check('no pictures: nothing is listed (the opening keeps its stills)',
    [], opening_frames("$tmp/none"));
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($tmp);
$sjs = (string)file_get_contents("$root/js/opening/scene.js") . (string)file_get_contents("$root/js/opening/courts.js");
check('the picture player asks this site only, by versioned address, with no blob: or data: pictures',
    [true, true, false, false],
    [str_contains($sjs, 'url(path) { return `${this.base}${path}?v=${this.v}`; }'),
     str_contains($sjs, 'base: "img/opening/film/"'),
     (bool)preg_match('#https?://#', $sjs), (bool)preg_match('/createObjectURL|atob\(|data:image|fetch\(/', $sjs)]);
$want = [];
foreach (SPORTS as $s) $want[$s] = ['p' => 112, 'w' => 112, 't' => 48];
check("the owner's pictures are all here: 112 a court for phones and for computers, 48 to turn it, and the clock",
    $want, opening_frames()['sports'] ?? null);
check('the old pictures are gone, so no page can mix them with the new scene',
    [false, false], [is_dir("$root/img/opening/frames"), is_file("$root/js/opening/frames.js")]);
$idx = (string)file_get_contents("$root/templates/index.html");
check('the opening scripts carry their version, so new pictures never meet old code',
    [true, true, true],
    [str_contains($idx, 'js/opening/courts.js{{v:js/opening/courts.js}}'), str_contains($idx, 'js/opening/scene.js{{v:js/opening/scene.js}}'),
     str_contains($idx, 'js/opening.js{{v:js/opening.js}}')]);

// ---------------------------------------------------------------
echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
