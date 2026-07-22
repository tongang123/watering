<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

// Disable all active schedules
DB::table('watering_schedules')->where('is_active', 1)->update(['is_active' => 0]);

// Force manual_override back to AUTO
DB::table('watering_states')->where('id', 1)->update(['manual_override' => 'AUTO']);

echo "Done! All schedules disabled and manual_override reset to AUTO.\n";

// Show current state
$state = DB::table('watering_states')->first();
echo "Current state: " . json_encode($state, JSON_PRETTY_PRINT) . "\n";
