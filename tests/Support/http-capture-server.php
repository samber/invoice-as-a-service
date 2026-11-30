<?php

/*
 * Router script for `php -S`, used by StorageTest as a stand-in for S3, a webhook and Zapier.
 *
 * Every request is appended as one JSON line to the file named by the CAPTURE_FILE
 * environment variable. The response status comes from the path: /status/<code>
 * answers with <code>, any other path answers 200.
 */

$files = [];
foreach ($_FILES as $name => $file) {
    $files[$name] = [
        'name' => $file['name'],
        'content' => file_get_contents($file['tmp_name']),
    ];
}

file_put_contents(getenv('CAPTURE_FILE'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'headers' => getallheaders(),
    'fields' => $_POST,
    // PHP only parses multipart bodies of POST requests: keep the raw body of other methods (S3 PUT).
    'body' => $_SERVER['REQUEST_METHOD'] === 'POST' ? null : file_get_contents('php://input'),
    // Same bytes, base64-encoded: the JSON line above substitutes invalid UTF-8, which would alter a binary body.
    'body_base64' => $_SERVER['REQUEST_METHOD'] === 'POST' ? null : base64_encode(file_get_contents('php://input')),
    'files' => $files,
// A real PDF is binary: without the flag json_encode returns false and the request is lost.
], JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// /leak/<code> answers <code> with a distinctive body and header, to check that none of it
// is relayed to the API caller.
if (preg_match('#^/leak/(\d{3})$#', $path, $m)) {
    http_response_code((int) $m[1]);
    header('X-Secret: HEADER-MARKER');
    echo 'SECRET-BODY-MARKER';
    return;
}

// /redirect-to-leak answers 302 towards /leak/500; /redirect-loop redirects to itself;
// /redirect-no-location answers 302 without a Location header.
if ($path === '/redirect-to-leak') {
    header('Location: /leak/500', true, 302);
    return;
}
if ($path === '/redirect-loop') {
    header('Location: /redirect-loop', true, 302);
    header('X-Secret: HEADER-MARKER');
    return;
}
if ($path === '/redirect-no-location') {
    http_response_code(302);
    echo 'SECRET-BODY-MARKER';
    return;
}

// /redirect/<code> answers <code> towards /redirect-target, so a followed redirect shows up as a
// second captured request.
if (preg_match('#^/redirect/(3\d{2})$#', $path, $m)) {
    header('Location: /redirect-target', true, (int) $m[1]);
    echo 'SECRET-BODY-MARKER';
    return;
}

// /sleep/<seconds> answers 200 after a delay, to trigger client timeouts.
if (preg_match('#^/sleep/(\d+)$#', $path, $m)) {
    sleep((int) $m[1]);
    echo 'slept';
    return;
}

$status = preg_match('#^/status/(\d{3})$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m) ? (int) $m[1] : 200;
http_response_code($status);
echo "status {$status}";
