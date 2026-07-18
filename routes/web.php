<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\WateringController;

Route::get('/', [WateringController::class, 'index']);
Route::get('/api/status', [WateringController::class, 'status']);
Route::post('/api/control', [WateringController::class, 'control']);
Route::post('/api/device/sync', [WateringController::class, 'deviceSync']);
Route::get('/api/history', [WateringController::class, 'history']);
Route::get('/api/schedules', [WateringController::class, 'getSchedules']);
Route::post('/api/schedules', [WateringController::class, 'addSchedule']);
Route::post('/api/schedules/{id}/toggle', [WateringController::class, 'toggleSchedule']);
Route::delete('/api/schedules/{id}', [WateringController::class, 'deleteSchedule']);

