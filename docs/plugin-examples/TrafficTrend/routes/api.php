<?php

use Illuminate\Support\Facades\Route;

$admin = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

Route::get("api/v2/{$admin}/plugin/traffic_trend/daily", 'TrafficController@daily')
    ->middleware(['admin', 'log']);
