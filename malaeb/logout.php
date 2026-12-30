<?php
// logout.php — ends the session and redirects. No HTML, so no template.
// Only a POST with the form token logs out (the button in the nav). A plain
// visit, which another site can cause, just goes home and changes nothing.
require_once __DIR__ . '/bootstrap.php';

if (!isPost()) {
    redirect('index.php');
}
csrf_check();
audit('logout');
logoutUser();
redirect('index.php');
