<?php

/**
 * Renders the largest accepted invoice (500 items) in a fresh PHP process and prints
 * {"status": int, "pdf": bool, "peak": int} as JSON.
 *
 * A separate process keeps the memory of the render out of the PHPUnit process, and lets the test
 * pick the memory_limit the render starts with.
 */

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// The rate limiter counts in the default cache store, a shared file store otherwise.
config(['cache.default' => 'array']);

$payload = [
    'id' => 'INV-1',
    'currency' => 'EUR',
    'lang' => 'en',
    'date' => 1700000000,
    'due_date' => 1702592000,
    'items' => array_fill(0, 500, ['title' => 'Consulting', 'description' => 'One month of work', 'price' => 100, 'quantity' => 2, 'tax' => 20]),
    'customer' => ['summary' => 'Customer Inc', 'address_line_1' => '1 Customer street'],
    'company' => ['summary' => 'Company Inc', 'address_line_1' => '1 Company street'],
];

$request = Illuminate\Http\Request::create('/api/invoice/generate', 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
], json_encode($payload));

$response = $app->handle($request);

echo json_encode([
    'status' => $response->getStatusCode(),
    'pdf' => str_starts_with($response->getContent(), '%PDF-'),
    'peak' => memory_get_peak_usage(true),
]);
