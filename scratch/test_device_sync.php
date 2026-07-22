<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Http;

$url = 'http://127.0.0.1:8000/api/device/sync';
echo "Sending test sync request to: $url\n";

try {
    $response = Http::timeout(5)->post($url, [
        'moisture' => 1500,
        'is_raining' => 0,
        'tank_empty' => 0,
        'pump_state' => 'OFF'
    ]);

    echo "Response status: " . $response->status() . "\n";
    echo "Response body: " . $response->body() . "\n";
} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
