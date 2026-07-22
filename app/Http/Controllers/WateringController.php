<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\WateringState;
use App\Models\SensorLog;
use App\Models\WateringSchedule;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class WateringController extends Controller
{
    /**
     * Show the main dashboard view.
     */
    public function index()
    {
        return view('dashboard');
    }

    /**
     * Fetch status from local SQLite database and return JSON.
     */
    public function status()
    {
        try {
            $state = WateringState::firstOrCreate([], [
                'moisture' => 0,
                'is_raining' => false,
                'tank_empty' => false,
                'pump_state' => 'OFF',
                'manual_override' => 'AUTO'
            ]);

            // Heartbeat check: If updated_at is within last 10 seconds, the device is online
            $hardwareConnected = false;
            if ($state->updated_at && $state->updated_at->diffInSeconds(now()) < 10) {
                $hardwareConnected = true;
            }

            return response()->json([
                'success' => true,
                'hardwareConnected' => $hardwareConnected,
                'values' => [
                    'v0' => ($state->manual_override === 'ON') ? 1 : 0,          // Manual Switch (1/0)
                    'v1' => ($state->manual_override === 'AUTO') ? 1 : 0,        // Auto Switch (1/0)
                    'v2' => intval($state->moisture),                            // Soil Moisture
                    'v3' => $state->is_raining ? 1 : 0,                          // Rain (1/0)
                    'v4' => $state->tank_empty ? 1 : 0,                          // Tank Empty (1/0)
                    'v5' => $state->pump_state,                                  // Pump status ("ON"/"OFF")
                ],
                'timestamp' => $state->updated_at ? $state->updated_at->toIso8601String() : now()->toIso8601String()
            ]);

        } catch (\Exception $e) {
            Log::error("WateringController status error: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Database error: ' . $e->getMessage(),
                'hardwareConnected' => false,
                'values' => [
                    'v0' => 0,
                    'v1' => 1,
                    'v2' => 0,
                    'v3' => 0,
                    'v4' => 0,
                    'v5' => 'OFF'
                ],
                'timestamp' => now()->toIso8601String()
            ], 500);
        }
    }

    /**
     * Helper to send Telegram alerts.
     */
    private function sendTelegramAlert($message)
    {
        $token = env('TELEGRAM_BOT_TOKEN', '8997402336:AAG_eBIndLODOou-CXGA4PoSK2a6elu4yYA');
        $chatId = env('TELEGRAM_CHAT_ID', '1764526975');
        
        try {
            Http::get("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $message
            ]);
            Log::info("Telegram alert sent: {$message}");
        } catch (\Exception $e) {
            Log::error("Failed to send Telegram alert: " . $e->getMessage());
        }
    }

    /**
     * Check if scheduled watering is active at a given time.
     */
    private function isScheduleActiveAt($time)
    {
        $activeSchedules = WateringSchedule::where('is_active', true)->get();
        $minutes = ($time->hour * 60) + $time->minute;

        foreach ($activeSchedules as $schedule) {
            list($schedHour, $schedMin) = explode(':', $schedule->start_time);
            $schedStartMinutes = (intval($schedHour) * 60) + intval($schedMin);
            $schedEndMinutes = $schedStartMinutes + $schedule->duration;

            if ($minutes >= $schedStartMinutes && $minutes < $schedEndMinutes) {
                return true;
            }
        }
        return false;
    }

    /**
     * Send control override update from user dashboard.
     */
    public function control(Request $request)
    {
        $request->validate([
            'pin' => 'required|string|regex:/^[vV][0-1]$/',
            'value' => 'required|integer|in:0,1'
        ]);

        $pin = strtolower($request->input('pin'));
        $value = intval($request->input('value'));

        try {
            $state = WateringState::firstOrCreate([]);

            // Safety check: Don't allow manual pump turn-on if water tank is empty
            if ($pin === 'v0' && $value === 1 && $state->tank_empty) {
                return response()->json([
                    'success' => false,
                    'error' => 'Cannot turn pump ON: Water tank is empty!'
                ], 400);
            }

            $oldManualOverride = $state->manual_override;

            if ($pin === 'v1') {
                $state->manual_override = ($value === 1) ? 'AUTO' : 'OFF';
            } else if ($pin === 'v0') {
                $state->manual_override = ($value === 1) ? 'ON' : 'OFF';
            }

            $state->save();

            // Send website close event alert if the pump was running but is now turned off by website action
            if ($state->pump_state === 'ON' && $state->manual_override === 'OFF' && $oldManualOverride !== 'OFF') {
                $this->sendTelegramAlert("The water pump has been turned off from the website.");
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully updated manual_override to '{$state->manual_override}'",
                'manual_override' => $state->manual_override
            ]);

        } catch (\Exception $e) {
            Log::error("WateringController control error: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to save control override: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sync endpoint for ESP32. Updates sensor state, records logs, processes schedules, returns command.
     */
    public function deviceSync(Request $request)
    {
        $request->validate([
            'moisture' => 'required|integer',
            'is_raining' => 'required|integer|in:0,1',
            'tank_empty' => 'required|integer|in:0,1',
            'pump_state' => 'required|string|in:ON,OFF'
        ]);

        try {
            $state = WateringState::firstOrCreate([]);

            $newMoisture = $request->input('moisture');
            $newIsRaining = ($request->input('is_raining') === 1);
            $newTankEmpty = ($request->input('tank_empty') === 1);
            $newPumpState = $request->input('pump_state');

            // Store old state values for transition logic
            $oldMoisture = $state->moisture;
            $oldIsRaining = $state->is_raining;
            $oldTankEmpty = $state->tank_empty;
            $oldPumpState = $state->pump_state;
            $oldManualOverride = $state->manual_override;

            // 1. Detect state changes to decide if we log immediately
            $hasChanged = ($oldPumpState !== $newPumpState || 
                           $oldIsRaining !== $newIsRaining || 
                           $oldTankEmpty !== $newTankEmpty);

            // If tank empty, automatically force manual_override to OFF for safety
            $targetManualOverride = $state->manual_override;
            if ($newTankEmpty) {
                $targetManualOverride = 'OFF';
            }

            // Update database state
            $state->update([
                'moisture' => $newMoisture,
                'is_raining' => $newIsRaining,
                'tank_empty' => $newTankEmpty,
                'pump_state' => $newPumpState,
                'manual_override' => $targetManualOverride
            ]);
            $state->touch();

            // 2. Hybrid logging logic: log immediately on change, or log every 5 minutes
            $lastLog = SensorLog::latest()->first();
            $shouldLog = false;

            if (!$lastLog || $hasChanged) {
                $shouldLog = true;
            } else {
                $diffInSeconds = Carbon::now()->diffInSeconds($lastLog->created_at);
                if ($diffInSeconds >= 300) { // 5 minutes
                    $shouldLog = true;
                }
            }

            if ($shouldLog) {
                SensorLog::create([
                    'moisture' => $newMoisture,
                    'is_raining' => $newIsRaining,
                    'tank_empty' => $newTankEmpty,
                    'pump_state' => $newPumpState
                ]);
            }

            // 3. Scheduler Engine: check if an active schedule matches the current time
            $isScheduledWateringActive = false;

            // Only trigger schedules if the system is in AUTO mode and the tank is NOT empty
            if ($state->manual_override === 'AUTO' && !$newTankEmpty) {
                $isScheduledWateringActive = $this->isScheduleActiveAt(Carbon::now());
            }

            // 4. Alert / Notification transitions trigger

            // Rain Alert
            if (!$oldIsRaining && $newIsRaining) {
                $this->sendTelegramAlert("Now it's raining.");
            } else if ($oldIsRaining && !$newIsRaining) {
                $this->sendTelegramAlert("Rain stopped.");
            }

            // Tank Empty / Please Refill Alert
            if (!$oldTankEmpty && $newTankEmpty) {
                $this->sendTelegramAlert("Please refill the water");
            } else if ($oldTankEmpty && !$newTankEmpty) {
                $this->sendTelegramAlert("Tank refilled.");
            }

            // Pump Close (ON -> OFF) Events
            if ($oldPumpState === 'ON' && $newPumpState === 'OFF') {
                if ($newTankEmpty) {
                    $this->sendTelegramAlert("The water pump has been turned off because the water tank is empty. Please refill the water.");
                } else {
                    // Check if schedule was active 5 seconds ago but is no longer active
                    $wasScheduleActiveRecently = $this->isScheduleActiveAt(Carbon::now()->subSeconds(5));

                    if ($oldManualOverride === 'AUTO' && $wasScheduleActiveRecently && !$isScheduledWateringActive) {
                        $this->sendTelegramAlert("The water pump has been turned off because the time is up.");
                    } else if ($oldManualOverride === 'AUTO' && $oldMoisture > 2500 && $newMoisture <= 1500 && !$wasScheduleActiveRecently) {
                        // Soil moisture turned wet under Auto mode (dropped below 1500 threshold)
                        $this->sendTelegramAlert("The water pump has been turned off because the soil is sufficiently wet.");
                    } else if ($state->manual_override === 'OFF') {
                        // Turned off via website (manual switch OFF or AUTO mode switch OFF)
                        $this->sendTelegramAlert("The water pump has been turned off from the website.");
                    }
                }
            }

            // Pump Open (OFF -> ON) Events
            if ($oldPumpState === 'OFF' && $newPumpState === 'ON') {
                if ($oldManualOverride === 'AUTO' && $isScheduledWateringActive) {
                    $this->sendTelegramAlert("The water pump has been turned on by schedule.");
                } else if ($state->manual_override === 'ON') {
                    $this->sendTelegramAlert("The water pump has been turned on manually.");
                } else {
                    $this->sendTelegramAlert("The water pump has been turned on.");
                }
            }

            // Soil Moisture Alerts (Dry > 2500 vs Wet <= 1500)
            if ($oldMoisture > 2500 && $newMoisture <= 1500) {
                $this->sendTelegramAlert("This place is wet.");
            } else if ($oldMoisture <= 1500 && $newMoisture > 2500) {
                $this->sendTelegramAlert("Soil dried out.");
            }

            // Determine command value sent to ESP32:
            // If scheduled watering matches, return "ON" to override the AUTO sensor threshold.
            // Otherwise return the user's manual_override setting ("AUTO", "ON", "OFF").
            $responseOverride = $state->manual_override;
            if ($isScheduledWateringActive) {
                $responseOverride = 'ON';
            }

            return response()->json([
                'success' => true,
                'manual_override' => $responseOverride
            ]);

        } catch (\Exception $e) {
            Log::error("WateringController deviceSync error: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Device sync failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get historical logs for charting.
     */
    public function history()
    {
        try {
            // Retrieve last 100 logs, reverse to chronological order
            $logs = SensorLog::latest()->take(100)->get()->reverse()->values();

            return response()->json([
                'success' => true,
                'data' => $logs
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * List all watering schedules.
     */
    public function getSchedules()
    {
        try {
            $schedules = WateringSchedule::orderBy('start_time')->get();

            return response()->json([
                'success' => true,
                'data' => $schedules
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Add a new watering schedule.
     */
    public function addSchedule(Request $request)
    {
        $request->validate([
            'start_time' => 'required|string|regex:/^\d{2}:\d{2}$/',
            'duration' => 'required|integer|min:1|max:1440'
        ]);

        try {
            $schedule = WateringSchedule::create([
                'start_time' => $request->input('start_time'),
                'duration' => intval($request->input('duration')),
                'is_active' => true
            ]);

            return response()->json([
                'success' => true,
                'data' => $schedule
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Toggle schedule active status.
     */
    public function toggleSchedule($id)
    {
        try {
            $schedule = WateringSchedule::findOrFail($id);
            $schedule->is_active = !$schedule->is_active;
            $schedule->save();

            return response()->json([
                'success' => true,
                'data' => $schedule
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a watering schedule.
     */
    public function deleteSchedule($id)
    {
        try {
            $schedule = WateringSchedule::findOrFail($id);
            $schedule->delete();

            return response()->json([
                'success' => true,
                'message' => 'Schedule deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
