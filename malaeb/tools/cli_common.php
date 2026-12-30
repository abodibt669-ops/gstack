<?php
// ============================================================
//  tools/cli_common.php — helpers shared by the command-line tools
//  (create_user.php, set_password.php). Not a tool itself.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function fail(string $msg): never {
    fwrite(STDERR, "Error: {$msg}\n");
    exit(1);
}

// Read the password without showing it, where that can be done safely.
// On Linux/macOS, stty turns echo off for the line. The saved settings are put
// back in a finally block, on exit or a fatal error (shutdown function), and on
// Ctrl-C (a pcntl signal handler), so an interrupted run never leaves the
// terminal not echoing. Hiding needs pcntl for that last part: without it,
// Ctrl-C kills PHP before anything can restore echo, so such builds keep the
// visible prompt, as do Windows (no stty) and piped input (not a terminal).
function read_password(): string {
    $saved = '';
    if (PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec')
        && function_exists('pcntl_async_signals') && stream_isatty(STDIN)) {
        $saved = trim((string) shell_exec('stty -g 2>/dev/null'));
    }
    if ($saved === '') {
        return trim((string) fgets(STDIN));
    }

    $restore = static function () use ($saved): void {
        shell_exec('stty ' . escapeshellarg($saved) . ' 2>/dev/null');
    };
    register_shutdown_function($restore);
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM] as $signal) {
        // restart_syscalls false: otherwise the kernel quietly restarts the
        // system call the signal interrupted, PHP never regains control to run
        // this handler, and Ctrl-C at the prompt does nothing at all.
        pcntl_signal($signal, static function (int $signo) use ($restore): void {
            $restore();
            fwrite(STDOUT, "\n");
            exit(128 + $signo);
        }, false);
    }

    shell_exec('stty -echo 2>/dev/null');
    try {
        // Wait in short slices rather than blocking inside fgets(): PHP retries
        // a read() that a signal interrupts, so a blocked fgets() swallows the
        // first Ctrl-C and the user has to press it twice. Between slices PHP
        // runs the Ctrl-C handler. The terminal only reports input once Enter
        // is pressed, so the fgets() after the wait never blocks.
        do {
            $ready = [STDIN];
            $none  = null;
            $n = @stream_select($ready, $none, $none, 0, 200000);
        } while ($n === 0 || $n === false);
        $line = fgets(STDIN);
    } finally {
        $restore();
        fwrite(STDOUT, "\n");   // the Enter key was not echoed either
    }
    return trim((string) $line);
}
