<?php

/*
 * Router script for `php -S`, used by the remote logo tests as a stand-in for a logo host.
 *
 * Every request path is appended as one line to the file named by the CAPTURE_FILE environment
 * variable, so a test can count the requests a host received. Routes:
 *
 *   /file/<name>?type=<content type>&length=<n>  the file FIXTURE_DIR/<name>, with that Content-Type
 *                                                (none when absent) and that Content-Length (a lie)
 *   /status/<code>/<name>                        the same file, answered with <code>
 *   /redirect/<code>                             <code> towards /redirect-target, with an image body
 *   /sleep/<seconds>/<name>                      the file, after a delay
 *   /stream/<bytes>                              a PNG signature then zeros, <bytes> in total,
 *                                                without Content-Length, in small flushed chunks
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(getenv('CAPTURE_FILE'), $path . "\n", FILE_APPEND);

$fixture = function (string $name): string {
    $file = getenv('FIXTURE_DIR') . '/' . basename($name);
    if (!is_file($file)) {
        http_response_code(500);
        exit("missing fixture {$name}");
    }

    return file_get_contents($file);
};

if (preg_match('#^/file/([\w.-]+)$#', $path, $m)) {
    if (isset($_GET['type'])) {
        header('Content-Type: ' . $_GET['type']);
    } else {
        header_remove('Content-Type');
    }
    if (isset($_GET['length'])) {
        header('Content-Length: ' . $_GET['length']);
    }
    echo $fixture($m[1]);
    return;
}

if (preg_match('#^/status/(\d{3})/([\w.-]+)$#', $path, $m)) {
    http_response_code((int) $m[1]);
    header('Content-Type: image/png');
    echo $fixture($m[2]);
    return;
}

if (preg_match('#^/redirect/(3\d{2})$#', $path, $m)) {
    header('Location: /redirect-target', true, (int) $m[1]);
    header('Content-Type: image/png');
    echo $fixture('ok.png');
    return;
}

if (preg_match('#^/sleep/(\d+)/([\w.-]+)$#', $path, $m)) {
    sleep((int) $m[1]);
    header('Content-Type: image/png');
    echo $fixture($m[2]);
    return;
}

if (preg_match('#^/stream/(\d+)$#', $path, $m)) {
    header('Content-Type: image/png');
    // Stop writing as soon as the client hangs up.
    ignore_user_abort(false);
    $left = (int) $m[1];
    $chunk = "\x89PNG\r\n\x1a\n";
    while ($left > 0 && !connection_aborted()) {
        $part = substr($chunk, 0, $left);
        echo $part;
        $left -= strlen($part);
        flush();
        $chunk = str_repeat("\0", 65536);
    }
    return;
}

http_response_code(404);
echo 'not found';
