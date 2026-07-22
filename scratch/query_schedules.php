<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$schedules = DB::table('watering_schedules')->get();
echo "=== ACTIVE SCHEDULES ===\n";
echo json_encode($schedules, JSON_PRETTY_PRINT) . "\n";
