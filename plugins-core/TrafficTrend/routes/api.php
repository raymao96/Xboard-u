<?php

use Illuminate\Support\Facades\Route;

$admin = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

if (!class_exists(\Plugin\TrafficTrend\Controllers\TrafficController::class, false)) {
    require_once __DIR__ . '/../Controllers/TrafficController.php';
}

Route::get("api/v2/{$admin}/plugin/traffic_trend/daily", 'TrafficController@daily')
    ->middleware(['admin', 'log']);
Route::get("api/v2/{$admin}/plugin/traffic_trend/servers", 'TrafficController@servers')
    ->middleware(['admin', 'log']);
